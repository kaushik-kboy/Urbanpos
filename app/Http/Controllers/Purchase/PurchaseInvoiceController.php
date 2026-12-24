<?php

namespace App\Http\Controllers\Purchase;

use App\Exports\GenericReportExport;
use App\Helpers\DateHelper;
use App\Http\Controllers\Concerns\HasSorting;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Item;
use App\Models\ItemStock;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseInvoiceItem;
use App\Models\PurchaseOrder;
use App\Models\PurchaseReceiptNote;
use App\Models\Supplier;
use App\Services\Accounting\CreditLimitGuard;
use App\Services\Accounting\DocumentNumberingService;
use App\Services\Accounting\FinancialYearGuard;
use App\Services\Accounting\LedgerPostingService;
use App\Services\Audit\AuditLogger;
use App\Services\DynamicValidationService;
use App\Services\Inventory\StockLedgerService;
use App\Services\Tax\TaxEngine;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Unique;
use Illuminate\Validation\ValidationException;

class PurchaseInvoiceController extends Controller
{
    use HasSorting;

    public function __construct(
        private LedgerPostingService $ledgerPosting,
        private StockLedgerService $stockLedger,
        private TaxEngine $taxEngine,
        private AuditLogger $auditLogger,
        private CreditLimitGuard $creditLimitGuard,
        private FinancialYearGuard $financialYearGuard,
    ) {}

    public function index(Request $request)
    {
        $filterKeys = ['search', 'date_from', 'date_to', 'branch_id', 'supplier_id', 'purchase_type', 'sort', 'direction', 'page'];

        if ($request->has('reset')) {
            $request->session()->forget('purchase_invoices_filters');

            return redirect()->route('purchase.purchase-invoices.index');
        }

        if (! $request->hasAny($filterKeys)) {
            $savedFilters = $request->session()->get('purchase_invoices_filters');
            if (! empty($savedFilters) && is_array($savedFilters)) {
                return redirect()->route('purchase.purchase-invoices.index', $savedFilters);
            }
        } else {
            $currentFilters = array_filter(
                $request->only($filterKeys),
                fn ($v) => $v !== null && $v !== ''
            );
            $request->session()->put('purchase_invoices_filters', $currentFilters);
        }

        $searchTerm = trim((string) $request->input('search', ''));
        $searchTokens = $searchTerm !== ''
            ? array_values(array_slice(array_filter(preg_split('/\s+/', $searchTerm) ?: [], fn ($t) => $t !== ''), 0, 5))
            : [];

        [$query, $effectiveBranchId] = $this->buildFilteredIndexQuery($request, $searchTerm, $searchTokens);

        if (strtolower((string) $request->query('export', '')) === 'xlsx') {
            return $this->downloadIndexExcel($query);
        }

        $purchaseInvoices = $query->paginate(20)->withQueryString();
        if ($searchTerm !== '') {
            foreach ($purchaseInvoices as $pi) {
                $matched = $pi->items
                    ->map(fn ($line) => $line->item)
                    ->filter(fn ($item) => $item && $this->itemMatchesSearch($item, $searchTerm, $searchTokens))
                    ->unique('id')
                    ->values();
                $pi->setAttribute('matched_items', $matched);
            }
        }

        $branches = Branch::where('status', true)->orderBy('name')->pluck('name', 'id');
        $suppliers = Supplier::where('status', true)->orderBy('name')->pluck('name', 'id');
        $purchaseTypes = ['Local', 'Interstate'];

        return view('purchase.purchase-invoices.index', compact('purchaseInvoices', 'branches', 'suppliers', 'purchaseTypes', 'effectiveBranchId'));
    }

    /**
     * Export filtered (or all) purchase invoices to Excel (.xlsx).
     */
    public function export(Request $request)
    {
        $searchTerm = trim((string) $request->input('search', ''));
        $searchTokens = $searchTerm !== ''
            ? array_values(array_slice(array_filter(preg_split('/\s+/', $searchTerm) ?: [], fn ($t) => $t !== ''), 0, 5))
            : [];

        [$query] = $this->buildFilteredIndexQuery($request, $searchTerm, $searchTokens);

        return $this->downloadIndexExcel($query);
    }

    private function buildFilteredIndexQuery(Request $request, string $searchTerm, array $searchTokens): array
    {
        $relations = ['supplier', 'branch', 'purchaseOrder'];
        if ($searchTerm !== '') {
            $relations[] = 'items.item:id,item_code,ean_upc_code,name,part_number,alias';
        }
        $query = PurchaseInvoice::with($relations);

        if ($searchTerm !== '') {
            $query->where(function ($q) use ($searchTerm, $searchTokens) {
                $q->where('invoice_number', 'like', "%{$searchTerm}%")
                    ->orWhere('supplier_inv_no', 'like', "%{$searchTerm}%")
                    ->orWhere('grn_number', 'like', "%{$searchTerm}%")
                    ->orWhereHas('purchaseOrder', function ($pq) use ($searchTerm) {
                        $pq->where('po_number', 'like', "%{$searchTerm}%");
                    })
                    ->orWhereHas('supplier', function ($sq) use ($searchTerm) {
                        $sq->where('name', 'like', "%{$searchTerm}%")
                            ->orWhere('phone', 'like', "%{$searchTerm}%");
                    })
                    ->orWhereIn('purchase_invoices.id', function ($sub) use ($searchTerm, $searchTokens) {
                        $sub->select('pii.purchase_invoice_id')
                            ->from('purchase_invoice_items as pii')
                            ->join('items as i', 'i.id', '=', 'pii.item_id')
                            ->where(function ($iq) use ($searchTerm, $searchTokens) {
                                $iq->where('i.item_code', $searchTerm)
                                    ->orWhere('i.item_code', 'like', "{$searchTerm}%")
                                    ->orWhere('i.ean_upc_code', $searchTerm)
                                    ->orWhere('i.ean_upc_code', 'like', "{$searchTerm}%")
                                    ->orWhere('i.part_number', $searchTerm)
                                    ->orWhere('i.part_number', 'like', "{$searchTerm}%")
                                    ->orWhere('i.alias', 'like', "%{$searchTerm}%");

                                if (count($searchTokens) > 1) {
                                    $iq->orWhere(function ($nq) use ($searchTokens) {
                                        foreach ($searchTokens as $tok) {
                                            $nq->where('i.name', 'like', "%{$tok}%");
                                        }
                                    });
                                } else {
                                    $iq->orWhere('i.name', 'like', "%{$searchTerm}%");
                                }
                            });
                    });
            });
        }

        if ($request->filled('date_from')) {
            $query->whereDate('invoice_date', '>=', $request->input('date_from'));
        }

        if ($request->filled('date_to')) {
            $query->whereDate('invoice_date', '<=', $request->input('date_to'));
        }

        $rawBranch = $request->input('branch_id');
        $effectiveBranchId = 'all';
        if ($request->user()->branch_id && ! $request->user()->hasRole('Owner')) {
            $effectiveBranchId = $request->user()->branch_id;
            $query->where('branch_id', $effectiveBranchId);
        } elseif ($request->has('branch_id') && ($rawBranch === 'all' || $rawBranch === '' || $rawBranch === '0')) {
            $effectiveBranchId = 'all';
        } elseif ($request->filled('branch_id') && is_numeric($rawBranch) && (int) $rawBranch > 0) {
            $effectiveBranchId = (int) $rawBranch;
            $query->where('branch_id', $effectiveBranchId);
        } elseif ($request->session()->get('active_branch_id') === 'all') {
            $effectiveBranchId = 'all';
        } elseif ($request->session()->has('active_branch_id') && is_numeric($request->session()->get('active_branch_id')) && (int) $request->session()->get('active_branch_id') > 0) {
            $effectiveBranchId = (int) $request->session()->get('active_branch_id');
            $query->where('branch_id', $effectiveBranchId);
        }

        if ($request->filled('supplier_id') && $request->input('supplier_id') !== 'all') {
            $query->where('supplier_id', $request->input('supplier_id'));
        }

        if ($request->filled('purchase_type') && $request->input('purchase_type') !== 'all') {
            $query->where('purchase_type', $request->input('purchase_type'));
        }

        $allowedSorts = [
            'grn_number' => 'grn_number',
            'invoice_number' => 'invoice_number',
            'invoice_date' => 'invoice_date',
            'supplier_inv_no' => 'supplier_inv_no',
            'supplier' => fn ($q, $dir) => $q->orderBy(
                Supplier::select('name')->whereColumn('suppliers.id', 'purchase_invoices.supplier_id'),
                $dir
            ),
            'total' => 'total',
            'final_amount' => 'total',
            'purchase_type' => 'purchase_type',
            'id' => 'id',
        ];
        $this->applySorting($query, $allowedSorts, ['grn_number' => 'desc', 'id' => 'desc']);

        return [$query, $effectiveBranchId];
    }

    private function downloadIndexExcel($query)
    {
        @ini_set('memory_limit', '512M');
        @ini_set('max_execution_time', '300');

        $rows = [];
        foreach ($query->cursor() as $pi) {
            $rows[] = [
                $pi->supplier_inv_no ?: '-',
                $pi->invoice_number ?: '-',
                $pi->grn_number ?: '-',
                optional($pi->invoice_date)->format('d-m-Y') ?: '-',
                $pi->supplier?->name ?: '-',
                $pi->branch?->name ?: '-',
                $pi->purchaseOrder?->po_number ?: '-',
                $pi->purchase_type ?: '-',
                (float) ($pi->total_qty ?? 0),
                round((float) ($pi->total ?? 0) - (float) ($pi->total_gst ?? 0), 2),
                round((float) ($pi->total_gst ?? 0), 2),
                round((float) ($pi->total ?? 0), 2),
                $pi->status ?: 'Completed',
            ];
        }

        $headings = [
            'Supplier Inv No.',
            'Invoice No.',
            'GRN No.',
            'Invoice Date',
            'Supplier',
            'Branch',
            'PO No.',
            'Purchase Type',
            'Total Qty',
            'Taxable Amount',
            'GST Tax',
            'Total Amount',
            'Status',
        ];

        $filename = 'Purchase_Invoices_' . now()->format('Y-m-d_His') . '.xlsx';

        return \Maatwebsite\Excel\Facades\Excel::download(
            new GenericReportExport($rows, $headings),
            $filename
        );
    }

    private function itemMatchesSearch(Item $item, string $term, array $tokens): bool
    {
        $termLower = mb_strtolower($term);
        foreach ([$item->item_code, $item->ean_upc_code, $item->part_number] as $codeVal) {
            if ($codeVal !== null && $codeVal !== '' && str_starts_with(mb_strtolower((string) $codeVal), $termLower)) {
                return true;
            }
        }

        if ($item->alias !== null && $item->alias !== '' && str_contains(mb_strtolower((string) $item->alias), $termLower)) {
            return true;
        }

        $nameLower = mb_strtolower((string) ($item->name ?? ''));
        if (count($tokens) > 1) {
            foreach ($tokens as $tok) {
                if (! str_contains($nameLower, mb_strtolower($tok))) {
                    return false;
                }
            }

            return true;
        }

        return $nameLower !== '' && str_contains($nameLower, $termLower);
    }

    public function create(Request $request)
    {
        $sourceReceiptNote = null;
        $sourceOrder = null;
        $convertedItems = collect();

        if ($request->filled('from_receipt_note')) {
            $sourceReceiptNote = PurchaseReceiptNote::with(['items.item.gstTax', 'supplier', 'branch', 'purchaseOrder'])
                ->findOrFail($request->from_receipt_note);
            $convertedItems = $sourceReceiptNote->items->map(function ($rnItem) {
                return [
                    'item_id' => $rnItem->item_id,
                    'batch_no' => $rnItem->batch_no,
                    'exp_date' => $rnItem->exp_date ? $rnItem->exp_date->format('Y-m-d') : null,
                    'qty' => (float) $rnItem->accepted_qty,
                    'free_qty' => 0,
                    'cost_price' => (float) $rnItem->unit_cost,
                    'sell_price' => (float) ($rnItem->item->sell_price ?? 0),
                    'mrp' => (float) ($rnItem->mrp ?? $rnItem->item->mrp ?? 0),
                    'disc_percent' => 0,
                    'disc_amount' => 0,
                    'gst_percent' => (float) ($rnItem->item->gstTax?->percentage ?? 0),
                    'item' => $rnItem->item,
                ];
            })->filter(fn ($line) => $line['qty'] > 0)->values();
        } elseif ($request->filled('from_order')) {
            $sourceOrder = PurchaseOrder::with(['items.item.gstTax', 'supplier', 'branch'])
                ->findOrFail($request->from_order);
            if ($sourceOrder->status === 'Cancelled') {
                return redirect()->route('purchase.purchase-orders.show', $sourceOrder)
                    ->with('error', "Cannot create an invoice from cancelled purchase order {$sourceOrder->po_number}.");
            }
            $convertedItems = $sourceOrder->items->map(function ($poItem) {
                return [
                    'item_id' => $poItem->item_id,
                    'exp_date' => null,
                    'qty' => (float) $poItem->qty,
                    'free_qty' => (float) ($poItem->free_qty ?? 0),
                    'cost_price' => (float) $poItem->cost_price,
                    'sell_price' => (float) ($poItem->sell_price ?? $poItem->item->sell_price ?? 0),
                    'mrp' => (float) ($poItem->mrp ?? $poItem->item->mrp ?? 0),
                    'disc_percent' => (float) ($poItem->disc_percent ?? 0),
                    'disc_amount' => (float) ($poItem->disc_amount ?? 0),
                    'gst_percent' => (float) ($poItem->gst_percent ?? $poItem->item->gstTax?->percentage ?? 0),
                    'item' => $poItem->item,
                ];
            })->filter(fn ($line) => $line['qty'] > 0)->values();
        }

        $selectedSupplierId = $request->input('supplier_id')
            ?? ($sourceReceiptNote?->supplier_id
            ?? ($sourceOrder?->supplier_id ?? null));

        $options = $this->formOptions(null, $convertedItems, $selectedSupplierId);
        if ($sourceReceiptNote) {
            $options['sourceReceiptNote'] = $sourceReceiptNote;
            $options['convertedItems'] = $convertedItems;
        }
        if ($sourceOrder) {
            $options['sourceOrder'] = $sourceOrder;
            $options['convertedItems'] = $convertedItems;
        }

        $previewBranchId = session('active_branch_id', auth()->user()?->branch_id) ?: (Branch::value('id') ?: null);
        $options['nextGrnNumber'] = $this->nextGrnNumber(false, $previewBranchId ? (int) $previewBranchId : null);

        return view('purchase.purchase-invoices.create', array_merge($options, [
            'sourceReceiptNote' => $sourceReceiptNote,
            'sourceOrder' => $sourceOrder,
            'convertedItems' => $convertedItems,
            'nextGrnNumber' => $options['nextGrnNumber'],
        ]));
    }

    public function store(Request $request)
    {
        $data = $this->validateData($request);
        $this->financialYearGuard->assertOpenForPosting($data['header']['invoice_date']);

        if ($data['header']['posting_key'] ?? null) {
            $existing = PurchaseInvoice::where('posting_key', $data['header']['posting_key'])->first();
            if ($existing) {
                return redirect()->route('purchase.purchase-invoices.index')->with('status', "Purchase Invoice {$existing->invoice_number} created successfully.");
            }
        }

        $postingKey = $data['header']['posting_key'] ?? null;
        $lock = $postingKey ? Cache::lock('pinv_lock_'.md5($postingKey), 10) : null;
        try {
            $lock?->block(5);
            if ($postingKey && ($existing = PurchaseInvoice::where('posting_key', $postingKey)->first())) {
                return redirect()->route('purchase.purchase-invoices.index')->with('status', "Purchase Invoice {$existing->invoice_number} created successfully.");
            }
            $purchaseInvoice = $this->storeInTransaction($data);
        } finally {
            $lock?->release();
        }

        return redirect()->route('purchase.purchase-invoices.index')->with('status', "Purchase Invoice {$purchaseInvoice->invoice_number} created successfully.");
    }

    private function storeInTransaction(array $data): PurchaseInvoice
    {
        return DB::transaction(function () use ($data) {
            $lines = $this->computeLines($data['items'], $data['header']);
            \App\Services\Inventory\InvoiceSourceGuard::check($data['header'], $lines, false);
            $totals = $this->computeTotals($lines, $data);

            $this->assertSupplierInvAmountMatchesTotal($data['header'], $totals);
            $this->assertCreditLimit((int) $data['header']['supplier_id'], $totals['total']);

            // Auto-allocate fresh unique GRN inside transaction if not from Receipt Note
            if (empty($data['header']['purchase_receipt_note_id'])) {
                $data['header']['grn_number'] = $this->nextGrnNumber(
                    true,
                    (int) ($data['header']['branch_id'] ?? null),
                    $data['header']['invoice_date'] ?? null
                );
            }

            $supplierGstin = Supplier::where('id', $data['header']['supplier_id'])->value('gst_no');
            $invoiceNumber = $this->nextNumber($data['header']['branch_id'] ?? null, $data['header']['invoice_date'] ?? null);
            $lines = $this->populateDefaultBatchNumbers($lines, $invoiceNumber);

            $purchaseInvoice = PurchaseInvoice::create(array_merge($data['header'], $totals, [
                'invoice_number' => $invoiceNumber,
                'supplier_gstin' => $supplierGstin ?: null,
            ]));

            $purchaseInvoice->items()->createMany($lines);

            // Stock posting: if converted from a PurchaseReceiptNote, physical stock
            // was already posted by the GRN. We only update item master prices
            // without duplicating stock in stock_ledger.
            if (! empty($data['header']['purchase_receipt_note_id'])) {
                $rn = PurchaseReceiptNote::find($data['header']['purchase_receipt_note_id']);
                if ($rn) {
                    $rn->update([
                        'status' => 'Invoiced',
                        'purchase_invoice_id' => $purchaseInvoice->id,
                    ]);
                }
                foreach ($lines as $line) {
                    $effectiveCost = (float) ($line['effective_cost'] ?? $line['cost_price']);
                    Item::whereKey($line['item_id'])->update(array_filter([
                        'cost_price' => $line['cost_price'],
                        'landing_cost' => $effectiveCost,
                        'sell_price' => $line['sell_price'] ?: null,
                        'mrp' => $line['mrp'] ?: null,
                    ], fn ($v) => $v !== null));

                    $itemStockData = array_filter([
                        'cost_price' => $line['cost_price'] ?: null,
                        'landing_cost' => $effectiveCost ?: null,
                        'sell_price' => $line['sell_price'] ?: null,
                        'mrp' => $line['mrp'] ?: null,
                    ], fn ($v) => $v !== null);

                    ItemStock::updateOrCreate(
                        ['item_id' => $line['item_id'], 'branch_id' => $purchaseInvoice->branch_id],
                        $itemStockData
                    );
                }
            } else {
                $this->postStockAndItemMaster($purchaseInvoice, $lines);
            }

            $this->ledgerPosting->postPurchaseInvoice($purchaseInvoice);

            return $purchaseInvoice;
        });
    }

    public function show(PurchaseInvoice $purchaseInvoice)
    {
        $user = auth()->user();
        $isGlobalAdmin = ! $user || $user->branch_id === null || $user->hasRole(['Owner', 'Admin', 'Super Admin', 'Administrator']) || $user->email === 'admin@urbanpos.com';
        if (! $isGlobalAdmin && $user->branch_id) {
            if ((int) $purchaseInvoice->branch_id !== (int) $user->branch_id) {
                abort(403, 'You do not have access to this branch.');
            }
        }

        $purchaseInvoice->load(['supplier', 'branch', 'purchaseOrder', 'items.item']);

        return view('purchase.purchase-invoices.show', compact('purchaseInvoice'));
    }

    public function print(PurchaseInvoice $purchaseInvoice)
    {
        $user = auth()->user();
        $isGlobalAdmin = ! $user || $user->branch_id === null || $user->hasRole(['Owner', 'Admin', 'Super Admin', 'Administrator']) || $user->email === 'admin@urbanpos.com';
        if (! $isGlobalAdmin && $user->branch_id) {
            if ((int) $purchaseInvoice->branch_id !== (int) $user->branch_id) {
                abort(403, 'You do not have access to this branch.');
            }
        }

        $purchaseInvoice->load(['supplier', 'branch', 'purchaseOrder', 'items.item']);

        return view('purchase.purchase-invoices.print', compact('purchaseInvoice'));
    }

    public function edit(PurchaseInvoice $purchaseInvoice)
    {
        $user = auth()->user();
        $isGlobalAdmin = ! $user || $user->branch_id === null || $user->hasRole(['Owner', 'Admin', 'Super Admin', 'Administrator']) || $user->email === 'admin@urbanpos.com';
        if (! $isGlobalAdmin && $user->branch_id) {
            if ((int) $purchaseInvoice->branch_id !== (int) $user->branch_id) {
                $invBranch = Branch::find($purchaseInvoice->branch_id)?->name ?? "Branch #{$purchaseInvoice->branch_id}";
                abort(403, "You do not have access to this invoice because it belongs to '{$invBranch}'. Please switch to '{$invBranch}' branch first.");
            }
        }

        $purchaseInvoice->load('items.item.gstTax');

        // Calculate sold quantity / minimum allowed quantity for each line item on this purchase invoice
        $itemIds = $purchaseInvoice->items->pluck('item_id')->filter()->unique();
        $itemStocks = ItemStock::where('branch_id', $purchaseInvoice->branch_id)
            ->whereIn('item_id', $itemIds)
            ->get()
            ->keyBy('item_id');

        $invoiceItemTotals = [];
        foreach ($purchaseInvoice->items as $line) {
            $itemId = (int) $line->item_id;
            $invoiceItemTotals[$itemId] = ($invoiceItemTotals[$itemId] ?? 0) + (float) $line->qty + (float) $line->free_qty;
        }

        foreach ($purchaseInvoice->items as $line) {
            $itemId = (int) $line->item_id;
            $currStock = (float) ($itemStocks->get($itemId)?->quantity ?? 0);
            $totalInvoiced = (float) ($invoiceItemTotals[$itemId] ?? 0);
            $soldFromInvoice = max(0, $totalInvoiced - $currStock);

            if ($soldFromInvoice > 0) {
                $lineQty = (float) $line->qty;
                $line->sold_qty = round($soldFromInvoice, 2);
                $line->min_qty = min($lineQty, round($soldFromInvoice, 2));
            } else {
                $line->sold_qty = 0;
                $line->min_qty = 0;
            }
        }

        return view('purchase.purchase-invoices.edit', array_merge(['purchaseInvoice' => $purchaseInvoice], $this->formOptions($purchaseInvoice)));
    }

    public function update(Request $request, PurchaseInvoice $purchaseInvoice)
    {
        $user = auth()->user();
        $isGlobalAdmin = ! $user || $user->branch_id === null || $user->hasRole(['Owner', 'Admin', 'Super Admin', 'Administrator']) || $user->email === 'admin@urbanpos.com';
        if (! $isGlobalAdmin && $user->branch_id) {
            if ((int) $purchaseInvoice->branch_id !== (int) $user->branch_id) {
                $invBranch = Branch::find($purchaseInvoice->branch_id)?->name ?? "Branch #{$purchaseInvoice->branch_id}";
                abort(403, "You do not have access to this invoice because it belongs to '{$invBranch}'. Please switch to '{$invBranch}' branch first.");
            }
        }

        $purchaseInvoice->assertEditable();

        $data = $this->validateData($request, $purchaseInvoice->id);
        $this->financialYearGuard->assertOpenForPosting($data['header']['invoice_date']);
        $oldSupplierId = $purchaseInvoice->supplier_id;
        $oldTotal = (float) $purchaseInvoice->total;
        $oldItemIds = $purchaseInvoice->items()->pluck('item_id')->filter()->unique()->toArray();

        DB::transaction(function () use ($data, $purchaseInvoice, $oldSupplierId, $oldTotal, $oldItemIds) {
            $purchaseInvoice = PurchaseInvoice::lockForUpdate()->findOrFail($purchaseInvoice->id);
            $this->financialYearGuard->assertOpenForPosting((string) $purchaseInvoice->invoice_date);
            $purchaseInvoice->assertEditable();
            if ($purchaseInvoice->purchase_receipt_note_id || ! empty($data['header']['purchase_receipt_note_id'])) {
                throw ValidationException::withMessages(['purchase_receipt_note_id' => 'Cancel and reissue an invoice linked to a stock note.']);
            }
            // Reverse the previous version's stock/ledger effect (allow temporary intermediate state while updating)
            $this->stockLedger->reverseByReference(PurchaseInvoice::class, $purchaseInvoice->id, allowTemporaryNegative: true);

            $purchaseInvoice->loadMissing('items');
            $lines = $this->computeLines($data['items'], $data['header'], $purchaseInvoice);
            $lines = $this->populateDefaultBatchNumbers($lines, (string) $purchaseInvoice->invoice_number);
            $totals = $this->computeTotals($lines, $data);

            $this->assertSupplierInvAmountMatchesTotal($data['header'], $totals);
            $this->assertCreditLimit((int) $data['header']['supplier_id'], $totals['total'], $oldSupplierId, $oldTotal);

            $purchaseInvoice->update(array_merge($data['header'], $totals));
            $purchaseInvoice->items()->delete();
            $purchaseInvoice->items()->createMany($lines);

            $this->postStockAndItemMaster($purchaseInvoice, $lines);
            $this->ledgerPosting->postPurchaseInvoice($purchaseInvoice);

            $this->assertNoNegativeStockForInvoice($purchaseInvoice, $oldItemIds);
        });

        $returnFilters = $request->session()->get('purchase_invoices_filters', []);

        return redirect()->route('purchase.purchase-invoices.index', $returnFilters)->with('status', "Purchase Invoice {$purchaseInvoice->invoice_number} updated successfully.");
    }

    public function destroy(PurchaseInvoice $purchaseInvoice)
    {
        $user = auth()->user();
        $isGlobalAdmin = ! $user || $user->branch_id === null || $user->hasRole(['Owner', 'Admin', 'Super Admin', 'Administrator']) || $user->email === 'admin@urbanpos.com';
        if (! $isGlobalAdmin && $user->branch_id) {
            if ((int) $purchaseInvoice->branch_id !== (int) $user->branch_id) {
                abort(403, 'You do not have access to this branch.');
            }
        }

        // No assertEditable() guard here: destroy() already IS the cancel/reversal action.
        $oldValues = $purchaseInvoice->only(['invoice_number', 'invoice_date', 'supplier_id', 'branch_id', 'total', 'status']);

        DB::transaction(function () use ($purchaseInvoice, $oldValues) {
            $purchaseInvoice = PurchaseInvoice::lockForUpdate()->findOrFail($purchaseInvoice->id);
            $this->financialYearGuard->assertOpenForPosting((string) $purchaseInvoice->invoice_date);
            if ($purchaseInvoice->purchase_receipt_note_id) {
                $note = PurchaseReceiptNote::lockForUpdate()->findOrFail($purchaseInvoice->purchase_receipt_note_id);
                if ((int) $note->purchase_invoice_id !== (int) $purchaseInvoice->id) {
                    throw ValidationException::withMessages(['purchase_receipt_note_id' => 'Check the receipt link before cancellation.']);
                }
                $note->update(['status' => 'Received', 'purchase_invoice_id' => null]);
            }
            $this->stockLedger->reverseByReference(PurchaseInvoice::class, $purchaseInvoice->id);
            $this->ledgerPosting->reverse(PurchaseInvoice::class, $purchaseInvoice->id);
            $this->auditLogger->log('cancel', $purchaseInvoice, $oldValues, null);
            $purchaseInvoice->delete();
        });

        $returnFilters = request()->session()->get('purchase_invoices_filters', []);

        return redirect()->route('purchase.purchase-invoices.index', $returnFilters)->with('status', 'Purchase Invoice deleted and stock reversed.');
    }

    /**
     * Posts the PURCHASE_RECEIPT movement for every line at its own cost (the moving
     * weighted average is recomputed inside StockLedgerService::post()), then snapshots
     * the item master's price fields forward — that snapshot is intentionally never
     * reversed on edit/delete, only ever overwritten by a newer purchase.
     */
    private function postStockAndItemMaster(PurchaseInvoice $purchaseInvoice, array $lines): void
    {
        foreach ($lines as $line) {
            $qtyIn = (float) $line['qty'] + (float) $line['free_qty'];
            $effectiveCost = (float) ($line['effective_cost'] ?? $line['cost_price']);

            if ($qtyIn > 0) {
                $this->stockLedger->post(
                    itemId: $line['item_id'],
                    branchId: $purchaseInvoice->branch_id,
                    movementType: 'PURCHASE_RECEIPT',
                    qtyDelta: $qtyIn,
                    unitCost: $effectiveCost,
                    referenceType: PurchaseInvoice::class,
                    referenceId: $purchaseInvoice->id,
                    documentDate: $purchaseInvoice->invoice_date->toDateString(),
                    expDate: $line['exp_date'],
                    batchNo: $line['batch_no'] ?? null,
                    mrp: (float) ($line['mrp'] ?? 0),
                );
            }

            $existingItem = Item::find($line['item_id']);
            $isPouchCaseMismatch = false;
            $lineMrp = (float) ($line['mrp'] ?? 0);
            if ($existingItem && (float) $existingItem->mrp > 0 && $lineMrp > ((float) $existingItem->mrp * 2.5) && (float) $existingItem->mrp < 500) {
                $isPouchCaseMismatch = true;
            }

            $itemMasterUpdate = [
                'cost_price' => $line['cost_price'],
                'landing_cost' => $effectiveCost,
            ];
            $itemStockData = [
                'cost_price' => $line['cost_price'] ?: null,
                'landing_cost' => $effectiveCost ?: null,
            ];

            if (! $isPouchCaseMismatch) {
                if (! empty($line['sell_price'])) {
                    $itemMasterUpdate['sell_price'] = $line['sell_price'];
                    $itemStockData['sell_price'] = $line['sell_price'];
                }
                if (! empty($line['mrp'])) {
                    $itemMasterUpdate['mrp'] = $line['mrp'];
                    $itemStockData['mrp'] = $line['mrp'];
                }
            }

            Item::whereKey($line['item_id'])->update(array_filter($itemMasterUpdate, fn ($v) => $v !== null));

            ItemStock::updateOrCreate(
                ['item_id' => $line['item_id'], 'branch_id' => $purchaseInvoice->branch_id],
                array_filter($itemStockData, fn ($v) => $v !== null)
            );
        }
    }

    private function assertNoNegativeStockForInvoice(PurchaseInvoice $purchaseInvoice, array $extraItemIds = []): void
    {
        $itemIds = collect($extraItemIds)
            ->merge($purchaseInvoice->items->pluck('item_id'))
            ->filter()
            ->unique()
            ->values();

        $stocks = ItemStock::where('branch_id', $purchaseInvoice->branch_id)
            ->whereIn('item_id', $itemIds)
            ->with('item')
            ->get();

        foreach ($stocks as $stock) {
            if ($stock->quantity < 0 && ! ($stock->item?->allow_negative_stock)) {
                $itemName = $stock->item ? $stock->item->name : "Item #{$stock->item_id}";
                $shortage = abs($stock->quantity);
                throw ValidationException::withMessages([
                    'stock' => "Cannot update purchase invoice: Resulting stock for \"{$itemName}\" would become negative ({$stock->quantity}) because {$shortage} unit(s) were already sold.",
                ]);
            }
        }
    }

    /**
     * Checks the credit-limit delta this save would introduce against the supplier, not
     * the raw new total — mirrors SalesBillController::assertCreditLimit(). On an edit,
     * the old total is already reflected in the supplier's live ledger balance, so only
     * the CHANGE matters; if the supplier was switched, the old supplier's contribution
     * is removed (a negative delta, never blocking) and the new supplier is checked
     * against the full new total.
     */
    private function assertCreditLimit(int $newSupplierId, float $newTotal, ?int $oldSupplierId = null, float $oldTotal = 0.0): void
    {
        if ($oldSupplierId !== null && $oldSupplierId === $newSupplierId) {
            $this->creditLimitGuard->assertWithinLimit(Supplier::findOrFail($newSupplierId), $newTotal - $oldTotal);

            return;
        }

        if ($oldSupplierId !== null) {
            $this->creditLimitGuard->assertWithinLimit(Supplier::findOrFail($oldSupplierId), -$oldTotal);
        }

        $this->creditLimitGuard->assertWithinLimit(Supplier::findOrFail($newSupplierId), $newTotal);
    }

    private function assertSupplierInvAmountMatchesTotal(array $header, array $totals): void
    {
        if (empty($header['supplier_inv_amount'])) {
            return;
        }

        $supplierInvAmt = round((float) $header['supplier_inv_amount'], 2);
        $finalAmount = round((float) ($totals['total'] ?? 0), 2);

        if ($supplierInvAmt > 0 && abs($supplierInvAmt - $finalAmount) > 0.01) {
            throw ValidationException::withMessages([
                'supplier_inv_amount' => 'Supplier Invoice Amount [₹'.number_format($supplierInvAmt, 2).'] must match the Final Amount [₹'.number_format($finalAmount, 2).'] (Difference: ₹'.number_format($supplierInvAmt - $finalAmount, 2).').',
            ]);
        }
    }

    private function nextNumber(?int $branchId = null, ?string $date = null): string
    {
        $branchId = $branchId ?: session('active_branch_id', auth()->user()?->branch_id);

        return app(DocumentNumberingService::class)->generate(
            'purchase_invoice',
            $branchId ? (int) $branchId : null,
            $date
        );
    }

    private function nextGrnNumber(bool $consume = true, ?int $branchId = null, ?string $date = null): string
    {
        $branchId = $branchId ?: session('active_branch_id', auth()->user()?->branch_id);

        if (! $consume) {
            return app(DocumentNumberingService::class)->preview(
                'purchase_receipt_note',
                $branchId ? (int) $branchId : null
            );
        }

        return app(DocumentNumberingService::class)->generate(
            'purchase_receipt_note',
            $branchId ? (int) $branchId : null,
            $date
        );
    }

    public function itemList(Request $request)
    {
        $branchId = (int) $this->resolveActiveBranchId($request);
        $supplierId = (int) $request->input('supplier_id', 0);
        $showAllSuppliers = $request->boolean('show_all_suppliers');
        $search = trim((string) $request->input('search', ''));
        $expiry = trim((string) $request->input('expiry', ''));
        $code = trim((string) $request->input('code', ''));

        // Require at least 1 character to avoid loading 8000+ items on initial empty state
        $hasFilter = $search !== '' || $code !== '' || $expiry !== '';
        if (! $hasFilter) {
            return response()->json(['items' => [], 'hint' => 'Type to search items…']);
        }

        // --- Single optimised query: items LEFT JOINed with stock & earliest expiry ---
        $limit = 100;
        $where = ['i.status = 1'];
        $todayIndia = Carbon::now('Asia/Kolkata')->toDateString();
        $params = [$branchId];

        if ($supplierId > 0 && ! $showAllSuppliers) {
            $where[] = '(i.supplier_id = ? OR EXISTS (SELECT 1 FROM item_suppliers isup WHERE isup.item_id = i.id AND isup.supplier_id = ?))';
            $params[] = $supplierId;
            $params[] = $supplierId;
        }

        $orderSql = 'i.name ASC';
        $orderParams = [];

        if ($search !== '') {
            $sWild = "%{$search}%";
            $sExact = $search;
            $sPrefix = "{$search}%";

            // Multi-token fuzzy matching: e.g. "item 30 kg" matches "item b 30 kg"
            // Also handles unit combos: e.g. "30kg" matches both "30kg" and "30 kg"
            $tokens = array_values(array_filter(preg_split('/\s+/', $search), fn ($t) => $t !== ''));
            $tokenConds = [];
            $tokenParams = [];

            foreach ($tokens as $token) {
                if (preg_match('/^(\d+(?:\.\d+)?)([a-zA-Z]+)$/', $token, $m)) {
                    $num = $m[1];
                    $unit = $m[2];
                    $tokenConds[] = '(i.name LIKE ? OR (i.name LIKE ? AND i.name LIKE ?))';
                    $tokenParams[] = "%{$token}%";
                    $tokenParams[] = "%{$num}%";
                    $tokenParams[] = "%{$unit}%";
                } else {
                    $tokenConds[] = 'i.name LIKE ?';
                    $tokenParams[] = "%{$token}%";
                }
            }

            $nameWhereSql = $tokenConds ? implode(' AND ', $tokenConds) : 'i.name LIKE ?';
            if (! $tokenConds) {
                $tokenParams[] = $sWild;
            }

            // Barcode (ean_upc_code) only matches exact or prefix — never substring in middle of 13-digit barcode!
            // Item code matches exact or prefix
            // Item name matches multi-token or contiguous phrase
            $where[] = "({$nameWhereSql} OR i.item_code = ? OR i.item_code LIKE ? OR i.ean_upc_code = ? OR i.ean_upc_code LIKE ?)";
            $params = array_merge($params, $tokenParams, [$sExact, $sPrefix, $sExact, $sPrefix]);

            // Rank exact code / barcode match first, then prefix, then exact name, then prefix, then phrase, then multi-token
            $orderSql = '
                CASE
                    WHEN i.item_code = ? THEN 1
                    WHEN i.ean_upc_code = ? THEN 2
                    WHEN i.item_code LIKE ? THEN 3
                    WHEN i.ean_upc_code LIKE ? THEN 4
                    WHEN i.name = ? THEN 5
                    WHEN i.name LIKE ? THEN 6
                    WHEN i.name LIKE ? THEN 7
                    ELSE 8
                END ASC,
                i.name ASC
            ';
            $orderParams = [$sExact, $sExact, $sPrefix, $sPrefix, $sExact, $sPrefix, $sWild];
        }

        if ($code !== '') {
            $cExact = $code;
            $cPrefix = "{$code}%";
            $where[] = '(i.item_code = ? OR i.item_code LIKE ? OR i.ean_upc_code = ? OR i.ean_upc_code LIKE ?)';
            $params = array_merge($params, [$cExact, $cPrefix, $cExact, $cPrefix]);

            if ($search === '') {
                $orderSql = '
                    CASE
                        WHEN i.item_code = ? THEN 1
                        WHEN i.ean_upc_code = ? THEN 2
                        WHEN i.item_code LIKE ? THEN 3
                        WHEN i.ean_upc_code LIKE ? THEN 4
                        ELSE 5
                    END ASC,
                    i.name ASC
                ';
                $orderParams = [$cExact, $cExact, $cPrefix, $cPrefix];
            }
        }

        $whereClause = $where ? 'WHERE '.implode(' AND ', $where) : '';

        $sql = "
            SELECT
                i.id,
                i.name,
                COALESCE(i.item_code, '')  AS item_code,
                COALESCE(i.ean_upc_code, '') AS ean_upc_code,
                COALESCE(
                    NULLIF(st.quantity, 0),
                    0
                )                          AS qty,
                COALESCE(NULLIF(i.cost_price, 0), 0) AS cost_price,
                COALESCE(NULLIF(i.sell_price, 0), 0) AS sell_price,
                COALESCE(NULLIF(i.mrp, 0), 0)        AS mrp,
                NULL                       AS exp_date,
                COALESCE(i.batch_expiry_details, 'Not Required') AS batch_expiry_details,
                i.shelf_life_days,
                i.minimum_shelf_life_days,
                COALESCE(gt.percentage, 0) AS gst_percent,
                i.supplier_id,
                COALESCE(sup.name, '') AS supplier_name
            FROM items i
            LEFT JOIN item_stocks st
                   ON st.item_id = i.id AND st.branch_id = ?
            LEFT JOIN gst_taxes gt ON gt.id = i.gst_tax_id
            LEFT JOIN suppliers sup ON sup.id = i.supplier_id
            {$whereClause}
            ORDER BY {$orderSql}
            LIMIT {$limit}
        ";

        $finalParams = array_merge($params, $orderParams);
        $rows = DB::select($sql, $finalParams);

        // Branch-specific expiry and pricing, looked up ONLY for the (<=100) rows returned.
        // Prevents full table scan on purchase_invoice_items on every item search.
        if (! empty($rows)) {
            $ids = array_map(fn ($r) => $r->id, $rows);
            $ph0 = implode(',', array_fill(0, count($ids), '?'));
            $isSqlite = DB::connection()->getDriverName() === 'sqlite';
            $costPriceSub = $isSqlite ? 'MAX(pi2.cost_price) AS cost_price' : "SUBSTRING_INDEX(GROUP_CONCAT(pi2.cost_price ORDER BY pih.invoice_date DESC, pi2.id DESC SEPARATOR ','), ',', 1) AS cost_price";
            $sellPriceSub = $isSqlite ? 'MAX(pi2.sell_price) AS sell_price' : "SUBSTRING_INDEX(GROUP_CONCAT(pi2.sell_price ORDER BY pih.invoice_date DESC, pi2.id DESC SEPARATOR ','), ',', 1) AS sell_price";
            $mrpSub = $isSqlite ? 'MAX(pi2.mrp) AS mrp' : "SUBSTRING_INDEX(GROUP_CONCAT(pi2.mrp ORDER BY pih.invoice_date DESC, pi2.id DESC SEPARATOR ','), ',', 1) AS mrp";

            $eiSql = "
                SELECT pi2.item_id,
                       MIN(pi2.exp_date) AS exp_date,
                       {$costPriceSub},
                       {$sellPriceSub},
                       {$mrpSub}
                FROM purchase_invoice_items pi2
                INNER JOIN purchase_invoices pih ON pih.id = pi2.purchase_invoice_id AND pih.branch_id = ?
                WHERE pi2.item_id IN ({$ph0})
                  AND pi2.exp_date IS NOT NULL
                  AND CAST(pi2.exp_date AS CHAR) NOT IN ('', '0000-00-00')
                  AND pi2.exp_date >= ?
                GROUP BY pi2.item_id
            ";
            $ei = [];
            foreach (DB::select($eiSql, array_merge([$branchId], $ids, [$todayIndia])) as $e) {
                $ei[$e->item_id] = $e;
            }
            foreach ($rows as $row) {
                if (isset($ei[$row->id])) {
                    $row->exp_date = $ei[$row->id]->exp_date;
                    if ((float) ($ei[$row->id]->cost_price ?? 0) > 0) {
                        $row->cost_price = $ei[$row->id]->cost_price;
                    }
                    if ((float) ($ei[$row->id]->sell_price ?? 0) > 0) {
                        $row->sell_price = $ei[$row->id]->sell_price;
                    }
                    if ((float) ($ei[$row->id]->mrp ?? 0) > 0) {
                        $row->mrp = $ei[$row->id]->mrp;
                    }
                }
            }
        }

        // Cross-branch fallback for exp_date/pricing if not found in branch
        $noExpIds = collect($rows)->filter(fn ($r) => empty($r->exp_date))->pluck('id')->all();
        $expiryFallback = [];
        $canViewAllBranches = auth()->user()->branch_id === null || auth()->user()->hasRole('Owner');
        if ($canViewAllBranches && ! empty($noExpIds)) {
            $ph = implode(',', array_fill(0, count($noExpIds), '?'));
            $isSqlite = DB::connection()->getDriverName() === 'sqlite';
            $fbCostSub = $isSqlite ? 'MAX(pi2.cost_price) AS cost_price' : "SUBSTRING_INDEX(GROUP_CONCAT(pi2.cost_price ORDER BY pi2.id DESC SEPARATOR ','), ',', 1) AS cost_price";
            $fbSellSub = $isSqlite ? 'MAX(pi2.sell_price) AS sell_price' : "SUBSTRING_INDEX(GROUP_CONCAT(pi2.sell_price ORDER BY pi2.id DESC SEPARATOR ','), ',', 1) AS sell_price";
            $fbMrpSub = $isSqlite ? 'MAX(pi2.mrp) AS mrp' : "SUBSTRING_INDEX(GROUP_CONCAT(pi2.mrp ORDER BY pi2.id DESC SEPARATOR ','), ',', 1) AS mrp";

            $fbSql = "
                SELECT pi2.item_id,
                       MIN(pi2.exp_date) AS exp_date,
                       {$fbCostSub},
                       {$fbSellSub},
                       {$fbMrpSub}
                FROM purchase_invoice_items pi2
                WHERE pi2.item_id IN ({$ph})
                  AND pi2.exp_date IS NOT NULL
                  AND CAST(pi2.exp_date AS CHAR) NOT IN ('', '0000-00-00')
                  AND pi2.exp_date >= ?
                GROUP BY pi2.item_id
            ";
            foreach (DB::select($fbSql, array_merge($noExpIds, [$todayIndia])) as $fb) {
                $expiryFallback[$fb->item_id] = $fb;
            }
        }

        $result = [];
        foreach ($rows as $row) {
            $batchExpiryDetails = $row->batch_expiry_details ?? 'Not Required';
            $expRaw = $row->exp_date ?? null;
            if (empty($expRaw) && isset($expiryFallback[$row->id])) {
                $fb = $expiryFallback[$row->id];
                $expRaw = $fb->exp_date;
                if ((float) ($fb->cost_price ?? 0) > 0 && (float) $row->cost_price <= 0) {
                    $row->cost_price = $fb->cost_price;
                }
                if ((float) ($fb->sell_price ?? 0) > 0 && (float) $row->sell_price <= 0) {
                    $row->sell_price = $fb->sell_price;
                }
                if ((float) ($fb->mrp ?? 0) > 0 && (float) $row->mrp <= 0) {
                    $row->mrp = $fb->mrp;
                }
            }

            $exp = null;
            if ($batchExpiryDetails !== 'Not Required' && ! empty($expRaw) && $expRaw !== '0000-00-00') {
                try {
                    $exp = Carbon::parse($expRaw)->format('Y-m-d');
                } catch (\Exception $e) {
                    $exp = substr((string) $expRaw, 0, 10) ?: null;
                }
            }

            if ($expiry !== '' && (! $exp || strpos($exp, $expiry) === false)) {
                continue;
            }

            $result[] = [
                'id' => (int) $row->id,
                'name' => $row->name,
                'code' => ($row->item_code ?? '') ?: (($row->ean_upc_code ?? '') ?: ''),
                'qty' => (float) $row->qty,
                'cost_price' => (float) $row->cost_price,
                'sell_price' => (float) $row->sell_price,
                'mrp' => (float) $row->mrp,
                'exp_date' => $exp,
                'batch_expiry_details' => $batchExpiryDetails,
                'shelf_life_days' => $row->shelf_life_days ? (int) $row->shelf_life_days : null,
                'minimum_shelf_life_days' => $row->minimum_shelf_life_days ? (int) $row->minimum_shelf_life_days : null,
                'gst_percent' => (float) $row->gst_percent,
                'supplier_id' => $row->supplier_id ? (int) $row->supplier_id : null,
                'supplier_name' => $row->supplier_name ?? '',
            ];
        }

        return response()->json(['items' => $result]);
    }

    public function lookupItem(Request $request)
    {
        $itemId = $request->input('item_id');
        $query = trim((string) $request->input('query', ''));
        $branchId = (int) $this->resolveActiveBranchId($request);

        $supplierId = (int) $request->input('supplier_id', 0);
        $showAllSuppliers = $request->boolean('show_all_suppliers');
        $exactMatchOnly = $request->boolean('exact_match_only');

        $baseQuery = fn () => Item::where('status', true)
            ->when($supplierId > 0 && ! $showAllSuppliers && empty($itemId), function ($q) use ($supplierId) {
                $q->where(function ($sub) use ($supplierId) {
                    $sub->where('supplier_id', $supplierId)
                        ->orWhereHas('alternateSuppliers', fn ($sq) => $sq->where('suppliers.id', $supplierId));
                });
            })
            ->with('gstTax:id,percentage');

        $item = null;
        if (! empty($itemId)) {
            $item = $baseQuery()->find($itemId);
        }

        if (! $item && $query !== '') {
            // Check exact item_code or ean_upc_code first (crucial for barcode / code inputs)
            $item = $baseQuery()
                ->where(function ($q) use ($query) {
                    $q->where('item_code', $query)
                        ->orWhere('ean_upc_code', $query);
                })
                ->first();

            // Check primary key only if numeric and not found by code/barcode
            if (! $item && is_numeric($query)) {
                $item = $baseQuery()->find((int) $query);
            }

            // Fallback to name search only if NOT exact_match_only
            if (! $item && ! $exactMatchOnly) {
                $item = $baseQuery()
                    ->where('name', 'like', "%{$query}%")
                    ->first();
            }
        }

        if (! $item) {
            return response()->json(null);
        }

        $stock = 0;
        if ($branchId > 0) {
            $stock = (float) (ItemStock::where('item_id', $item->id)->where('branch_id', $branchId)->value('quantity') ?? 0);
        }

        $latestExpDate = null;
        if ($item->batch_expiry_details && $item->batch_expiry_details !== 'Not Required') {
            $rawExp = PurchaseInvoiceItem::where('item_id', $item->id)
                ->whereNotNull('exp_date')
                ->latest('id')
                ->value('exp_date');
            if ($rawExp) {
                try {
                    $latestExpDate = Carbon::parse($rawExp)->format('Y-m-d');
                } catch (\Exception $e) {
                    $latestExpDate = substr((string) $rawExp, 0, 10) ?: null;
                }
            }
        }

        $branchStock = $branchId > 0 ? ItemStock::where('item_id', $item->id)->where('branch_id', $branchId)->first() : null;
        $resolvedCost = ($branchStock && (float) $branchStock->cost_price > 0) ? (float) $branchStock->cost_price : (float) ($item->cost_price ?? 0);
        $resolvedSell = ($branchStock && (float) $branchStock->sell_price > 0) ? (float) $branchStock->sell_price : (float) ($item->sell_price ?? 0);
        $resolvedMrp = ($branchStock && (float) $branchStock->mrp > 0) ? (float) $branchStock->mrp : (float) ($item->mrp ?? 0);

        return response()->json([
            'id' => $item->id,
            'name' => $item->name,
            'item_code' => $item->item_code,
            'ean_upc_code' => $item->ean_upc_code,
            'cost_price' => $resolvedCost,
            'sell_price' => $resolvedSell,
            'mrp' => $resolvedMrp,
            'stock' => $stock,
            'qty' => $stock,
            'exp_date' => $latestExpDate,
            'gst_percent' => (float) ($item->gstTax?->percentage ?? 0),
            'batch_expiry_details' => $item->batch_expiry_details ?? 'Not Required',
            'shelf_life_days' => $item->shelf_life_days ? (int) $item->shelf_life_days : null,
            'minimum_shelf_life_days' => $item->minimum_shelf_life_days ? (int) $item->minimum_shelf_life_days : null,
        ]);
    }

    public function itemDetails(Item $item)
    {
        $item->loadMissing('gstTax:id,percentage');

        return response()->json([
            'id' => $item->id,
            'name' => $item->name,
            'item_code' => $item->item_code,
            'ean_upc_code' => $item->ean_upc_code,
            'cost_price' => (float) ($item->cost_price ?? 0),
            'sell_price' => (float) ($item->sell_price ?? 0),
            'mrp' => (float) ($item->mrp ?? 0),
            'gst_percent' => (float) ($item->gstTax?->percentage ?? 0),
            'batch_expiry_details' => $item->batch_expiry_details ?? 'Not Required',
            'shelf_life_days' => $item->shelf_life_days ? (int) $item->shelf_life_days : null,
            'minimum_shelf_life_days' => $item->minimum_shelf_life_days ? (int) $item->minimum_shelf_life_days : null,
        ]);
    }

    private function formOptions(?PurchaseInvoice $purchaseInvoice = null, $convertedItems = null, $supplierId = null): array
    {
        $existingItemIds = collect($purchaseInvoice?->items ?? ($convertedItems ?? []))->pluck('item_id')->filter()->unique();
        $items = $existingItemIds->isNotEmpty()
            ? Item::whereIn('id', $existingItemIds)->with('gstTax:id,percentage')->get([
                'id', 'name', 'item_code', 'ean_upc_code', 'cost_price', 'sell_price', 'mrp', 'gst_tax_id',
                'batch_expiry_details', 'shelf_life_days', 'minimum_shelf_life_days',
            ])
            : collect();

        $activeSupplierId = $supplierId ?? $purchaseInvoice?->supplier_id;

        $purchaseOrders = collect();
        $user = auth()->user();
        $isGlobalAdmin = ! $user || $user->branch_id === null || $user->hasRole(['Owner', 'Admin', 'Super Admin', 'Administrator']) || $user->email === 'admin@urbanpos.com';

        if ($activeSupplierId) {
            $poQuery = PurchaseOrder::where('supplier_id', $activeSupplierId)
                ->where(function ($q) use ($purchaseInvoice) {
                    $q->where('status', 'Open');
                    if ($purchaseInvoice?->purchase_order_id) {
                        $q->orWhere('id', $purchaseInvoice->purchase_order_id);
                    }
                });

            if (! $isGlobalAdmin && $user->branch_id) {
                $poQuery->where('branch_id', $user->branch_id);
            }

            $purchaseOrders = $poQuery->orderBy('po_number')->pluck('po_number', 'id');
        }

        $branches = (! $isGlobalAdmin && $user->branch_id)
            ? Branch::where('id', $user->branch_id)->pluck('name', 'id')
            : Branch::where('status', true)->orderBy('name')->pluck('name', 'id');

        return [
            'suppliers' => Supplier::where('status', true)->orderBy('name')->pluck('name', 'id'),
            'branches' => $branches,
            'items' => $items,
            'purchaseOrders' => $purchaseOrders,
        ];
    }

    private function computeLines(array $items, array $header, ?PurchaseInvoice $existingInvoice = null): array
    {
        $itemsById = Item::with('gstTax')->whereIn('id', collect($items)->pluck('item_id')->unique())->get()->keyBy('id');
        $supplier = isset($header['supplier_id']) ? Supplier::find($header['supplier_id']) : null;
        $isInterstate = ! empty($header['purchase_type'])
            ? ($header['purchase_type'] === 'Interstate')
            : ($supplier && $supplier->isInterstate());

        $totalHeaderDiscount = (float) ($header['scheme_item_disc_amt'] ?? 0) + (float) ($header['other_disc_amt'] ?? 0);

        // Pre-calculate line base after item-level discount
        $lineBases = [];
        $totalBaseAfterItemDisc = 0.0;

        foreach ($items as $idx => $line) {
            $qty = (float) $line['qty'];
            $costPrice = (float) $line['cost_price'];
            $base = $qty * $costPrice;

            $discPercent = (float) ($line['disc_percent'] ?? 0);
            $discAmount = (float) ($line['disc_amount'] ?? 0);

            // Synchronize discount percentage and amount
            if ($discAmount <= 0 && $discPercent > 0 && $base > 0) {
                $discAmount = round($base * $discPercent / 100, 2);
            } elseif ($discAmount > 0 && $discPercent <= 0 && $base > 0) {
                $discPercent = round(($discAmount / $base) * 100, 2);
            }

            $baseAfterDisc = max(0, $base - $discAmount);
            $lineBases[$idx] = [
                'base' => $base,
                'disc_percent' => $discPercent,
                'disc_amount' => $discAmount,
                'base_after_disc' => $baseAfterDisc,
            ];
            $totalBaseAfterItemDisc += $baseAfterDisc;
        }

        // Allocate header discount (Scheme ItemDiscAmt + OtherDiscAmt) on basic cost without GST
        $allocatedExtraDeductions = [];
        $remainingDiscount = $totalHeaderDiscount;
        $count = count($items);
        $i = 0;

        foreach ($items as $idx => $line) {
            $i++;
            $baseAfterDisc = $lineBases[$idx]['base_after_disc'];
            if ($totalBaseAfterItemDisc > 0 && $totalHeaderDiscount > 0) {
                if ($i === $count) {
                    $extra = round($remainingDiscount, 2);
                } else {
                    $extra = round(($baseAfterDisc / $totalBaseAfterItemDisc) * $totalHeaderDiscount, 2);
                    $remainingDiscount -= $extra;
                }
            } else {
                $extra = 0.0;
            }
            $allocatedExtraDeductions[$idx] = max(0, $extra);
        }

        return collect($items)->map(function ($line, $idx) use ($itemsById, $isInterstate, $lineBases, $allocatedExtraDeductions, $existingInvoice) {
            $qty = (float) $line['qty'];
            $costPrice = (float) $line['cost_price'];
            $item = $itemsById[$line['item_id']];
            $baseInfo = $lineBases[$idx];
            $extraDeduction = $allocatedExtraDeductions[$idx] ?? 0.0;

            // Historical GST rate preservation: if invoice already existed, retain the originally saved rate
            $existingGst = $existingInvoice?->items?->firstWhere('item_id', $line['item_id'])?->gst_percent;
            $overrideGst = $existingGst !== null ? (float) $existingGst : null;

            $tax = $this->taxEngine->calculate(
                $qty,
                $costPrice,
                $item,
                $baseInfo['disc_percent'],
                $baseInfo['disc_amount'],
                $extraDeduction,
                $isInterstate,
                isTaxInclusive: false,
                overrideGstPercent: $overrideGst
            );

            $effectiveDiscPercent = $tax['disc_amount'] > 0 && $baseInfo['base'] > 0
                ? round(($tax['disc_amount'] / $baseInfo['base']) * 100, 2)
                : $baseInfo['disc_percent'];

            $freeQty = (float) ($line['free_qty'] ?? 0);
            $totalQty = $qty + $freeQty;
            $baseCostAfterAllDisc = max(0, ($qty * $costPrice) - (float) ($baseInfo['disc_amount'] ?? 0) - $extraDeduction);
            $effectiveCost = $totalQty > 0 ? round($baseCostAfterAllDisc / $totalQty, 4) : $costPrice;

            return [
                'item_id' => $line['item_id'],
                'batch_no' => ! empty($line['batch_no']) ? trim($line['batch_no']) : null,
                'exp_date' => $this->normalizeDate($line['exp_date'] ?? null),
                'qty' => $qty,
                'free_qty' => $freeQty,
                'cost_price' => $costPrice,
                'effective_cost' => $effectiveCost,
                'sell_price' => (float) ($line['sell_price'] ?? 0),
                'mrp' => (float) ($line['mrp'] ?? 0),
                'disc_percent' => $effectiveDiscPercent,
                'disc_amount' => $tax['disc_amount'],
                'gst_percent' => $tax['gst_percent'],
                'gst_tax_amount' => $tax['gst_tax_amount'],
                'cgst_amount' => $tax['cgst_amount'],
                'sgst_amount' => $tax['sgst_amount'],
                'igst_amount' => $tax['igst_amount'],
                'net_amount' => $tax['net_amount'],
            ];
        })->all();
    }

    /**
     * When batch_no is left blank on a line with an expiry date, generate a deterministic
     * batch label in "{dd/mm/yyyy}-{INV_PREFIX}-{INV_SEQ}" format (e.g. "30/01/2028-PI02-000140").
     */
    private function populateDefaultBatchNumbers(array $lines, string $invoiceNumber): array
    {
        $cleanInv = trim($invoiceNumber);
        $parts = explode('/', $cleanInv);
        $invTag = count($parts) >= 3
            ? ($parts[0].'-'.$parts[count($parts) - 1])
            : str_replace('/', '-', $cleanInv);

        return array_map(function (array $line) use ($invTag) {
            if (empty($line['batch_no']) && ! empty($line['exp_date'])) {
                $expDmy = Carbon::parse($line['exp_date'])->format('d/m/Y');
                $line['batch_no'] = "{$expDmy}-{$invTag}";
            }

            return $line;
        }, $lines);
    }

    private function computeTotals(array $lines, array $data): array
    {
        $collection = collect($lines);
        $freight = (float) ($data['header']['freight'] ?? 0);
        $roundOff = (float) ($data['header']['round_off'] ?? 0);
        $tcsAmount = (float) ($data['header']['tcs_amount'] ?? 0);

        return [
            'item_disc_amount' => $collection->sum('disc_amount'),
            'disc_amount' => $collection->sum('disc_amount'),
            'total_gst' => $collection->sum('gst_tax_amount'),
            'total_cgst' => $collection->sum('cgst_amount'),
            'total_sgst' => $collection->sum('sgst_amount'),
            'total_igst' => $collection->sum('igst_amount'),
            'total_qty' => $collection->sum('qty') + $collection->sum('free_qty'),
            'total' => round($collection->sum('net_amount') + $freight + $roundOff + $tcsAmount, 2),
        ];
    }

    public function checkSupplierInv(Request $request)
    {
        $supplierId = $request->query('supplier_id');
        $invNo = strtoupper(trim((string) $request->query('supplier_inv_no')));
        $ignoreId = $request->query('ignore_id');

        if (! $supplierId || ! $invNo) {
            return response()->json([
                'is_duplicate' => false,
            ]);
        }

        $existing = PurchaseInvoice::where('supplier_id', $supplierId)
            ->where('supplier_inv_no', $invNo)
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->first();

        $editUrl = $existing ? route('purchase.purchase-invoices.edit', $existing->id) : null;

        return response()->json([
            'is_duplicate' => (bool) $existing,
            'existing_invoice_id' => $existing?->id,
            'existing_invoice_number' => $existing?->invoice_number,
            'edit_url' => $editUrl,
            'message' => $existing
                ? "Supplier Invoice Number '{$invNo}' is already recorded in {$existing->invoice_number} for this supplier."
                : null,
        ]);
    }

    /**
     * AJAX endpoint: return previous purchase invoices for a given supplier with search & date filters.
     */
    public function supplierInvoices(Request $request, Supplier $supplier)
    {
        $query = PurchaseInvoice::where('supplier_id', $supplier->id)
            ->latest('invoice_date')
            ->latest('id');

        if ($request->filled('search')) {
            $term = trim((string) $request->input('search'));
            $query->where(function ($q) use ($term) {
                $q->where('invoice_number', 'like', "%{$term}%")
                    ->orWhere('supplier_inv_no', 'like', "%{$term}%")
                    ->orWhere('grn_number', 'like', "%{$term}%");
            });
        }

        if ($request->filled('date_from')) {
            $query->whereDate('invoice_date', '>=', $request->input('date_from'));
        }

        if ($request->filled('date_to')) {
            $query->whereDate('invoice_date', '<=', $request->input('date_to'));
        }

        $invoices = $query->limit(100)->get()
            ->map(function ($inv) {
                $dateFormatted = $inv->invoice_date
                    ? $inv->invoice_date->format('d-m-Y')
                    : ($inv->supplier_inv_date ? $inv->supplier_inv_date->format('d-m-Y') : ($inv->created_at ? $inv->created_at->format('d-m-Y') : '-'));

                return [
                    'id' => $inv->id,
                    'invoice_number' => $inv->invoice_number,
                    'supplier_inv_no' => $inv->supplier_inv_no ?: '-',
                    'date' => $dateFormatted,
                    'amount' => number_format((float) ($inv->supplier_inv_amount ?: $inv->total), 2),
                    'total' => number_format((float) $inv->total, 2),
                    'view_url' => route('purchase.purchase-invoices.show', $inv->id),
                ];
            });

        return response()->json([
            'supplier' => [
                'id' => $supplier->id,
                'name' => $supplier->name,
            ],
            'count' => $invoices->count(),
            'invoices' => $invoices,
        ]);
    }

    private function validateData(Request $request, ?int $id = null): array
    {
        if ($request->filled('supplier_inv_no')) {
            $request->merge(['supplier_inv_no' => strtoupper(trim((string) $request->input('supplier_inv_no')))]);
        }
        if ($request->filled('invoice_number')) {
            $request->merge(['invoice_number' => strtoupper(trim((string) $request->input('invoice_number')))]);
        }

        foreach (['invoice_date', 'grn_date', 'supplier_inv_date'] as $dateField) {
            if ($request->filled($dateField)) {
                $normalized = DateHelper::normalize($request->input($dateField));
                if ($normalized) {
                    $request->merge([$dateField => $normalized]);
                }
            }
        }

        if ($request->has('items') && is_array($request->input('items'))) {
            $items = $request->input('items');
            $itemsUpdated = false;
            foreach ($items as &$itm) {
                if (! empty($itm['exp_date'])) {
                    $normExp = DateHelper::normalize($itm['exp_date']);
                    if ($normExp) {
                        $itm['exp_date'] = $normExp;
                        $itemsUpdated = true;
                    }
                }
            }
            if ($itemsUpdated) {
                $request->merge(['items' => $items]);
            }
        }

        $today = date('Y-m-d');
        $headerRules = [
            'invoice_date' => ['required', 'date', "before_or_equal:{$today}"],
            'supplier_id' => ['required', 'exists:suppliers,id'],
            'branch_id' => ['required', 'exists:branches,id'],
            'purchase_order_id' => ['nullable', 'exists:purchase_orders,id'],
            'purchase_receipt_note_id' => ['nullable', 'exists:purchase_receipt_notes,id'],
            'grn_number' => ['nullable', 'string', 'max:100'],
            'grn_date' => ['nullable', 'date', "before_or_equal:{$today}"],
            'supplier_inv_no' => ['nullable', 'string', 'max:100'],
            'supplier_inv_date' => ['nullable', 'date', "before_or_equal:{$today}"],
            'supplier_inv_amount' => ['nullable', 'numeric', 'min:0'],
            'purchase_type' => ['required', 'in:Local,Interstate'],
            'c_form' => ['required', 'in:Against C-Form,No Forms'],
            'freight' => ['nullable', 'numeric', 'min:0'],
            'round_off' => ['nullable', 'numeric'],
            'scheme_item_disc_amt' => ['nullable', 'numeric', 'min:0'],
            'scheme_item_disc_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'other_disc_amt' => ['nullable', 'numeric', 'min:0'],
            'total_extra_cess' => ['nullable', 'numeric', 'min:0'],
            'tcs_amount' => ['nullable', 'numeric', 'min:0'],
            'total_weight' => ['nullable', 'numeric', 'min:0'],
            'remarks' => ['nullable', 'string'],
            'message' => ['nullable', 'string'],
            'posting_key' => ['nullable', 'string', 'max:100'],
        ];

        $headerMessages = [
            'invoice_date.before_or_equal' => 'Future date is not allowed for Invoice Date.',
            'grn_date.before_or_equal' => 'Future date is not allowed for GRN Date.',
            'supplier_inv_date.before_or_equal' => 'Future date is not allowed for Supplier Inv Date.',
        ];

        // Apply dynamic field validations configured in Admin Configuration
        $dynamicService = app(DynamicValidationService::class);
        $dynamicService->applyTo('purchase_invoices', $headerRules, $headerMessages);

        if (empty($id)) {
            // On create, grn_number is an auto-generated system sequence and readonly in UI.
            // If multiple systems open the create form at the same time, all receive the same preview GRN.
            // When one system saves first, the other system must NOT fail with "The grn number has already been taken".
            // Instead, store() automatically assigns the next fresh unique GRN inside the database transaction.
            if (isset($headerRules['grn_number'])) {
                $headerRules['grn_number'] = array_values(array_filter($headerRules['grn_number'], function ($r) {
                    return ! ($r instanceof Unique) && ! str_starts_with((string) $r, 'unique');
                }));
            }
        }

        $header = $request->validate($headerRules, $headerMessages);

        $user = auth()->user();
        if ($user && $user->branch_id !== null && ! $user->hasRole(['Owner', 'Admin', 'Super Admin', 'Administrator']) && $user->email !== 'admin@urbanpos.com') {
            $header['branch_id'] = (int) $user->branch_id;
        }

        if (empty($header['purchase_type'])) {
            $supplier = Supplier::find($header['supplier_id'] ?? null);
            $header['purchase_type'] = ($supplier && $supplier->isInterstate()) ? 'Interstate' : 'Local';
        }

        if (! empty($header['supplier_inv_no'])) {
            $header['supplier_inv_no'] = strtoupper(trim($header['supplier_inv_no']));
        }
        if (! empty($header['invoice_number'])) {
            $header['invoice_number'] = strtoupper(trim($header['invoice_number']));
        }

        $configs = $dynamicService->getConfigsForModule('purchase_invoices');

        if (! empty($header['supplier_inv_no']) && ($configs['supplier_inv_no']->is_unique ?? true)) {
            $duplicateSupplierInv = PurchaseInvoice::where('supplier_id', $header['supplier_id'])
                ->where('supplier_inv_no', $header['supplier_inv_no'])
                ->when($id, fn ($q) => $q->where('id', '!=', $id))
                ->exists();
            if ($duplicateSupplierInv) {
                $msg = ! empty($configs['supplier_inv_no']->custom_error_message)
                    ? $configs['supplier_inv_no']->custom_error_message
                    : "Supplier Invoice Number '{$header['supplier_inv_no']}' is already recorded for this supplier.";
                throw ValidationException::withMessages([
                    'supplier_inv_no' => $msg,
                ]);
            }
        }

        if (! empty($id) && ! empty($header['grn_number']) && ($configs['grn_number']->is_unique ?? true)) {
            $duplicateGrn = PurchaseInvoice::where('grn_number', $header['grn_number'])
                ->where('id', '!=', $id)
                ->exists();
            if ($duplicateGrn) {
                $msg = ! empty($configs['grn_number']->custom_error_message)
                    ? $configs['grn_number']->custom_error_message
                    : "GRN Number '{$header['grn_number']}' already exists. Please use a unique GRN Number.";
                throw ValidationException::withMessages([
                    'grn_number' => $msg,
                ]);
            }
        }

        // No time/content heuristic here: a supplier can legitimately send two same-amount invoices.
        // Same supplier_inv_no is rejected above; double-submit is handled by posting_key in store().

        $header['invoice_date'] = $this->normalizeDate($header['invoice_date']);
        $header['grn_date'] = $this->normalizeDate($header['grn_date'] ?? null);
        $header['supplier_inv_date'] = $this->normalizeDate($header['supplier_inv_date'] ?? null);

        $header['freight'] = (float) ($header['freight'] ?? 0);
        $header['round_off'] = (float) ($header['round_off'] ?? 0);
        $header['scheme_item_disc_amt'] = (float) ($header['scheme_item_disc_amt'] ?? 0);
        $header['scheme_item_disc_percent'] = (float) ($header['scheme_item_disc_percent'] ?? 0);
        $header['other_disc_amt'] = (float) ($header['other_disc_amt'] ?? 0);
        $header['total_extra_cess'] = (float) ($header['total_extra_cess'] ?? 0);
        $header['tcs_amount'] = (float) ($header['tcs_amount'] ?? 0);
        $header['total_weight'] = (float) ($header['total_weight'] ?? 0);

        $validator = Validator::make($request->all(), [
            'items' => ['required', 'array', 'min:1'],
            'items.*.item_id' => ['required', 'exists:items,id'],
            'items.*.batch_no' => ['nullable', 'string', 'max:100'],
            'items.*.exp_date' => ['nullable', 'date'],
            'items.*.qty' => ['required', 'integer', 'min:1'],
            'items.*.free_qty' => ['nullable', 'integer', 'min:0'],
            'items.*.cost_price' => ['required', 'numeric', 'min:0'],
            'items.*.sell_price' => ['nullable', 'numeric', 'min:0'],
            'items.*.mrp' => ['nullable', 'numeric', 'min:0'],
            'items.*.disc_percent' => ['nullable', 'numeric', 'min:0'],
            'items.*.disc_amount' => ['nullable', 'numeric', 'min:0'],
            'items.*.gst_percent' => ['nullable', 'numeric', 'min:0'],
            'items.*.gst_tax_amount' => ['nullable', 'numeric', 'min:0'],
        ]);

        $validator->after(function ($v) use ($request) {
            $rawItems = $request->input('items', []);
            if (! is_array($rawItems)) {
                return;
            }

            $itemIds = collect($rawItems)->pluck('item_id')->filter()->unique();
            $itemsMap = Item::whereIn('id', $itemIds)->get()->keyBy('id');

            $totalHeaderDiscount = (float) ($request->input('scheme_item_disc_amt') ?? 0)
                + (float) ($request->input('other_disc_amt') ?? 0);

            $totalBaseAfterItemDisc = 0.0;
            $lineBases = [];
            foreach ($rawItems as $idx => $line) {
                $qty = (float) ($line['qty'] ?? 0);
                $cost = (float) ($line['cost_price'] ?? 0);
                $disc = (float) ($line['disc_amount'] ?? 0);
                $baseAfter = max(0, ($qty * $cost) - $disc);
                $lineBases[$idx] = $baseAfter;
                $totalBaseAfterItemDisc += $baseAfter;
            }

            $allocatedHeaderDiscounts = [];
            $remDisc = $totalHeaderDiscount;
            $cnt = count($rawItems);
            $curr = 0;
            foreach ($rawItems as $idx => $line) {
                $curr++;
                if ($totalBaseAfterItemDisc > 0 && $totalHeaderDiscount > 0) {
                    if ($curr === $cnt) {
                        $allocated = round($remDisc, 2);
                    } else {
                        $allocated = round(($lineBases[$idx] / $totalBaseAfterItemDisc) * $totalHeaderDiscount, 2);
                        $remDisc -= $allocated;
                    }
                } else {
                    $allocated = 0.0;
                }
                $allocatedHeaderDiscounts[$idx] = max(0, $allocated);
            }

            foreach ($rawItems as $idx => $line) {
                $itemId = $line['item_id'] ?? null;
                $itemModel = $itemsMap->get($itemId);
                if (! $itemModel) {
                    continue;
                }

                $batchExpiry = $itemModel->batch_expiry_details ?? 'Not Required';
                if (in_array($batchExpiry, ['Mandatory', 'Days', 'Month'], true)) {
                    if (empty($line['exp_date'])) {
                        $rowNum = $idx + 1;
                        $v->errors()->add(
                            "items.{$idx}.exp_date",
                            "Expiry date is mandatory for item '{$itemModel->name}' (Row #{$rowNum}) because its Batch/Expiry setting is '{$batchExpiry}'."
                        );
                    }
                }

                if (! empty($line['exp_date'])) {
                    $todayIndia = Carbon::now('Asia/Kolkata')->startOfDay();
                    try {
                        $expCarbon = Carbon::parse($line['exp_date'], 'Asia/Kolkata')->startOfDay();
                        if ($expCarbon->lt($todayIndia)) {
                            $rowNum = $idx + 1;
                            $v->errors()->add(
                                "items.{$idx}.exp_date",
                                "Item '{$itemModel->name}' (Row #{$rowNum}): Expired products cannot be entered into Purchase Invoice. Expiry date ({$line['exp_date']}) is in the past."
                            );
                        }
                    } catch (\Exception $e) {
                        $rowNum = $idx + 1;
                        $v->errors()->add(
                            "items.{$idx}.exp_date",
                            "Item '{$itemModel->name}' (Row #{$rowNum}): Invalid expiry date format."
                        );
                    }
                }

                // Rule: Sell Price must be greater than Landing Cost / Cost Price
                $costPrice = (float) ($line['cost_price'] ?? 0);
                $qty = (float) ($line['qty'] ?? 0);
                $freeQty = (float) ($line['free_qty'] ?? 0);
                $discAmount = (float) ($line['disc_amount'] ?? 0);
                $extraDisc = $allocatedHeaderDiscounts[$idx] ?? 0.0;
                $totalQty = $qty + $freeQty;
                $landingCost = $totalQty > 0 ? max(0, ($qty * $costPrice) - $discAmount - $extraDisc) / $totalQty : $costPrice;
                $benchmarkCost = $landingCost > 0 ? $landingCost : $costPrice;

                $mrp = (float) ($line['mrp'] ?? 0);
                if (isset($line['sell_price']) && $line['sell_price'] !== null && $line['sell_price'] !== '') {
                    $sellPrice = (float) $line['sell_price'];
                    if ($benchmarkCost > 0 && $sellPrice <= $benchmarkCost) {
                        $rowNum = $idx + 1;
                        $v->errors()->add(
                            "items.{$idx}.sell_price",
                            "Item '{$itemModel->name}' (Row #{$rowNum}): Sell price (₹{$sellPrice}) must be greater than Landing Cost (₹".number_format($benchmarkCost, 2).').'
                        );
                    }
                    if ($mrp > 0 && $sellPrice > $mrp) {
                        $rowNum = $idx + 1;
                        $v->errors()->add(
                            "items.{$idx}.sell_price",
                            "Item '{$itemModel->name}' (Row #{$rowNum}): Sell price (₹{$sellPrice}) must not exceed MRP (₹{$mrp}) (Sell price must be <= MRP)."
                        );
                    }
                }
            }
        });

        $validated = $validator->validate();

        return ['header' => $header, 'items' => $validated['items']];
    }
}
