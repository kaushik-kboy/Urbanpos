<?php

namespace App\Http\Controllers\Sales;

use App\Http\Controllers\Concerns\HasSorting;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Item;
use App\Models\ItemStock;
use App\Models\SalesBill;
use App\Models\SalesBillItem;
use App\Models\SalesReturn;
use App\Services\Accounting\FinancialYearGuard;
use App\Services\Accounting\LedgerPostingService;
use App\Services\Audit\AuditLogger;
use App\Services\Inventory\StockLedgerService;
use App\Services\Tax\TaxEngine;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SalesReturnController extends Controller
{
    use HasSorting;
    public function __construct(
        private LedgerPostingService $ledgerPosting,
        private StockLedgerService $stockLedger,
        private TaxEngine $taxEngine,
        private AuditLogger $auditLogger,
        private FinancialYearGuard $financialYearGuard,
    ) {
    }

    public function index(Request $request)
    {
        $query = SalesReturn::with(['customer', 'branch', 'salesBill']);

        if ($request->filled('search')) {
            $term = trim($request->input('search'));
            $query->where(function ($q) use ($term) {
                $q->where('return_number', 'like', "%{$term}%")
                    ->orWhereHas('salesBill', fn ($bq) => $bq->where('bill_number', 'like', "%{$term}%"))
                    ->orWhereHas('customer', function ($cq) use ($term) {
                        $cq->where('name', 'like', "%{$term}%")
                            ->orWhere('mobile', 'like', "%{$term}%")
                            ->orWhere('phone', 'like', "%{$term}%");
                    });
            });
        }

        if ($request->filled('date_from')) {
            $query->whereDate('return_date', '>=', $request->input('date_from'));
        }

        if ($request->filled('date_to')) {
            $query->whereDate('return_date', '<=', $request->input('date_to'));
        }

        $branchFilter = $this->resolveBranchFilter($request);
        if ($branchFilter !== 'all') {
            $query->where('branch_id', $branchFilter);
        }

        if ($request->filled('customer_id')) {
            $query->where('customer_id', $request->input('customer_id'));
        }

        if ($request->filled('return_mode')) {
            $query->where('return_mode', $request->input('return_mode'));
        }

        $allowedSorts = [
            'return_number' => 'return_number',
            'return_date' => 'return_date',
            'customer' => fn ($q, $dir) => $q->orderBy(
                Customer::select('name')->whereColumn('customers.id', 'sales_returns.customer_id'),
                $dir
            ),
            'bill_number' => fn ($q, $dir) => $q->orderBy(
                SalesBill::select('bill_number')->whereColumn('sales_bills.id', 'sales_returns.sales_bill_id'),
                $dir
            ),
            'total_amount' => 'total_amount',
            'return_mode' => 'return_mode',
            'id' => 'id',
        ];
        $this->applySorting($query, $allowedSorts, ['return_date' => 'desc', 'id' => 'desc']);

        $salesReturns = $query->paginate(20)->withQueryString();
        $branches = Branch::orderBy('name')->pluck('name', 'id');
        $customers = Customer::where('status', true)->orderBy('name')->limit(30)->get(['id', 'name', 'mobile'])
            ->mapWithKeys(fn ($c) => [$c->id => $c->mobile ? "{$c->name} ({$c->mobile})" : $c->name]);
        $returnModes = ['Cash', 'Credit Note', 'Replacement'];

        return view('sales.sales-returns.index', compact('salesReturns', 'branches', 'customers', 'returnModes', 'branchFilter'));
    }

    public function create(Request $request)
    {
        $presetCustId = $request->filled('customer_id') ? (int) $request->input('customer_id') : null;
        $presetBillId = $request->filled('sales_bill_id') ? (int) $request->input('sales_bill_id') : null;

        $options = $this->formOptions(null, $presetCustId, $presetBillId);
        $options['presetCustomerId'] = $presetCustId;
        $options['presetBillId'] = $presetBillId;

        return view('sales.sales-returns.create', $options);
    }

    public function store(Request $request)
    {
        // Idempotency FIRST: a retry / double-click / refresh of a submit that already committed must
        // get that document back, not a quantity-validation error caused by its own first submit.
        if ($postingKey = $request->input('posting_key')) {
            if ($existing = SalesReturn::where('posting_key', $postingKey)->first()) {
                return redirect()->route('sales.sales-returns.index')->with('status', "Sales Return {$existing->return_number} created successfully.");
            }
        }

        $data = $this->validateData($request);
        $this->financialYearGuard->assertOpenForPosting($data['header']['return_date']);


        try {
            $salesReturn = DB::transaction(function () use ($data) {
                // Mutex: the customer row (every return - billed or not - draws on the same customer-wide pool)
                // and then the original bills. MUST be the first statements of the transaction so the consistent
                // reads below see every return committed by whoever held the lock before us.
                Customer::whereKey($data['header']['customer_id'])->lockForUpdate()->first();
                $allBillIds = collect($data['items'])->pluck('sales_bill_id')->filter()->unique()->all();
                if (! empty($data['header']['sales_bill_id'])) {
                    $allBillIds[] = (int) $data['header']['sales_bill_id'];
                }
                $allBillIds = array_unique(array_filter($allBillIds));
                if (! empty($allBillIds)) {
                    SalesBill::whereIn('id', $allBillIds)->lockForUpdate()->get();
                }

                // A double-click / retry with the same posting_key queued behind the first
                // submit: hand back the document that submit created instead of failing.
                if (! empty($data['header']['posting_key'])
                    && ($duplicate = SalesReturn::where('posting_key', $data['header']['posting_key'])->first())) {
                    return $duplicate;
                }

                $this->assertReturnableAgainstBill($data['header'], $data['items'], null);

                $lines = $this->computeLines($data['items'], $data['header']);
                $totals = $this->computeTotals($lines, $data);

                // GSTR-1 posting-time snapshot — same reasoning as SalesBillController::store().
                $customerGstin = !empty($data['header']['customer_id'])
                    ? \App\Models\Customer::where('id', $data['header']['customer_id'])->value('gst_no')
                    : null;

                $headerBranchId = !empty($data['header']['branch_id']) ? (int) $data['header']['branch_id'] : null;
                $headerReturnDate = $data['header']['return_date'] ?? null;

                $salesReturn = SalesReturn::create(array_merge($data['header'], $totals, [
                    'return_number' => $this->nextNumber($headerBranchId, $headerReturnDate),
                    'customer_gstin' => $customerGstin ?: null,
                ]));

                $createdItems = $salesReturn->items()->createMany($lines);
                $this->postStock($createdItems, $salesReturn);
                $this->ledgerPosting->postSalesReturn($salesReturn);

                return $salesReturn;
            });
        } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
            // Same posting_key raced past the pre-check (no bill to lock on): the unique index
            // guarantees only one committed - return that one rather than a 500.
            $existing = ! empty($data['header']['posting_key'])
                ? SalesReturn::where('posting_key', $data['header']['posting_key'])->first()
                : null;
            if (! $existing) {
                throw $e;
            }
            $salesReturn = $existing;
        }

        if (config('services.followup_sync.enabled', false) && $salesReturn->customer_id) {
            try {
                \App\Jobs\SyncCustomerToFollowUpJob::dispatch($salesReturn->customer_id, 'update');
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning("FollowUp sync failed on sales return {$salesReturn->return_number}: " . $e->getMessage());
            }
        }

        return redirect()->route('sales.sales-returns.index')->with('status', "Sales Return {$salesReturn->return_number} created successfully.");
    }

    public function show(SalesReturn $salesReturn)
    {
        $salesReturn->load(['customer', 'branch', 'salesBill', 'items.item', 'items.salesBill']);

        return view('sales.sales-returns.show', compact('salesReturn'));
    }

    public function print(SalesReturn $salesReturn)
    {
        $salesReturn->load(['customer', 'branch', 'salesBill', 'items.item', 'items.salesBill']);

        return view('sales.sales-returns.print', compact('salesReturn'));
    }

    public function edit(SalesReturn $salesReturn)
    {
        $salesReturn->load(['customer', 'items.item', 'items.salesBill']);

        return view('sales.sales-returns.edit', array_merge(['salesReturn' => $salesReturn], $this->formOptions($salesReturn)));
    }

    public function update(Request $request, SalesReturn $salesReturn)
    {
        $salesReturn->assertEditable();

        $data = $this->validateData($request);
        $this->financialYearGuard->assertOpenForPosting($data['header']['return_date']);
        $oldItemIds = $salesReturn->items()->pluck('item_id')->filter()->unique()->toArray();

        DB::transaction(function () use ($data, $salesReturn, $oldItemIds) {
            SalesReturn::whereKey($salesReturn->id)->lockForUpdate()->first();
            Customer::whereKey($data['header']['customer_id'])->lockForUpdate()->first();
            $allBillIds = collect($data['items'])->pluck('sales_bill_id')->filter()->unique()->all();
            if (! empty($data['header']['sales_bill_id'])) {
                $allBillIds[] = (int) $data['header']['sales_bill_id'];
            }
            $allBillIds = array_unique(array_filter($allBillIds));
            if (! empty($allBillIds)) {
                SalesBill::whereIn('id', $allBillIds)->lockForUpdate()->get();
            }
            $this->assertReturnableAgainstBill($data['header'], $data['items'], $salesReturn->id);

            // Reverse the previous version's stock/ledger effect (allow temporary intermediate state while updating)
            $this->stockLedger->reverseByReference(SalesReturn::class, $salesReturn->id, allowTemporaryNegative: true);

            $lines = $this->computeLines($data['items'], $data['header']);
            $totals = $this->computeTotals($lines, $data);

            $salesReturn->update(array_merge($data['header'], $totals));
            $salesReturn->items()->delete();
            $createdItems = $salesReturn->items()->createMany($lines);

            $this->postStock($createdItems, $salesReturn);
            $this->ledgerPosting->postSalesReturn($salesReturn);

            $this->assertNoNegativeStockForReturn($salesReturn, $oldItemIds);
        });

        if (config('services.followup_sync.enabled', false) && $salesReturn->customer_id) {
            try {
                \App\Jobs\SyncCustomerToFollowUpJob::dispatch($salesReturn->customer_id, 'update');
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning("FollowUp sync failed on sales return {$salesReturn->return_number}: " . $e->getMessage());
            }
        }

        return redirect()->route('sales.sales-returns.index')->with('status', "Sales Return {$salesReturn->return_number} updated successfully.");
    }

    public function destroy(SalesReturn $salesReturn)
    {
        // No assertEditable() guard here: destroy() already IS the cancel/reversal action.
        $oldValues = $salesReturn->only(['return_number', 'return_date', 'customer_id', 'branch_id', 'total', 'status']);

        DB::transaction(function () use ($salesReturn, $oldValues) {
            $this->stockLedger->reverseByReference(SalesReturn::class, $salesReturn->id);
            $this->ledgerPosting->reverse(SalesReturn::class, $salesReturn->id);
            $this->auditLogger->log('cancel', $salesReturn, $oldValues, null);
            $salesReturn->delete();
        });

        if (config('services.followup_sync.enabled', false) && $salesReturn->customer_id) {
            try {
                \App\Jobs\SyncCustomerToFollowUpJob::dispatch($salesReturn->customer_id, 'update');
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning("FollowUp sync failed on sales return {$salesReturn->return_number}: " . $e->getMessage());
            }
        }

        return redirect()->route('sales.sales-returns.index')->with('status', 'Sales Return deleted and stock reversed.');
    }

    /**
     * AJAX endpoint: return items from a sales bill for quick population.
     */
    public function billItems(SalesBill $salesBill, Request $request)
    {
        $ignoreReturnId = $request->integer('ignore_return_id');

        // Calculate already returned quantities for each item + expiry batch in this sales bill (excluding the return being edited)
        $alreadyReturnedRows = DB::table('sales_return_items as sri')
            ->join('sales_returns as sr', 'sr.id', '=', 'sri.sales_return_id')
            ->where(function ($q) use ($salesBill) {
                $q->where('sri.sales_bill_id', $salesBill->id)
                  ->orWhere(function ($q2) use ($salesBill) {
                      $q2->whereNull('sri.sales_bill_id')->where('sr.sales_bill_id', $salesBill->id);
                  });
            })
            ->when($ignoreReturnId, fn ($q) => $q->where('sr.id', '!=', $ignoreReturnId))
            ->select('sri.item_id', 'sri.exp_date', 'sri.qty')
            ->get();

        $returnedPool = [];
        foreach ($alreadyReturnedRows as $row) {
            $expKey = $row->exp_date ? substr((string) $row->exp_date, 0, 10) : '';
            $k = $row->item_id . '|' . $expKey;
            $returnedPool[$k] = ($returnedPool[$k] ?? 0.0) + (float) $row->qty;
        }

        $items = $salesBill->items()->with('item')->get()->map(function ($line) use (&$returnedPool) {
            $originalQty = (float) $line->qty;
            $expKey = $line->exp_date ? $line->exp_date->format('Y-m-d') : '';
            $exactKey = $line->item_id . '|' . $expKey;
            $fallbackKey = $line->item_id . '|';

            $alreadyReturned = 0.0;
            if (!empty($returnedPool[$exactKey])) {
                $take = min($originalQty, (float) $returnedPool[$exactKey]);
                $alreadyReturned += $take;
                $returnedPool[$exactKey] -= $take;
            }
            if ($expKey !== '' && $alreadyReturned < $originalQty && !empty($returnedPool[$fallbackKey])) {
                $take = min($originalQty - $alreadyReturned, (float) $returnedPool[$fallbackKey]);
                $alreadyReturned += $take;
                $returnedPool[$fallbackKey] -= $take;
            }
            $alreadyReturned = round($alreadyReturned, 4);
            $remainingQty = max(0, round($originalQty - $alreadyReturned, 4));

            $discPercent = (float) ($line->disc_percent ?? 0);
            $discAmount = 0.0;
            if ($remainingQty > 0) {
                if ($discPercent > 0) {
                    $discAmount = round((($remainingQty * (float)$line->sell_price) * $discPercent / 100), 2);
                } else if ($originalQty > 0) {
                    $discAmount = round(((float)($line->disc_amount ?? 0) / $originalQty) * $remainingQty, 2);
                }
            }

            return [
                'item_id'              => $line->item_id,
                'sales_bill_item_id'   => $line->id,
                'item_name'            => $line->item?->name ?? 'Unknown',
                'item_code'            => $line->item?->item_code ?? $line->item?->ean_upc_code ?? '',
                'batch_no'             => $line->batch_no,
                'exp_date'             => $line->exp_date ? $line->exp_date->format('Y-m-d') : null,
                'original_qty'         => $originalQty,
                'already_returned_qty' => $alreadyReturned,
                'remaining_qty'        => $remainingQty,
                'qty'                  => $remainingQty,
                'sell_price'           => (float) $line->sell_price,
                'mrp'                  => (float) ($line->mrp ?? 0),
                'disc_percent'         => $discPercent,
                'disc_amount'          => $discAmount,
                'gst_percent'          => (float) ($line->gst_percent ?? 0),
                'net_amount'           => (float) ($line->net_amount ?? 0),
            ];
        });

        $salesBill->loadMissing('customer');
        $resolvedSalesType = in_array($salesBill->sales_type, ['Local', 'Interstate']) 
            ? $salesBill->sales_type 
            : ($salesBill->customer?->sales_type ?? 'Local');

        return response()->json([
            'customer_id'  => $salesBill->customer_id,
            'branch_id'    => $salesBill->branch_id,
            'sales_type'   => $resolvedSalesType,
            'bill_number'  => $salesBill->bill_number,
            'bill_date'    => $salesBill->bill_date ? $salesBill->bill_date->format('d-m-Y') : '',
            'bill_total'   => (float) ($salesBill->total ?? 0),
            'disc_amount'  => (float) ($salesBill->disc_amount ?? 0),
            'total_gst'    => (float) ($salesBill->total_gst ?? 0),
            'round_off'    => (float) ($salesBill->round_off ?? 0),
            'items'        => $items,
        ]);
    }

    /**
     * AJAX endpoint: return all non-cancelled sales bills for a specific customer.
     */
    public function customerBills(Customer $customer, Request $request)
    {
        $ignoreReturnId = $request->integer('ignore_return_id');
        $branchId = $this->resolveActiveBranchId($request);

        $returnedRows = DB::table('sales_return_items as sri')
            ->join('sales_returns as sr', 'sr.id', '=', 'sri.sales_return_id')
            ->where('sr.customer_id', $customer->id)
            ->when($ignoreReturnId, fn ($q) => $q->where('sr.id', '!=', $ignoreReturnId))
            ->when($branchId && $branchId !== 'all', fn ($q) => $q->where('sr.branch_id', $branchId))
            ->select(
                DB::raw('COALESCE(sri.sales_bill_id, sr.sales_bill_id) as bill_id'),
                'sri.item_id',
                DB::raw('SUM(sri.qty) as returned_qty')
            )
            ->groupBy('bill_id', 'sri.item_id')
            ->get();

        $returnedByBillAndItem = [];
        foreach ($returnedRows as $row) {
            if ($row->bill_id) {
                $returnedByBillAndItem[$row->bill_id][$row->item_id] = (float) $row->returned_qty;
            }
        }

        $billsQuery = SalesBill::where('customer_id', $customer->id)
            ->where(function ($q) {
                $q->whereNull('status')->orWhere('status', '!=', 'Cancelled');
            });

        if ($branchId && $branchId !== 'all') {
            $billsQuery->where('branch_id', $branchId);
        }

        $bills = $billsQuery->with('items')
            ->latest('bill_date')
            ->get(['id', 'bill_number', 'bill_date', 'total'])
            ->map(function ($b) use ($returnedByBillAndItem) {
                $dateStr = $b->bill_date ? $b->bill_date->format('d-m-Y') : '';

                $hasReturnable = false;
                $billReturns = $returnedByBillAndItem[$b->id] ?? [];
                foreach ($b->items as $line) {
                    $orig = (float) $line->qty;
                    $ret = (float) ($billReturns[$line->item_id] ?? 0);
                    if ($orig - $ret > 0.0001) {
                        $hasReturnable = true;
                        break;
                    }
                }

                $suffix = (!$hasReturnable && $b->items->isNotEmpty()) ? ' — [Fully Returned]' : '';

                return [
                    'id' => $b->id,
                    'bill_number' => $b->bill_number,
                    'bill_date' => $dateStr,
                    'total' => (float) $b->total,
                    'is_fully_returned' => !$hasReturnable && $b->items->isNotEmpty(),
                    'label' => "{$b->bill_number} (" . ($dateStr ? $dateStr . ' - ' : '') . "₹" . number_format($b->total, 2) . "){$suffix}",
                ];
            });

        return response()->json($bills)->header('X-Customer-Sales-Type', $customer->sales_type ?? 'Local');
    }

    /**
     * AJAX endpoint: return all purchased items for a customer, grouped by sales bill,
     * with remaining returnable quantities.
     */
    public function customerPurchasedItems(Customer $customer, Request $request)
    {
        $days = $request->input('days', 30);
        $ignoreReturnId = $request->integer('ignore_return_id');
        $branchId = $this->resolveActiveBranchId($request);

        $billsQuery = SalesBill::where('customer_id', $customer->id)
            ->where(function ($q) {
                $q->whereNull('status')->orWhere('status', '!=', 'Cancelled');
            });

        if ($branchId && $branchId !== 'all') {
            $billsQuery->where('branch_id', $branchId);
        }

        if ($days !== 'all' && is_numeric($days) && (int) $days > 0) {
            $cutoff = now()->subDays((int) $days)->startOfDay();
            $billsQuery->where('bill_date', '>=', $cutoff);
        }

        $bills = $billsQuery->with(['items.item', 'branch'])->latest('bill_date')->get();

        // Calculate already returned quantities per bill, item, and expiry batch
        $alreadyReturnedRows = DB::table('sales_return_items as sri')
            ->join('sales_returns as sr', 'sr.id', '=', 'sri.sales_return_id')
            ->where('sr.customer_id', $customer->id)
            ->when($ignoreReturnId, fn ($q) => $q->where('sr.id', '!=', $ignoreReturnId))
            ->when($branchId && $branchId !== 'all', fn ($q) => $q->where('sr.branch_id', $branchId))
            ->select(
                DB::raw('COALESCE(sri.sales_bill_id, sr.sales_bill_id) as bill_id'),
                'sri.item_id',
                'sri.exp_date',
                'sri.qty'
            )
            ->get();

        $returnedMap = [];
        foreach ($alreadyReturnedRows as $row) {
            if ($row->bill_id) {
                $expKey = $row->exp_date ? substr((string) $row->exp_date, 0, 10) : '';
                $key = $row->bill_id . '|' . $row->item_id . '|' . $expKey;
                $returnedMap[$key] = ($returnedMap[$key] ?? 0.0) + (float) $row->qty;
            }
        }

        $resultBills = [];
        $totalItemsCount = 0;
        $totalReturnableItemsCount = 0;

        foreach ($bills as $bill) {
            $billItems = [];
            foreach ($bill->items as $line) {
                $totalItemsCount++;
                $origQty = (float) $line->qty;
                $expKey = $line->exp_date ? $line->exp_date->format('Y-m-d') : '';
                $exactKey = $bill->id . '|' . $line->item_id . '|' . $expKey;
                $fallbackKey = $bill->id . '|' . $line->item_id . '|';

                $alreadyRet = 0.0;
                if (!empty($returnedMap[$exactKey])) {
                    $take = min($origQty, (float) $returnedMap[$exactKey]);
                    $alreadyRet += $take;
                    $returnedMap[$exactKey] -= $take;
                }
                if ($expKey !== '' && $alreadyRet < $origQty && !empty($returnedMap[$fallbackKey])) {
                    $take = min($origQty - $alreadyRet, (float) $returnedMap[$fallbackKey]);
                    $alreadyRet += $take;
                    $returnedMap[$fallbackKey] -= $take;
                }
                $alreadyRet = round($alreadyRet, 4);
                $remQty = max(0, round($origQty - $alreadyRet, 4));

                if ($remQty > 0) {
                    $totalReturnableItemsCount++;
                }

                $discPercent = (float) ($line->disc_percent ?? 0);
                $discAmount = 0.0;
                if ($remQty > 0) {
                    if ($discPercent > 0) {
                        $discAmount = round((($remQty * (float)$line->sell_price) * $discPercent / 100), 2);
                    } else if ($origQty > 0) {
                        $discAmount = round(((float)($line->disc_amount ?? 0) / $origQty) * $remQty, 2);
                    }
                }

                $billItems[] = [
                    'sales_bill_item_id'   => $line->id,
                    'sales_bill_id'        => $bill->id,
                    'bill_number'          => $bill->bill_number,
                    'bill_date'            => $bill->bill_date ? $bill->bill_date->format('d-m-Y') : '',
                    'item_id'              => $line->item_id,
                    'item_name'            => $line->item?->name ?? 'Unknown',
                    'item_code'            => $line->item?->item_code ?? $line->item?->ean_upc_code ?? '',
                    'batch_no'             => $line->batch_no,
                    'exp_date'             => $line->exp_date ? $line->exp_date->format('Y-m-d') : null,
                    'original_qty'         => $origQty,
                    'already_returned_qty' => $alreadyRet,
                    'remaining_qty'        => $remQty,
                    'qty'                  => $remQty,
                    'sell_price'           => (float) $line->sell_price,
                    'mrp'                  => (float) ($line->mrp ?? 0),
                    'disc_percent'         => $discPercent,
                    'disc_amount'          => $discAmount,
                    'gst_percent'          => (float) ($line->gst_percent ?? 0),
                    'net_amount'           => (float) ($line->net_amount ?? 0),
                ];
            }

            $dateStr = $bill->bill_date ? $bill->bill_date->format('d-m-Y') : '';
            $resultBills[] = [
                'id'                      => $bill->id,
                'bill_number'             => $bill->bill_number,
                'bill_date'               => $dateStr,
                'branch_name'             => $bill->branch?->name ?? '',
                'total'                   => (float) $bill->total,
                'items'                   => $billItems,
                'returnable_items_count'  => collect($billItems)->filter(fn($i) => $i['remaining_qty'] > 0)->count(),
            ];
        }

        return response()->json([
            'customer' => [
                'id' => $customer->id,
                'name' => $customer->name,
                'phone' => $customer->phone ?: $customer->mobile,
            ],
            'days' => $days,
            'bills' => $resultBills,
            'summary' => [
                'total_bills' => count($resultBills),
                'total_items' => $totalItemsCount,
                'total_returnable_items' => $totalReturnableItemsCount,
            ]
        ]);
    }

    /**
     * AJAX endpoint: return total qty sold for an item (optionally per customer).
     * Used by SR form when no specific sales bill is selected — prevents return qty > total sold qty.
     */
    public function itemSoldQty(Request $request)
    {
        $itemId    = $request->integer('item_id');
        $customerId = $request->integer('customer_id');
        $ignoreReturnId = $request->integer('ignore_return_id'); // for edit mode
        $branchId = $this->resolveActiveBranchId($request);

        if (!$itemId) {
            return response()->json(['total_sold' => null, 'already_returned' => 0, 'available' => null]);
        }

        $soldQuery = SalesBillItem::where('item_id', $itemId)
            ->whereHas('salesBill', function ($q) use ($branchId) {
                $q->where(function ($q2) {
                    $q2->whereNull('status')->orWhere('status', '!=', 'Cancelled');
                });
                if ($branchId && $branchId !== 'all') {
                    $q->where('branch_id', $branchId);
                }
            });

        if ($customerId) {
            $soldQuery->whereHas('salesBill', function ($q) use ($customerId) {
                $q->where('customer_id', $customerId);
            });
        }

        $totalSold = (float) $soldQuery->sum('qty');

        // Calculate already returned qty (from other returns)
        $returnedQuery = \App\Models\SalesReturnItem::where('item_id', $itemId);
        if ($ignoreReturnId) {
            $returnedQuery->where('sales_return_id', '!=', $ignoreReturnId);
        }
        if ($branchId && $branchId !== 'all') {
            $returnedQuery->whereHas('salesReturn', fn ($q) => $q->where('branch_id', $branchId));
        }
        if ($customerId) {
            $returnedQuery->whereHas('salesReturn', function ($q) use ($customerId) {
                $q->where('customer_id', $customerId);
            });
        }
        $alreadyReturned = (float) $returnedQuery->sum('qty');

        $available = max(0, $totalSold - $alreadyReturned);

        return response()->json([
            'total_sold'       => $totalSold,
            'already_returned' => $alreadyReturned,
            'available'        => $available,
        ]);
    }


    /**
     * Restores stock at the ORIGINAL sale's cost_at_sale when the return is linked to a
     * sales bill (per foundation spec: a return restores the original cost basis, not
     * today's average) — falls back to cost-neutral (current average) when unlinked.
     */
    private function postStock($createdItems, SalesReturn $salesReturn): void
    {
        foreach ($createdItems as $itemLine) {
            $originalCost = null;
            $origBillLine = null;
            $lineBillId = $itemLine->sales_bill_id ?: $salesReturn->sales_bill_id;
            if ($lineBillId) {
                $q = SalesBillItem::where('sales_bill_id', $lineBillId)
                    ->where('item_id', $itemLine->item_id);
                if (!empty($itemLine->sales_bill_item_id)) {
                    $origBillLine = SalesBillItem::find($itemLine->sales_bill_item_id);
                }
                if (!$origBillLine && !empty($itemLine->batch_no)) {
                    $origBillLine = (clone $q)->where('batch_no', $itemLine->batch_no)->first();
                }
                if (!$origBillLine) {
                    $origBillLine = $q->first();
                }
                $originalCost = $origBillLine?->cost_at_sale;
            }

            $stockBeforeReturn = ItemStock::where('item_id', $itemLine->item_id)
                ->where('branch_id', $salesReturn->branch_id)
                ->first(['quantity', 'sell_price', 'mrp']);
            $hadPositiveStockBefore = ((float) ($stockBeforeReturn?->quantity ?? 0)) > 0.0001;

            $resolvedMrp = (float) ($itemLine->mrp > 0 ? $itemLine->mrp : ($origBillLine?->mrp ?? 0));

            $ledgerRow = $this->stockLedger->post(
                itemId: $itemLine->item_id,
                branchId: $salesReturn->branch_id,
                movementType: 'SALE_RETURN',
                qtyDelta: (float) $itemLine->qty,
                unitCost: $originalCost !== null ? (float) $originalCost : null,
                referenceType: SalesReturn::class,
                referenceId: $salesReturn->id,
                documentDate: $salesReturn->return_date->toDateString(),
                expDate: $itemLine->exp_date?->toDateString(),
                batchNo: $itemLine->batch_no ?? null,
                mrp: $resolvedMrp,
            );

            if (! $hadPositiveStockBefore && ($resolvedMrp > 0 || (float) $itemLine->sell_price > 0)) {
                $branchStock = ItemStock::where('item_id', $itemLine->item_id)
                    ->where('branch_id', $salesReturn->branch_id)
                    ->first();
                if ($branchStock) {
                    $updates = [];
                    if ($resolvedMrp > 0) {
                        $updates['mrp'] = $resolvedMrp;
                    }
                    $retSell = (float) ($itemLine->sell_price > 0 ? $itemLine->sell_price : $resolvedMrp);
                    if ($retSell > 0) {
                        $updates['sell_price'] = $resolvedMrp > 0 ? min($retSell, $resolvedMrp) : $retSell;
                    }
                    if (! empty($updates)) {
                        $branchStock->update($updates);
                    }
                }
            }

            $itemLine->update(['cost_at_sale' => $ledgerRow->unit_cost]);
        }
    }

    private function nextNumber(?int $branchId = null, ?string $date = null): string
    {
        $branchId = $branchId ?: session('active_branch_id', auth()->user()?->branch_id);

        return app(\App\Services\Accounting\DocumentNumberingService::class)->generate(
            'sales_return',
            $branchId ? (int) $branchId : null,
            $date
        );
    }

    private function formOptions(?SalesReturn $salesReturn = null, ?int $presetCustomerId = null, ?int $presetBillId = null): array
    {
        $custId = old('customer_id', $salesReturn?->customer_id ?? $presetCustomerId);
        $branchId = old('branch_id', $salesReturn?->branch_id ?? $this->resolveActiveBranchId());

        $customers = Customer::where('status', true)
            ->orderBy('name')
            ->limit(50)
            ->get(['id', 'name', 'mobile'])
            ->mapWithKeys(fn ($c) => [$c->id => $c->mobile ? "{$c->name} ({$c->mobile})" : $c->name]);

        if ($custId && ! isset($customers[$custId])) {
            $selCust = Customer::find($custId);
            if ($selCust) {
                $customers->put($selCust->id, $selCust->mobile ? "{$selCust->name} ({$selCust->mobile})" : $selCust->name);
            }
        }

        $salesBills = $custId
            ? SalesBill::where('customer_id', $custId)
                ->when($branchId && $branchId !== 'all', fn ($q) => $q->where('branch_id', $branchId))
                ->where(fn($q) => $q->whereNull('status')->orWhere('status', '!=', 'Cancelled'))
                ->latest('bill_date')
                ->pluck('bill_number', 'id')
                ->all()
            : [];

        if ($presetBillId && !isset($salesBills[$presetBillId])) {
            $pb = SalesBill::find($presetBillId);
            if ($pb) {
                $salesBills[$pb->id] = $pb->bill_number;
            }
        }

        return [
            'customers' => $customers,
            'branches'  => Branch::orderBy('name')->pluck('name', 'id'),
            'items'     => collect(), // Items resolved per-bill via AJAX — never load full catalogue
            'salesBills' => $salesBills,
        ];
    }

    private function computeLines(array $items, array $header): array
    {
        $itemsById = Item::with('gstTax')->whereIn('id', collect($items)->pluck('item_id')->unique())->get()->keyBy('id');
        $isInterstate = ($header['sales_type'] ?? null) === 'Interstate';

        return collect($items)->map(function ($line) use ($itemsById, $isInterstate) {
            $qty = (float) $line['qty'];
            $sellPrice = (float) $line['sell_price'];
            $item = $itemsById[$line['item_id']];

            $discPercent = (float) ($line['disc_percent'] ?? 0);
            $discAmount = (float) ($line['disc_amount'] ?? 0);

            // GST included in price (Tax Inclusive) matching Sales Bill (Task 7)
            $tax = $this->taxEngine->calculate(
                $qty,
                $sellPrice,
                $item,
                $discPercent,
                $discAmount,
                0.0,
                $isInterstate,
                isTaxInclusive: true
            );

            $batchNo = !empty($line['batch_no']) ? trim($line['batch_no']) : null;
            $lineBillId = !empty($line['sales_bill_id']) ? (int) $line['sales_bill_id'] : (!empty($header['sales_bill_id']) ? (int) $header['sales_bill_id'] : null);
            $lineBillItemId = !empty($line['sales_bill_item_id']) ? (int) $line['sales_bill_item_id'] : null;

            $origBillLine = null;
            if ($lineBillItemId) {
                $origBillLine = SalesBillItem::find($lineBillItemId);
            } elseif ($lineBillId) {
                $origBillLine = SalesBillItem::where('sales_bill_id', $lineBillId)
                    ->where('item_id', $line['item_id'])
                    ->when($batchNo, fn ($q) => $q->where('batch_no', $batchNo))
                    ->first();
            }

            if (!$batchNo && $origBillLine?->batch_no) {
                $batchNo = trim((string) $origBillLine->batch_no);
            }
            if (!$lineBillItemId && $origBillLine) {
                $lineBillItemId = $origBillLine->id;
            }

            $resolvedLineMrp = (float) ($line['mrp'] ?? 0);
            if ($resolvedLineMrp <= 0 && $origBillLine && (float) ($origBillLine->mrp ?? 0) > 0) {
                $resolvedLineMrp = (float) $origBillLine->mrp;
            }

            return [
                'item_id' => $line['item_id'],
                'sales_bill_id' => $lineBillId,
                'sales_bill_item_id' => $lineBillItemId,
                'batch_no' => $batchNo,
                'exp_date' => $this->normalizeDate($line['exp_date'] ?? null),
                'qty' => $qty,
                'sell_price' => $sellPrice,
                'mrp' => $resolvedLineMrp,
                'disc_percent' => $discPercent,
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

    private function computeTotals(array $lines, array $data): array
    {
        $collection = collect($lines);
        $roundOff = (float) ($data['header']['round_off'] ?? 0);
        $totalExtraCess = (float) ($data['header']['total_extra_cess'] ?? 0);
        $gstCalamityCess = (float) ($data['header']['gst_calamity_cess'] ?? 0);

        return [
            'item_disc_amount' => $collection->sum('disc_amount'),
            'disc_amount' => $collection->sum('disc_amount'),
            'total_gst' => $collection->sum('gst_tax_amount'),
            'total_cgst' => $collection->sum('cgst_amount'),
            'total_sgst' => $collection->sum('sgst_amount'),
            'total_igst' => $collection->sum('igst_amount'),
            'total' => round($collection->sum('net_amount') + $roundOff + $totalExtraCess + $gstCalamityCess, 2),
        ];
    }

    /**
     * Server-side returnable-quantity rules against the ORIGINAL sales bill:
     *   - the bill must belong to the selected customer and must not be cancelled
     *   - only items that are on that bill can be returned
     *   - requested qty (summed per item) <= sold qty - qty already returned on other returns
     *
     * Called twice on purpose: once before the transaction (fast form feedback) and once inside
     * it after SalesBill is row-locked, which is what makes two terminals returning the same bill
     * at the same instant unable to both pass.
     */
    private function assertReturnableAgainstBill(array $header, array $items, ?int $currentReturnId): void
    {
        $headerBillId = !empty($header['sales_bill_id']) ? (int) $header['sales_bill_id'] : null;

        // Group items by sales_bill_id (from line item or header)
        $itemsWithBill = [];
        foreach ($items as $itemLine) {
            $billId = !empty($itemLine['sales_bill_id']) ? (int) $itemLine['sales_bill_id'] : $headerBillId;
            if ($billId) {
                $itemsWithBill[$billId][] = $itemLine;
            }
        }

        if (empty($itemsWithBill)) {
            // NO ORIGINAL BILL selected. Business rule: the return is allowed only against what THIS customer
            // actually bought (non-cancelled bills, all branches) minus what they have already returned
            // (billed or not). Never unlimited.
            $this->assertWithinCustomerPool($header, $items, $currentReturnId, false);

            return;
        }

        // Validate each bill's items
        foreach ($itemsWithBill as $billId => $billLines) {
            $bill = SalesBill::with('items.item')->find($billId);
            if (! $bill) {
                continue;
            }

            if ((int) $bill->customer_id !== (int) ($header['customer_id'] ?? 0)) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'sales_bill_id' => ["Sales Bill #{$bill->bill_number} does not belong to the selected customer."],
                ]);
            }

            if ($bill->status === 'Cancelled') {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'sales_bill_id' => ["Sales Bill #{$bill->bill_number} is cancelled and cannot be returned against."],
                ]);
            }

            $billItemQtys = $bill->items->groupBy('item_id')->map->sum('qty');

            // Group requested quantities across submitted rows for this bill by item_id
            $totalQtyByItem = [];
            foreach ($billLines as $itemLine) {
                $itemId = (int) $itemLine['item_id'];
                $totalQtyByItem[$itemId] = ($totalQtyByItem[$itemId] ?? 0.0) + (float) $itemLine['qty'];
            }

            $alreadyReturnedQtys = DB::table('sales_return_items as sri')
                ->join('sales_returns as sr', 'sr.id', '=', 'sri.sales_return_id')
                ->where(function ($q) use ($billId) {
                    $q->where('sri.sales_bill_id', $billId)
                      ->orWhere(function ($q2) use ($billId) {
                          $q2->whereNull('sri.sales_bill_id')->where('sr.sales_bill_id', $billId);
                      });
                })
                ->when($currentReturnId, fn ($q) => $q->where('sr.id', '!=', $currentReturnId))
                ->whereIn('sri.item_id', array_keys($totalQtyByItem))
                ->groupBy('sri.item_id')
                ->select('sri.item_id', DB::raw('SUM(sri.qty) as returned_qty'))
                ->pluck('returned_qty', 'item_id')
                ->all();

            foreach ($totalQtyByItem as $itemId => $requestedQty) {
                if (! isset($billItemQtys[$itemId])) {
                    $itemModel = Item::find($itemId);
                    $name = $itemModel?->name ?? "Item #{$itemId}";
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'items' => ["The item '{$name}' does not belong to Sales Bill #{$bill->bill_number}."],
                    ]);
                }

                $origQty = (float) $billItemQtys[$itemId];
                $alreadyReturned = (float) ($alreadyReturnedQtys[$itemId] ?? 0);
                $remaining = max(0, round($origQty - $alreadyReturned, 4));

                if ($remaining <= 0) {
                    $itemModel = Item::find($itemId);
                    $name = $itemModel?->name ?? "Item #{$itemId}";
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'items' => ["No returnable quantity available for item '{$name}' on Bill #{$bill->bill_number}."],
                    ]);
                }

                if (round($requestedQty, 4) > round($remaining, 4)) {
                    $itemModel = Item::find($itemId);
                    $name = $itemModel?->name ?? "Item #{$itemId}";
                    $remDisplay = ($remaining == (int) $remaining) ? (int) $remaining : $remaining;
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'items' => ["Return quantity for '{$name}' cannot exceed the remaining returnable quantity of {$remDisplay} on Bill #{$bill->bill_number}."],
                    ]);
                }
            }
        }

        // Billed returns also draw on the customer-wide pool, so it cannot be combined with
        // no-bill returns to get back more than the customer ever bought.
        $this->assertWithinCustomerPool($header, $items, $currentReturnId, true);
    }

    /**
     * Customer-wide returnable pool per item:
     *   remaining = SUM(qty sold to this customer on non-cancelled bills)
     *             - SUM(qty already returned by this customer on any return, excluding the return being edited)
     * A request is rejected when its qty (summed per item) exceeds that remainder.
     */
    private function assertWithinCustomerPool(array $header, array $items, ?int $currentReturnId, bool $hasBill): void
    {
        $customerId = (int) ($header['customer_id'] ?? 0);
        if ($customerId <= 0) {
            return;
        }

        $requested = [];
        foreach ($items as $line) {
            $itemId = (int) $line['item_id'];
            $requested[$itemId] = ($requested[$itemId] ?? 0.0) + (float) $line['qty'];
        }
        if (! $requested) {
            return;
        }
        $ids = array_keys($requested);

        $sold = DB::table('sales_bill_items as sbi')
            ->join('sales_bills as sb', 'sb.id', '=', 'sbi.sales_bill_id')
            ->where('sb.customer_id', $customerId)
            ->where(fn ($q) => $q->whereNull('sb.status')->orWhere('sb.status', '!=', 'Cancelled'))
            ->whereIn('sbi.item_id', $ids)
            ->groupBy('sbi.item_id')
            ->selectRaw('sbi.item_id, SUM(sbi.qty) as q')
            ->pluck('q', 'item_id')->all();

        $returned = DB::table('sales_return_items as sri')
            ->join('sales_returns as sr', 'sr.id', '=', 'sri.sales_return_id')
            ->where('sr.customer_id', $customerId)
            ->when($currentReturnId, fn ($q) => $q->where('sr.id', '!=', $currentReturnId))
            ->whereIn('sri.item_id', $ids)
            ->groupBy('sri.item_id')
            ->selectRaw('sri.item_id, SUM(sri.qty) as q')
            ->pluck('q', 'item_id')->all();

        foreach ($requested as $itemId => $qty) {
            $remaining = max(0, round((float) ($sold[$itemId] ?? 0) - (float) ($returned[$itemId] ?? 0), 4));
            if (round($qty, 4) > $remaining) {
                $name = Item::find($itemId)?->name ?? "Item #{$itemId}";
                $remDisplay = ($remaining == (int) $remaining) ? (int) $remaining : $remaining;
                $why = $hasBill
                    ? 'across all of this customer\'s bills and earlier returns'
                    : 'No original bill selected: limited to what this customer bought minus what was already returned';
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'items' => ["Return quantity for '{$name}' cannot exceed the remaining returnable quantity of {$remDisplay} ({$why})."],
                ]);
            }
        }
    }

    private function validateData(Request $request): array
    {
        $rawItems = $request->input('items', []);
        $filteredItems = collect($rawItems)->filter(function ($item) {
            return !empty($item['item_id']) && (float)($item['qty'] ?? 0) > 0;
        })->values()->all();
        $request->merge(['items' => $filteredItems]);

        $headerRules = [
            'return_date' => ['required', 'date'],
            'customer_id' => ['required', 'exists:customers,id'],
            'branch_id' => ['required', 'exists:branches,id'],
            'sales_bill_id' => ['nullable', 'exists:sales_bills,id'],
            'return_mode' => ['required', 'in:RRN,Credit Note,Cash,Wallet,Card'],
            'sales_type' => ['required', 'in:Local,Interstate'],
            'round_off' => ['nullable', 'numeric'],
            'total_extra_cess' => ['nullable', 'numeric', 'min:0'],
            'gst_calamity_cess' => ['nullable', 'numeric', 'min:0'],
            'remarks' => ['nullable', 'string'],
            'posting_key' => ['nullable', 'string', 'max:100'],
        ];

        $headerMessages = [];
        app(\App\Services\DynamicValidationService::class)->applyTo('sales_returns', $headerRules, $headerMessages);
        $header = $request->validate($headerRules, $headerMessages);

        $header['return_date'] = $this->normalizeDate($header['return_date']);

        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.item_id' => ['required', 'exists:items,id'],
            'items.*.sales_bill_id' => ['nullable', 'exists:sales_bills,id'],
            'items.*.sales_bill_item_id' => ['nullable', 'exists:sales_bill_items,id'],
            'items.*.batch_no' => ['nullable', 'string', 'max:100'],
            'items.*.exp_date' => ['nullable', 'date'],
            'items.*.qty' => ['required', 'numeric', 'min:0.001'],
            'items.*.sell_price' => ['required', 'numeric', 'min:0'],
            'items.*.mrp' => ['nullable', 'numeric', 'min:0'],
            'items.*.disc_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'items.*.disc_amount' => ['nullable', 'numeric', 'min:0'],
            'items.*.gst_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
        ]);

        foreach ($validated['items'] as $idx => $line) {
            $qty = (float) ($line['qty'] ?? 0);
            $sellPrice = (float) ($line['sell_price'] ?? 0);
            $discAmount = (float) ($line['disc_amount'] ?? 0);
            $gross = round($qty * $sellPrice, 2);
            if ($gross > 0 && $discAmount > $gross) {
                throw ValidationException::withMessages([
                    "items.{$idx}.disc_amount" => ["Row #" . ($idx + 1) . ": Discount amount (₹{$discAmount}) cannot exceed item gross total (₹{$gross})."],
                ]);
            }
        }

        $currentReturnId = $request->route('sales_return')
            ? (is_object($request->route('sales_return')) ? $request->route('sales_return')->id : (int) $request->route('sales_return'))
            : null;

        // Fast feedback for the form. The authoritative re-check runs again inside the store/update
        // transaction under a lock on the original bill (see assertReturnableAgainstBill()).
        $this->assertReturnableAgainstBill($header, $validated['items'], $currentReturnId);

        // Enforce Task 6: Only items purchased by this customer can be returned
        $customerId = (int) ($header['customer_id'] ?? 0);
        if ($customerId > 0) {
            $itemIds = collect($validated['items'])->pluck('item_id')->unique()->all();
            $purchasedItemIds = \App\Models\SalesBillItem::whereIn('item_id', $itemIds)
                ->whereHas('salesBill', function ($q) use ($customerId) {
                    $q->where('customer_id', $customerId)
                      ->where(fn($sq) => $sq->whereNull('status')->orWhere('status', '!=', 'Cancelled'));
                })
                ->pluck('item_id')
                ->unique()
                ->all();

            $invalidItems = array_diff($itemIds, $purchasedItemIds);
            if (!empty($invalidItems)) {
                $names = Item::whereIn('id', $invalidItems)->pluck('name')->implode(', ');
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'items' => ["Cannot return item(s) [{$names}]: This customer has not purchased them."]
                ]);
            }
        }

        return ['header' => $header, 'items' => $validated['items']];
    }

    private function assertNoNegativeStockForReturn(SalesReturn $salesReturn, array $extraItemIds = []): void
    {
        $itemIds = collect($extraItemIds)
            ->merge($salesReturn->items->pluck('item_id'))
            ->filter()
            ->unique()
            ->values();

        $stocks = ItemStock::where('branch_id', $salesReturn->branch_id)
            ->whereIn('item_id', $itemIds)
            ->with('item')
            ->get();

        foreach ($stocks as $stock) {
            if ($stock->quantity < 0 && ! ($stock->item?->allow_negative_stock)) {
                $itemName = $stock->item ? $stock->item->name : "Item #{$stock->item_id}";
                $shortage = abs($stock->quantity);
                throw ValidationException::withMessages([
                    'stock' => "Cannot update sales return: Resulting stock for \"{$itemName}\" would become negative ({$stock->quantity}) because {$shortage} unit(s) were already sold.",
                ]);
            }
        }
    }
}
