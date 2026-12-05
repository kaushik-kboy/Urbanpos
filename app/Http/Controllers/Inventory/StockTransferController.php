<?php

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Concerns\HasSorting;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Item;
use App\Models\ItemStock;
use App\Models\StockTransfer;
use App\Services\Accounting\FinancialYearGuard;
use App\Services\Audit\AuditLogger;
use App\Services\Inventory\BatchStockService;
use App\Services\Inventory\StockLedgerService;
use App\Services\Tax\TaxEngine;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StockTransferController extends Controller
{
    use HasSorting;
    public function __construct(
        private StockLedgerService $stockLedger,
        private TaxEngine $taxEngine,
        private AuditLogger $auditLogger,
        private FinancialYearGuard $financialYearGuard,
    ) {
    }

    public function index(Request $request)
    {
        $query = StockTransfer::with(['fromBranch', 'toBranch', 'creator', 'receiver']);

        $user = $request->user();
        $isGlobalAdmin = ! $user || $user->branch_id === null || $user->hasRole(['Owner', 'Admin', 'Super Admin', 'Administrator']) || $user->email === 'admin@urbanpos.com';
        $activeBranchId = (int) (session('active_branch_id') ?: ($user?->branch_id ?: (\App\Models\Branch::value('id') ?? 1)));

        if ($isGlobalAdmin) {
            $fromBranchParam = $request->input('from_branch_id');
            if ($request->has('from_branch_id')) {
                if ($fromBranchParam !== '' && $fromBranchParam !== 'all' && is_numeric($fromBranchParam)) {
                    $selectedFromBranch = (int) $fromBranchParam;
                    $query->where('from_branch_id', $selectedFromBranch);
                } else {
                    $selectedFromBranch = 'all';
                }
            } else {
                // By default, strictly scope to active branch
                $selectedFromBranch = $activeBranchId;
                $query->where('from_branch_id', $selectedFromBranch);
            }
        } else {
            // Branch-restricted user is strictly locked to their branch
            $selectedFromBranch = (int) ($user->branch_id ?: $activeBranchId);
            $query->where('from_branch_id', $selectedFromBranch);
        }

        if ($request->filled('search')) {
            $query->where('transfer_number', 'like', "%{$request->search}%");
        }

        if ($request->filled('date_from')) {
            $query->whereDate('transfer_date', '>=', $request->date_from);
        }

        if ($request->filled('date_to')) {
            $query->whereDate('transfer_date', '<=', $request->date_to);
        }

        if ($request->filled('to_branch_id')) {
            $query->where('to_branch_id', $request->to_branch_id);
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        $allowedSorts = [
            'transfer_number' => 'transfer_number',
            'transfer_date' => 'transfer_date',
            'status' => 'status',
            'id' => 'id',
        ];
        $this->applySorting($query, $allowedSorts, ['transfer_date' => 'desc', 'id' => 'desc']);

        $stockTransfers = $query->paginate(20)->withQueryString();
        $branches = Branch::where('status', true)->orderBy('name')->get();
        $statuses = StockTransfer::select('status')->distinct()->whereNotNull('status')->pluck('status');

        return view('inventory.stock-transfers.index', compact(
            'stockTransfers',
            'branches',
            'statuses',
            'selectedFromBranch',
            'isGlobalAdmin'
        ));
    }

    public function create()
    {
        return view('inventory.stock-transfers.create', $this->formOptions());
    }

    public function store(Request $request)
    {
        $data = $this->validateData($request);
        $this->financialYearGuard->assertOpenForPosting($data['header']['transfer_date']);

        if ($data['header']['posting_key'] ?? null) {
            $existing = StockTransfer::where('posting_key', $data['header']['posting_key'])->first();
            if ($existing) {
                return redirect()->route('inventory.stock-transfers.index')->with('status', "Stock Transfer {$existing->transfer_number} dispatched successfully.");
            }
        }

        $fromBranchId = (int) $data['header']['from_branch_id'];
        $toBranchId = (int) $data['header']['to_branch_id'];

        $fromBranch = Branch::findOrFail($fromBranchId);
        $toBranch = Branch::findOrFail($toBranchId);
        $isInterstate = $fromBranch->state !== $toBranch->state;

        $stockTransfer = DB::transaction(function () use ($data, $fromBranchId, $toBranchId, $isInterstate) {
            // assertStockAvailable is inside the transaction so lockForUpdate() is effective:
            // concurrent transfers for the same items are serialized at the database row level.
            $this->assertStockAvailable($data['items'], $fromBranchId);
            $stockTransfer = StockTransfer::create([
                'transfer_number' => $this->nextNumber($fromBranchId, $data['header']['transfer_date'] ?? null),
                'transfer_date' => $data['header']['transfer_date'],
                'from_branch_id' => $fromBranchId,
                'to_branch_id' => $toBranchId,
                'remarks' => $data['header']['remarks'] ?? null,
                'posting_key' => $data['header']['posting_key'] ?? null,
                'dispatched_at' => now(),
                'total_qty' => collect($data['items'])->sum('qty'),
                'created_by' => auth()->id(),
                'dispatched_by' => auth()->id(),
            ]);

            $totalValue = $this->createTransferItemsAndPostLedger(
                stockTransfer: $stockTransfer,
                itemsData: $data['items'],
                fromBranchId: $fromBranchId,
                isInterstate: $isInterstate,
                postLedger: true,
                documentDate: $data['header']['transfer_date'],
            );

            $stockTransfer->update(['total_value' => round($totalValue, 2)]);

            return $stockTransfer;
        });

        return redirect()->route('inventory.stock-transfers.index')->with('status', "Stock Transfer {$stockTransfer->transfer_number} dispatched successfully.");
    }

    public function edit(StockTransfer $stockTransfer)
    {
        $this->authorizeTransferEdit($stockTransfer);

        if (! in_array($stockTransfer->status, ['Requested', 'Dispatched'], true)) {
            return redirect()
                ->route('inventory.stock-transfers.show', $stockTransfer)
                ->withErrors(['status' => "Stock Transfer #{$stockTransfer->transfer_number} is {$stockTransfer->status} and cannot be edited."]);
        }

        $stockTransfer->load(['items.item', 'fromBranch', 'toBranch']);

        $editReservedByItem = [];
        $editReservedByBatch = [];
        if ($stockTransfer->status === 'Dispatched') {
            [$editReservedByItem, $editReservedByBatch] = $this->buildReservedQtyMaps($stockTransfer);
        }

        return view('inventory.stock-transfers.edit', array_merge($this->formOptions(), [
            'stockTransfer' => $stockTransfer,
            'editReservedByItem' => $editReservedByItem,
            'editReservedByBatch' => $editReservedByBatch,
        ]));
    }

    public function update(Request $request, StockTransfer $stockTransfer)
    {
        $this->authorizeTransferEdit($stockTransfer);

        if (! in_array($stockTransfer->status, ['Requested', 'Dispatched'], true)) {
            throw ValidationException::withMessages([
                'status' => "Stock Transfer #{$stockTransfer->transfer_number} is already {$stockTransfer->status} and cannot be edited.",
            ]);
        }

        $data = $this->validateData($request);
        $this->financialYearGuard->assertOpenForPosting($data['header']['transfer_date']);

        $fromBranchId = $stockTransfer->status === 'Dispatched'
            ? (int) $stockTransfer->from_branch_id
            : (int) $data['header']['from_branch_id'];
        $toBranchId = (int) $data['header']['to_branch_id'];

        if ($fromBranchId === $toBranchId) {
            throw ValidationException::withMessages([
                'to_branch_id' => 'To Branch must be different from Source Branch.',
            ]);
        }

        $fromBranch = Branch::findOrFail($fromBranchId);
        $toBranch = Branch::findOrFail($toBranchId);
        $isInterstate = $fromBranch->state !== $toBranch->state;

        $saveAction = $request->input('save_action', 'save');
        $targetStatus = ($stockTransfer->status === 'Dispatched' || $saveAction === 'dispatch')
            ? 'Dispatched'
            : 'Requested';

        $updated = DB::transaction(function () use ($stockTransfer, $data, $fromBranchId, $toBranchId, $isInterstate, $targetStatus) {
            $locked = StockTransfer::with('items')->whereKey($stockTransfer->id)->lockForUpdate()->firstOrFail();
            if (! in_array($locked->status, ['Requested', 'Dispatched'], true)) {
                throw ValidationException::withMessages([
                    'status' => "Stock Transfer #{$locked->transfer_number} is already {$locked->status} and cannot be edited.",
                ]);
            }

            $oldStatus = $locked->status;
            $oldSnapshot = [
                'status' => $oldStatus,
                'total_qty' => (float) $locked->total_qty,
                'from_branch_id' => (int) $locked->from_branch_id,
                'to_branch_id' => (int) $locked->to_branch_id,
            ];

            $requestedQtyByItem = $locked->items
                ->groupBy('item_id')
                ->map(fn ($grp) => (float) $grp->sum(fn ($r) => (float) ($r->requested_qty ?: $r->qty)))
                ->all();

            // If previously Dispatched, reverse prior TRANSFER_OUT ledger rows inside this
            // transaction so stock checks and FIFO/batch deductions see restored source quantities.
            if ($oldStatus === 'Dispatched') {
                $this->stockLedger->reverseByReference(StockTransfer::class, $locked->id);
            }

            $this->assertStockAvailable($data['items'], $fromBranchId);

            $locked->items()->delete();

            $postLedger = ($targetStatus === 'Dispatched');
            $totalValue = $this->createTransferItemsAndPostLedger(
                stockTransfer: $locked,
                itemsData: $data['items'],
                fromBranchId: $fromBranchId,
                isInterstate: $isInterstate,
                postLedger: $postLedger,
                documentDate: $data['header']['transfer_date'],
                requestedQtyByItem: $requestedQtyByItem,
            );

            $headerUpdates = [
                'transfer_date' => $data['header']['transfer_date'],
                'from_branch_id' => $fromBranchId,
                'to_branch_id' => $toBranchId,
                'remarks' => $data['header']['remarks'] ?? null,
                'total_qty' => collect($data['items'])->sum('qty'),
                'total_value' => round($totalValue, 2),
                'status' => $targetStatus,
            ];

            if ($targetStatus === 'Dispatched') {
                $headerUpdates['dispatched_at'] = $locked->dispatched_at ?? now();
                $headerUpdates['dispatched_by'] = $locked->dispatched_by ?? auth()->id();
            }

            $locked->update($headerUpdates);

            $this->auditLogger->log('update', $locked, $oldSnapshot, [
                'status' => $targetStatus,
                'total_qty' => (float) $headerUpdates['total_qty'],
                'from_branch_id' => $fromBranchId,
                'to_branch_id' => $toBranchId,
            ]);

            return $locked;
        });

        $msg = $targetStatus === 'Dispatched'
            ? "Stock Transfer {$updated->transfer_number} updated & dispatched successfully."
            : "Stock Transfer {$updated->transfer_number} updated successfully.";

        return redirect()->route('inventory.stock-transfers.show', $updated)->with('status', $msg);
    }

    private function authorizeTransferEdit(StockTransfer $stockTransfer): void
    {
        $user = auth()->user();
        $isGlobalAdmin = ! $user
            || $user->branch_id === null
            || $user->hasRole(['Owner', 'Admin', 'Super Admin', 'Administrator'])
            || $user->email === 'admin@urbanpos.com';

        if (! $isGlobalAdmin && (int) $stockTransfer->from_branch_id !== (int) $user->branch_id) {
            abort(403, 'Only the dispatching branch (' . ($stockTransfer->fromBranch?->name ?? 'Source Branch') . ') can edit this stock transfer.');
        }
    }

    private function createTransferItemsAndPostLedger(
        StockTransfer $stockTransfer,
        array $itemsData,
        int $fromBranchId,
        bool $isInterstate,
        bool $postLedger,
        string $documentDate,
        array $requestedQtyByItem = [],
    ): float {
        $itemsById = Item::with('gstTax')->whereIn('id', collect($itemsData)->pluck('item_id')->unique())->get()->keyBy('id');
        $totalValue = 0.0;
        $appliedRequestedForItem = [];

        foreach ($itemsData as $line) {
            $qty = (float) $line['qty'];
            $item = $itemsById[$line['item_id']];
            $batchNo = ! empty($line['batch_no']) ? trim($line['batch_no']) : null;
            $expDate = ! empty($line['exp_date']) ? $line['exp_date'] : null;
            if (empty($expDate) && $batchNo) {
                $expDate = DB::table('stock_ledger')
                    ->where('item_id', $item->id)
                    ->where('batch_no', $batchNo)
                    ->whereNotNull('exp_date')
                    ->whereNotIn('exp_date', ['', '0000-00-00'])
                    ->orderByDesc('id')
                    ->value('exp_date');
                if (empty($expDate)) {
                    $expDate = DB::table('purchase_invoice_items')
                        ->where('item_id', $item->id)
                        ->where('batch_no', $batchNo)
                        ->whereNotNull('exp_date')
                        ->whereNotIn('exp_date', ['', '0000-00-00'])
                        ->orderByDesc('id')
                        ->value('exp_date');
                }
                if (empty($expDate)) {
                    $expDate = DB::table('opening_stock_items')
                        ->where('item_id', $item->id)
                        ->where('batch_no', $batchNo)
                        ->whereNotNull('exp_date')
                        ->whereNotIn('exp_date', ['', '0000-00-00'])
                        ->orderByDesc('id')
                        ->value('exp_date');
                }
            }
            if (empty($expDate)) {
                $expDate = $this->resolveItemExpiry($item, null);
            }

            $fromStock = ItemStock::where('item_id', $item->id)
                ->where('branch_id', $fromBranchId)
                ->first(['mrp', 'sell_price', 'cost_price']);

            $matchedBatch = null;
            if (! isset($line['mrp']) || ! is_numeric($line['mrp']) || (float) $line['mrp'] <= 0 || ! isset($line['sell_price']) || (float) ($line['sell_price'] ?? 0) <= 0) {
                $batches = app(BatchStockService::class)->getItemBatches($item->id, $fromBranchId);
                $matchedBatch = $batches->first(function ($b) use ($batchNo, $expDate) {
                    $bRaw = trim((string) ($b['raw_batch_no'] ?? $b['batch_no'] ?? ''));
                    $bExp = ! empty($b['exp_date']) ? substr((string) $b['exp_date'], 0, 10) : '';
                    $batchMatches = ($batchNo !== null && $batchNo !== '') ? ($bRaw === $batchNo) : true;
                    $expMatches = ! empty($expDate) ? ($bExp === $expDate) : true;

                    return $batchMatches && $expMatches && (float) ($b['remaining_qty'] ?? 0) > 0;
                }) ?: $batches->first(fn ($b) => (float) ($b['remaining_qty'] ?? 0) > 0);
            }

            $mrp = isset($line['mrp']) && is_numeric($line['mrp']) && (float) $line['mrp'] > 0
                ? (float) $line['mrp']
                : (float) (($matchedBatch['mrp'] ?? 0) > 0
                    ? $matchedBatch['mrp']
                    : (($fromStock && (float) $fromStock->mrp > 0) ? $fromStock->mrp : ($item->mrp ?: 0)));

            $sellPrice = isset($line['sell_price']) && is_numeric($line['sell_price']) && (float) $line['sell_price'] > 0
                ? (float) $line['sell_price']
                : (float) (($matchedBatch['sell_price'] ?? 0) > 0
                    ? $matchedBatch['sell_price']
                    : (($fromStock && (float) $fromStock->sell_price > 0)
                        ? $fromStock->sell_price
                        : ($mrp > 0 ? $mrp : ($item->sell_price ?: 0))));
            if ($mrp > 0 && $sellPrice > $mrp) {
                $sellPrice = $mrp;
            }

            $unitCost = (float) ($line['unit_cost'] ?? 0);
            if ($postLedger) {
                $ledgerRow = $this->stockLedger->post(
                    itemId: $item->id,
                    branchId: $fromBranchId,
                    movementType: 'TRANSFER_OUT',
                    qtyDelta: -$qty,
                    unitCost: null,
                    referenceType: StockTransfer::class,
                    referenceId: $stockTransfer->id,
                    documentDate: $documentDate,
                    expDate: $expDate,
                    batchNo: $batchNo,
                    mrp: $mrp,
                );
                if ($unitCost <= 0) {
                    $unitCost = (float) $ledgerRow->unit_cost;
                }
            } elseif ($unitCost <= 0 && $fromStock && (float) $fromStock->cost_price > 0) {
                $unitCost = (float) $fromStock->cost_price;
            }

            if ($unitCost <= 0) {
                $unitCost = (float) ($item->cost_price ?: ($item->landing_cost ?: ($item->sell_price ?: 0)));
            }
            $totalValue += $qty * $unitCost;

            $tax = $isInterstate
                ? $this->taxEngine->calculate($qty, $unitCost, $item, isInterstate: true)
                : null;

            $requestedQty = null;
            if (! isset($appliedRequestedForItem[$item->id]) && isset($requestedQtyByItem[$item->id])) {
                $requestedQty = $requestedQtyByItem[$item->id];
                $appliedRequestedForItem[$item->id] = true;
            }

            $stockTransfer->items()->create([
                'item_id' => $item->id,
                'batch_no' => $batchNo,
                'exp_date' => $expDate,
                'qty' => $qty,
                'requested_qty' => $requestedQty,
                'unit_cost' => $unitCost,
                'sell_price' => $sellPrice,
                'mrp' => $mrp,
                'gst_percent' => $tax['gst_percent'] ?? 0,
                'taxable_value' => $tax['taxable_value'] ?? 0,
                'gst_tax_amount' => $tax['gst_tax_amount'] ?? 0,
                'cgst_amount' => $tax['cgst_amount'] ?? 0,
                'sgst_amount' => $tax['sgst_amount'] ?? 0,
                'igst_amount' => $tax['igst_amount'] ?? 0,
            ]);
        }

        return $totalValue;
    }

    private function buildReservedQtyMaps(StockTransfer $stockTransfer): array
    {
        $byItem = [];
        $byBatch = [];

        foreach ($stockTransfer->items as $line) {
            $itemId = (int) $line->item_id;
            $qty = (float) $line->qty;
            if ($itemId <= 0 || $qty <= 0) {
                continue;
            }

            $byItem[$itemId] = ($byItem[$itemId] ?? 0.0) + $qty;

            $batchNo = trim((string) ($line->batch_no ?? ''));
            $exp = $line->exp_date ? \Carbon\Carbon::parse($line->exp_date)->format('Y-m-d') : '';
            $mrp = number_format((float) ($line->mrp ?? 0), 2, '.', '');
            $bKey = "{$itemId}|{$batchNo}|{$exp}|{$mrp}";
            $byBatch[$bKey] = ($byBatch[$bKey] ?? 0.0) + $qty;
        }

        return [$byItem, $byBatch];
    }

    private function resolveEditTransferReservation(Request $request, int $branchId): array
    {
        $editId = (int) $request->input('edit_transfer_id', 0);
        if ($editId <= 0) {
            return [[], []];
        }

        $transfer = StockTransfer::with('items')->find($editId);
        if (! $transfer || $transfer->status !== 'Dispatched' || (int) $transfer->from_branch_id !== $branchId) {
            return [[], []];
        }

        return $this->buildReservedQtyMaps($transfer);
    }

    public function show(StockTransfer $stockTransfer)
    {
        $user = auth()->user();
        if ($user && $user->branch_id && ! $user->hasRole('Owner') && $user->email !== 'admin@urbanpos.com') {
            $userBranchId = (int) $user->branch_id;
            if ((int)$stockTransfer->from_branch_id !== $userBranchId && (int)$stockTransfer->to_branch_id !== $userBranchId) {
                abort(403, 'You do not have access to this stock transfer.');
            }
        }

        $stockTransfer->load(['items.item', 'fromBranch', 'toBranch', 'creator', 'receiver']);

        $itemIds = $stockTransfer->items->pluck('item_id')->unique()->filter()->values()->all();
        $sourceStockByItem = ! empty($itemIds)
            ? ItemStock::where('branch_id', (int) $stockTransfer->from_branch_id)
                ->whereIn('item_id', $itemIds)
                ->pluck('quantity', 'item_id')
                ->map(fn ($q) => (float) $q)
                ->all()
            : [];

        $myBranchId = (int) ($user?->branch_id ?: session('active_branch_id', $stockTransfer->from_branch_id));
        $myStockByItem = ! empty($itemIds)
            ? ($myBranchId === (int) $stockTransfer->from_branch_id
                ? $sourceStockByItem
                : ItemStock::where('branch_id', $myBranchId)
                    ->whereIn('item_id', $itemIds)
                    ->pluck('quantity', 'item_id')
                    ->map(fn ($q) => (float) $q)
                    ->all())
            : [];

        $batchService = app(BatchStockService::class);
        $sourceBatchAvailByLineId = [];
        foreach ($stockTransfer->items as $line) {
            $rawBatch = trim((string) ($line->batch_no ?? ''));
            if ($rawBatch !== '' && ! BatchStockService::isPlaceholderBatch($rawBatch)) {
                $bExp = $line->exp_date ? \Carbon\Carbon::parse($line->exp_date)->format('Y-m-d') : null;
                $bMrp = isset($line->mrp) && (float) $line->mrp > 0 ? (float) $line->mrp : null;
                $bStock = $batchService->getBatchStock((int) $line->item_id, (int) $stockTransfer->from_branch_id, $rawBatch, $bExp, $bMrp);
                if ($bStock !== null) {
                    $sourceBatchAvailByLineId[$line->id] = (float) ($bStock['remaining_qty'] ?? 0);
                }
            }
        }

        return view('inventory.stock-transfers.show', compact(
            'stockTransfer',
            'sourceStockByItem',
            'myStockByItem',
            'myBranchId',
            'sourceBatchAvailByLineId'
        ));
    }

    public function print(StockTransfer $stockTransfer)
    {
        $user = auth()->user();
        if ($user && $user->branch_id && ! $user->hasRole('Owner') && $user->email !== 'admin@urbanpos.com') {
            $userBranchId = (int) $user->branch_id;
            if ((int)$stockTransfer->from_branch_id !== $userBranchId && (int)$stockTransfer->to_branch_id !== $userBranchId) {
                abort(403, 'You do not have access to this stock transfer.');
            }
        }

        $stockTransfer->load(['items.item', 'fromBranch', 'toBranch', 'creator', 'receiver']);

        return view('inventory.stock-transfers.print', compact('stockTransfer'));
    }

    public function pendingReceipt(Request $request)
    {
        $user = $request->user();
        $isGlobalAdmin = ! $user || $user->branch_id === null || $user->hasRole(['Owner', 'Admin', 'Super Admin', 'Administrator']) || $user->email === 'admin@urbanpos.com';
        $isBranchScoped = ! $isGlobalAdmin && $user && $user->branch_id;
        $activeBranchId = (int) (session('active_branch_id') ?: ($user?->branch_id ?: (\App\Models\Branch::value('id') ?? 1)));

        if ($isBranchScoped) {
            $branchId = (int) $user->branch_id;
        } else {
            if ($request->has('branch_id')) {
                $bParam = $request->input('branch_id');
                $branchId = ($bParam === '' || $bParam === 'all') ? null : (int) $bParam;
            } else {
                $branchId = $activeBranchId;
            }
        }

        $status = $request->input('status', 'Dispatched');

        $query = StockTransfer::with(['fromBranch', 'toBranch', 'creator', 'receiver'])
            ->when($branchId, fn ($q) => $q->where('to_branch_id', $branchId));

        if ($status && $status !== 'All') {
            $query->where('status', $status);
        }

        $stockTransfers = $query->latest('transfer_date')->latest('id')->paginate(20)->withQueryString();
        $branches = $isBranchScoped
            ? Branch::where('id', $user->branch_id)->pluck('name', 'id')
            : Branch::where('status', true)->orderBy('name')->pluck('name', 'id');

        $baseCountQuery = StockTransfer::query()
            ->when($branchId, fn ($q) => $q->where('to_branch_id', $branchId));

        $pendingCount = (clone $baseCountQuery)->where('status', 'Dispatched')->count();
        $receivedCount = (clone $baseCountQuery)->where('status', 'Received')->count();
        $allCount = (clone $baseCountQuery)->count();

        return view('inventory.stock-transfers.pending-receipt', compact(
            'stockTransfers',
            'branches',
            'branchId',
            'status',
            'pendingCount',
            'receivedCount',
            'allCount'
        ));
    }

    public function receiveForm(StockTransfer $stockTransfer)
    {
        $user = auth()->user();
        if ($user && $user->branch_id && ! $user->hasRole('Owner') && $user->email !== 'admin@urbanpos.com') {
            if ((int) $stockTransfer->to_branch_id !== (int) $user->branch_id) {
                abort(403, 'Only the destination branch (' . ($stockTransfer->toBranch?->name ?? 'Receiving Branch') . ') can receive this stock transfer.');
            }
        }

        if ($stockTransfer->status !== 'Dispatched') {
            return redirect()->route('inventory.stock-transfers.pending-receipt')->with('status', 'This transfer is not awaiting receipt.');
        }

        $stockTransfer->load(['items.item', 'fromBranch', 'toBranch']);

        return view('inventory.stock-transfers.receive', compact('stockTransfer'));
    }

    public function receive(Request $request, StockTransfer $stockTransfer)
    {
        $user = auth()->user();
        if ($user && $user->branch_id && ! $user->hasRole('Owner') && $user->email !== 'admin@urbanpos.com') {
            if ((int) $stockTransfer->to_branch_id !== (int) $user->branch_id) {
                abort(403, 'Only the destination branch (' . ($stockTransfer->toBranch?->name ?? 'Receiving Branch') . ') can receive this stock transfer.');
            }
        }

        if ($stockTransfer->status !== 'Dispatched') {
            throw ValidationException::withMessages([
                'status' => "Stock Transfer #{$stockTransfer->transfer_number} is not awaiting receipt.",
            ]);
        }

        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.id' => ['required', 'exists:stock_transfer_items,id'],
            'items.*.received_qty' => ['required', 'numeric', 'min:0'],
            'remarks' => ['nullable', 'string', 'max:1000'],
        ]);

        DB::transaction(function () use ($validated, $stockTransfer) {
            $lines = $stockTransfer->items->keyBy('id');

            foreach ($validated['items'] as $input) {
                $line = $lines[$input['id']];
                $receivedQty = min((float) $input['received_qty'], (float) $line->qty);

                if ($receivedQty > 0) {
                    $unitCost = (float) $line->unit_cost;
                    if ($unitCost <= 0) {
                        $unitCost = (float) ($line->item?->cost_price ?: ($line->item?->landing_cost ?: ($line->item?->sell_price ?: 0)));
                    }
                    $expDate = $line->exp_date?->toDateString();
                    if (empty($expDate) && $line->batch_no) {
                        $expDate = DB::table('stock_ledger')
                            ->where('item_id', $line->item_id)
                            ->where('batch_no', $line->batch_no)
                            ->whereNotNull('exp_date')
                            ->whereNotIn('exp_date', ['', '0000-00-00'])
                            ->orderByDesc('id')
                            ->value('exp_date');
                        if (empty($expDate)) {
                            $expDate = DB::table('purchase_invoice_items')
                                ->where('item_id', $line->item_id)
                                ->where('batch_no', $line->batch_no)
                                ->whereNotNull('exp_date')
                                ->whereNotIn('exp_date', ['', '0000-00-00'])
                                ->orderByDesc('id')
                                ->value('exp_date');
                        }
                    }
                    if (empty($expDate) && $line->item) {
                        $expDate = $this->resolveItemExpiry($line->item, null);
                    }

                    // Snapshot destination stock & pricing BEFORE stockLedger->post() increments quantity,
                    // so receiving a cheaper/different-MRP transfer doesn't blindly clobber existing branch prices.
                    $destStockBefore = ItemStock::where('item_id', $line->item_id)
                        ->where('branch_id', $stockTransfer->to_branch_id)
                        ->first(['quantity', 'sell_price', 'mrp']);
                    $hadPositiveDestStock = ((float) ($destStockBefore?->quantity ?? 0)) > 0.0001;

                    // Received at the DISPATCH-time cost snapshot, never the destination's
                    // own (possibly zero/stale) average — same value-conservation rule as
                    // Phase 2's repack/kit work.
                    $this->stockLedger->post(
                        itemId: $line->item_id,
                        branchId: $stockTransfer->to_branch_id,
                        movementType: 'TRANSFER_IN',
                        qtyDelta: $receivedQty,
                        unitCost: $unitCost,
                        referenceType: StockTransfer::class,
                        referenceId: $stockTransfer->id,
                        documentDate: now()->toDateString(),
                        expDate: $expDate,
                        batchNo: $line->batch_no ?? null,
                        mrp: (float) ($line->mrp > 0 ? $line->mrp : ($line->item?->mrp ?? 0)),
                    );

                    // Maintain branch pricing isolation: update destination branch ItemStock
                    $fromStock = ItemStock::where('item_id', $line->item_id)
                        ->where('branch_id', $stockTransfer->from_branch_id)
                        ->first();
                    $transferMrp = (float) ($line->mrp > 0
                        ? $line->mrp
                        : ($fromStock && (float) $fromStock->mrp > 0 ? $fromStock->mrp : ($line->item?->mrp ?: 0)));
                    $transferSellPrice = (float) ($line->sell_price > 0
                        ? $line->sell_price
                        : ($fromStock && (float) $fromStock->sell_price > 0
                            ? $fromStock->sell_price
                            : ($transferMrp > 0
                                ? $transferMrp
                                : ($line->item?->sell_price ?: 0))));
                    if ($transferMrp > 0 && $transferSellPrice > $transferMrp) {
                        $transferSellPrice = $transferMrp;
                    }

                    $destStock = ItemStock::firstOrCreate(
                        ['item_id' => $line->item_id, 'branch_id' => $stockTransfer->to_branch_id],
                        ['quantity' => 0]
                    );
                    $destStockUpdates = [
                        'cost_price' => $unitCost,
                        'landing_cost' => $unitCost,
                    ];
                    if ($transferSellPrice > 0 && (! $hadPositiveDestStock || (float) ($destStock->sell_price ?? 0) <= 0)) {
                        $destStockUpdates['sell_price'] = $transferSellPrice;
                    }
                    if ($transferMrp > 0 && (! $hadPositiveDestStock || (float) ($destStock->mrp ?? 0) <= 0)) {
                        $destStockUpdates['mrp'] = $transferMrp;
                    }
                    $destStock->update($destStockUpdates);
                }

                $line->update(['received_qty' => $receivedQty]);
            }

            $receiveRemarks = trim($validated['remarks'] ?? '');
            $newRemarks = $stockTransfer->remarks;
            if (!empty($receiveRemarks)) {
                $newRemarks = !empty($newRemarks) ? ($newRemarks . " | Inward: " . $receiveRemarks) : "Inward: " . $receiveRemarks;
            }

            $stockTransfer->update([
                'status' => 'Received',
                'received_at' => now(),
                'received_by' => auth()->id(),
                'remarks' => $newRemarks,
            ]);
        });

        if ($request->wantsJson() || $request->ajax()) {
            return response()->json([
                'success' => true,
                'transfer_number' => $stockTransfer->transfer_number,
                'message' => "Stock Transfer #{$stockTransfer->transfer_number} received successfully by " . (auth()->user()?->name ?? 'Staff') . ".",
            ]);
        }

        return redirect()->route('inventory.stock-transfers.pending-receipt')->with('status', "Stock Transfer #{$stockTransfer->transfer_number} received successfully.");
    }

    public function confirmDispatch(Request $request, StockTransfer $stockTransfer)
    {
        $user = auth()->user();
        $isGlobalAdmin = $user && (
            $user->hasRole(['Owner', 'Admin', 'Super Admin', 'Administrator']) ||
            $user->email === 'admin@urbanpos.com' ||
            ! $user->branch_id
        );

        if (! $isGlobalAdmin && (int) $stockTransfer->from_branch_id !== (int) $user->branch_id) {
            $message = 'Only the dispatching branch (' . ($stockTransfer->fromBranch?->name ?? 'Source Branch') . ') can confirm dispatch for this transfer.';
            if ($request->expectsJson()) {
                return response()->json(['success' => false, 'message' => $message], 403);
            }
            abort(403, $message);
        }

        if ($stockTransfer->status !== 'Requested') {
            throw ValidationException::withMessages([
                'status' => "Stock Transfer #{$stockTransfer->transfer_number} is already {$stockTransfer->status} and cannot be dispatched.",
            ]);
        }

        DB::transaction(function () use ($stockTransfer, $user) {
            $locked = StockTransfer::with('items')->whereKey($stockTransfer->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'Requested') {
                throw ValidationException::withMessages([
                    'status' => "Stock Transfer #{$locked->transfer_number} is already {$locked->status}.",
                ]);
            }

            $this->resolvePlaceholderBatchesForDispatch($locked, (int) $locked->from_branch_id);
            $locked->load('items');

            $lines = $locked->items->map(fn ($item) => [
                'item_id' => $item->item_id,
                'qty' => (float) $item->qty,
                'batch_no' => $item->batch_no,
                'exp_date' => $item->exp_date ? \Carbon\Carbon::parse($item->exp_date)->toDateString() : null,
                'mrp' => (float) ($item->mrp ?? 0),
            ])->all();

            $this->assertStockAvailable($lines, (int) $locked->from_branch_id);

            $today = now()->toDateString();
            foreach ($locked->items as $tLine) {
                $this->stockLedger->post(
                    itemId: (int) $tLine->item_id,
                    branchId: (int) $locked->from_branch_id,
                    movementType: 'TRANSFER_OUT',
                    qtyDelta: -((float) $tLine->qty),
                    unitCost: (float) ($tLine->unit_cost ?? 0),
                    referenceType: StockTransfer::class,
                    referenceId: $locked->id,
                    documentDate: $today,
                    batchNo: $tLine->batch_no ?: null,
                    mrp: (float) ($tLine->mrp ?? 0),
                    expDate: $tLine->exp_date ? \Carbon\Carbon::parse($tLine->exp_date)->toDateString() : null,
                );
            }

            $locked->update([
                'status' => 'Dispatched',
                'total_value' => round((float) $locked->items->sum('taxable_value'), 2),
                'dispatched_at' => now(),
                'dispatched_by' => $user?->id,
            ]);

            $this->auditLogger->log('confirm_dispatch', $locked, ['status' => 'Requested'], [
                'status' => 'Dispatched',
                'dispatched_by' => $user?->id,
            ]);
        });

        $dispatcherName = $user?->name ?? 'Staff';
        $message = "Stock Transfer #{$stockTransfer->transfer_number} dispatch confirmed by {$dispatcherName}. Stock deducted from " . ($stockTransfer->fromBranch?->name ?? 'source branch') . '.';

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'transfer_id' => $stockTransfer->id,
                'status' => 'Dispatched',
                'message' => $message,
            ]);
        }

        return back()->with('status', $message);
    }

    /**
     * Resolve legacy placeholder batch labels (such as 'NA' or 'Default') on Requested
     * transfers into real FIFO source batches before validating and posting dispatch.
     */
    private function resolvePlaceholderBatchesForDispatch(StockTransfer $locked, int $fromBranchId): void
    {
        $batchService = app(BatchStockService::class);
        $consumedByKey = [];

        foreach ($locked->items as $tLine) {
            $rawBatch = trim((string) ($tLine->batch_no ?? ''));
            $hasExplicitExpiry = ! empty($tLine->exp_date) && ! in_array($rawBatch, ['NA', 'N/A', 'DEFAULT', 'Default', 'Store Stock'], true);

            if (! BatchStockService::isPlaceholderBatch($rawBatch) || ($rawBatch === '' && $hasExplicitExpiry)) {
                continue;
            }

            $qty = (float) $tLine->qty;
            $slots = $batchService->allocateFifoBatches((int) $tLine->item_id, $fromBranchId, $qty, $consumedByKey);

            if (empty($slots)) {
                if ($rawBatch !== '') {
                    $tLine->update(['batch_no' => null]);
                }
                continue;
            }

            $gstPercent = (float) ($tLine->gst_percent ?? 0);
            $origRequestedQty = (float) ($tLine->requested_qty ?? $qty);

            foreach ($slots as $idx => $slot) {
                $slotQty = (float) $slot['qty'];
                $unitCost = (float) ($slot['cost_price'] > 0 ? $slot['cost_price'] : ($tLine->unit_cost ?? 0));
                $sellPrice = (float) ($slot['sell_price'] > 0 ? $slot['sell_price'] : ($tLine->sell_price ?? 0));
                $mrp = (float) ($slot['mrp'] > 0 ? $slot['mrp'] : ($tLine->mrp ?? 0));
                $taxableValue = round($slotQty * $unitCost, 2);
                $gstAmount = round($taxableValue * ($gstPercent / 100), 2);
                $cgstAmount = round($gstAmount / 2, 2);
                $sgstAmount = $gstAmount - $cgstAmount;

                $attrs = [
                    'batch_no' => $slot['batch_no'],
                    'exp_date' => $slot['exp_date'],
                    'qty' => $slotQty,
                    'requested_qty' => $idx === 0 ? $origRequestedQty : 0,
                    'unit_cost' => $unitCost,
                    'sell_price' => $sellPrice,
                    'mrp' => $mrp,
                    'gst_percent' => $gstPercent,
                    'taxable_value' => $taxableValue,
                    'gst_tax_amount' => $gstAmount,
                    'cgst_amount' => $cgstAmount,
                    'sgst_amount' => $sgstAmount,
                    'igst_amount' => 0,
                ];

                if ($idx === 0) {
                    $tLine->update($attrs);
                } else {
                    $locked->items()->create(array_merge($attrs, [
                        'item_id' => $tLine->item_id,
                        'received_qty' => 0,
                    ]));
                }
            }
        }
    }

    public function cancel(StockTransfer $stockTransfer)
    {
        $user = auth()->user();
        if ($user && $user->branch_id && ! $user->hasRole('Owner') && $user->email !== 'admin@urbanpos.com') {
            $isSource = (int) $stockTransfer->from_branch_id === (int) $user->branch_id;
            $isDest = (int) $stockTransfer->to_branch_id === (int) $user->branch_id;
            $allowed = $stockTransfer->status === 'Requested' ? ($isSource || $isDest) : $isSource;
            if (! $allowed) {
                abort(403, 'Only the dispatching branch (' . ($stockTransfer->fromBranch?->name ?? 'Source Branch') . ') can cancel this stock transfer.');
            }
        }

        if (! in_array($stockTransfer->status, ['Requested', 'Dispatched'], true)) {
            throw ValidationException::withMessages([
                'status' => "Stock Transfer #{$stockTransfer->transfer_number} can only be cancelled while requested or awaiting receipt.",
            ]);
        }

        $previousStatus = $stockTransfer->status;
        DB::transaction(function () use ($stockTransfer, $previousStatus) {
            if ($previousStatus === 'Dispatched') {
                $this->stockLedger->reverseByReference(StockTransfer::class, $stockTransfer->id);
            }
            $this->auditLogger->log('cancel', $stockTransfer, ['status' => $previousStatus], ['status' => 'Cancelled']);
            $stockTransfer->update(['status' => 'Cancelled']);
        });

        $msg = $previousStatus === 'Dispatched'
            ? "Stock Transfer #{$stockTransfer->transfer_number} cancelled and source stock restored."
            : "Stock Transfer request #{$stockTransfer->transfer_number} cancelled.";

        if (request()->expectsJson()) {
            return response()->json(['success' => true, 'message' => $msg]);
        }

        return redirect()->route('inventory.stock-transfers.index')->with('status', $msg);
    }

    private function assertStockAvailable(array $items, int $fromBranchId): void
    {
        $totalQtyByItem = [];
        $totalQtyByBatch = [];
        $batchService = app(\App\Services\Inventory\BatchStockService::class);

        foreach ($items as $line) {
            $itemId = (int) $line['item_id'];
            $totalQtyByItem[$itemId] = ($totalQtyByItem[$itemId] ?? 0.0) + (float) $line['qty'];

            $batchNo = !empty($line['batch_no']) ? trim($line['batch_no']) : '';
            $expDate = !empty($line['exp_date']) ? trim($line['exp_date']) : null;
            $mrp = isset($line['mrp']) && (float) $line['mrp'] > 0 ? (float) $line['mrp'] : null;

            if ($batchNo !== '' || $expDate !== null || $mrp !== null) {
                $bKey = "{$itemId}_{$batchNo}_{$expDate}_{$mrp}";
                $totalQtyByBatch[$bKey] = [
                    'item_id' => $itemId,
                    'batch_no' => $batchNo,
                    'exp_date' => $expDate,
                    'mrp' => $mrp,
                    'qty' => ($totalQtyByBatch[$bKey]['qty'] ?? 0.0) + (float) $line['qty'],
                ];
            }
        }

        foreach ($totalQtyByItem as $itemId => $totalRequested) {
            $item = Item::find($itemId);
            if (! $item) {
                continue;
            }

            $available = (float) (ItemStock::where('item_id', $itemId)
                ->where('branch_id', $fromBranchId)
                ->lockForUpdate()
                ->value('quantity') ?? 0);
            if (round($totalRequested, 4) > round($available, 4)) {
                throw ValidationException::withMessages([
                    'items' => "Insufficient stock for \"{$item->name}\" at source branch: available {$available}, requested {$totalRequested}.",
                ]);
            }
        }

        foreach ($totalQtyByBatch as $bReq) {
            $itemBatches = $batchService->getItemBatches($bReq['item_id'], $fromBranchId);
            // If item has no batch ledger entries at all, overall stock check above already covers it
            if ($itemBatches->isEmpty()) {
                continue;
            }

            $bStock = $batchService->getBatchStock($bReq['item_id'], $fromBranchId, $bReq['batch_no'], $bReq['exp_date'], $bReq['mrp']);
            $bAvail = (float) ($bStock['remaining_qty'] ?? 0);
            if (round($bReq['qty'], 4) > round($bAvail, 4)) {
                $item = Item::find($bReq['item_id']);
                $itemName = $item ? $item->name : "Item #{$bReq['item_id']}";
                $batchDisplay = $bReq['batch_no'] ?: ($bReq['exp_date'] ? "Exp: {$bReq['exp_date']}" : "Default");
                if (!empty($bReq['mrp'])) {
                    $batchDisplay .= " (MRP: ₹{$bReq['mrp']})";
                }
                throw ValidationException::withMessages([
                    'items' => "Insufficient batch stock for \"{$itemName}\" (Batch: {$batchDisplay}). Available: {$bAvail}, requested: {$bReq['qty']}.",
                ]);
            }
        }
    }

    public function itemList(Request $request)
    {
        $branchId = (int) ($request->input('from_branch_id') ?: $request->input('branch_id') ?: $this->resolveActiveBranchId($request));
        $search   = trim((string) $request->input('search', ''));
        $expiry   = trim((string) $request->input('expiry', ''));
        $code     = trim((string) $request->input('code', ''));
        [$reservedByItem] = $this->resolveEditTransferReservation($request, $branchId);

        // Require at least 1 character to avoid loading huge dataset
        $hasFilter = $search !== '' || $code !== '' || $expiry !== '';
        if (! $hasFilter) {
            return response()->json(['items' => [], 'hint' => 'Type to search items…']);
        }

        $limit  = 100;
        $reservedIds = array_keys(array_filter($reservedByItem, fn ($q) => $q > 0));
        $reservedInClause = ! empty($reservedIds) ? (' OR i.id IN (' . implode(',', array_map('intval', $reservedIds)) . ')') : '';
        $where  = [
            'i.status = 1',
            "(COALESCE(st.quantity, 0) > 0{$reservedInClause})",
        ];
        $params = [$branchId, $branchId];

        $orderSql    = 'i.name ASC';
        $orderParams = [];

        if ($search !== '') {
            $sWild   = "%{$search}%";
            $sExact  = $search;
            $sPrefix = "{$search}%";

            // Multi-token fuzzy matching: e.g. "item 30 kg" matches "item b 30 kg"
            // Also handles unit combos: e.g. "30kg" matches both "30kg" and "30 kg"
            $tokens = array_values(array_filter(preg_split('/\s+/', $search), fn($t) => $t !== ''));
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
            if (!$tokenConds) {
                $tokenParams[] = $sWild;
            }

            $where[] = "({$nameWhereSql} OR i.item_code = ? OR i.item_code LIKE ? OR i.ean_upc_code = ? OR i.ean_upc_code LIKE ?)";
            $params  = array_merge($params, $tokenParams, [$sExact, $sPrefix, $sExact, $sPrefix]);

            // Rank exact code / barcode match first, then prefix, then exact name, then prefix, then phrase, then multi-token
            $orderSql = "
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
            ";
            $orderParams = [$sExact, $sExact, $sPrefix, $sPrefix, $sExact, $sPrefix, $sWild];
        }

        if ($code !== '') {
            $cExact  = $code;
            $cPrefix = "{$code}%";
            $where[] = '(i.item_code = ? OR i.item_code LIKE ? OR i.ean_upc_code = ? OR i.ean_upc_code LIKE ?)';
            $params  = array_merge($params, [$cExact, $cPrefix, $cExact, $cPrefix]);

            if ($search === '') {
                $orderSql = "
                    CASE
                        WHEN i.item_code = ? THEN 1
                        WHEN i.ean_upc_code = ? THEN 2
                        WHEN i.item_code LIKE ? THEN 3
                        WHEN i.ean_upc_code LIKE ? THEN 4
                        ELSE 5
                    END ASC,
                    i.name ASC
                ";
                $orderParams = [$cExact, $cExact, $cPrefix, $cPrefix];
            }
        }

        $whereClause = $where ? 'WHERE ' . implode(' AND ', $where) : '';

        $todayDateStr = \Carbon\Carbon::today()->format('Y-m-d');

        $sql = "
            SELECT
                i.id,
                i.name,
                COALESCE(i.item_code, '')  AS item_code,
                COALESCE(i.ean_upc_code, '') AS ean_upc_code,
                COALESCE(st.quantity, 0)   AS qty,
                COALESCE(i.cost_price, i.landing_cost, 0) AS unit_cost,
                COALESCE(i.mrp, 0)         AS mrp,
                ei.exp_date
            FROM items i
            LEFT JOIN item_stocks st
                   ON st.item_id = i.id AND st.branch_id = ?
            LEFT JOIN (
                SELECT pi2.item_id,
                       COALESCE(
                           MIN(CASE WHEN pi2.exp_date >= '{$todayDateStr}' THEN pi2.exp_date ELSE NULL END),
                           MIN(pi2.exp_date)
                       ) AS exp_date
                FROM purchase_invoice_items pi2
                INNER JOIN purchase_invoices pih
                        ON pih.id = pi2.purchase_invoice_id AND pih.branch_id = ?
                WHERE pi2.exp_date IS NOT NULL
                  AND CAST(pi2.exp_date AS CHAR) NOT IN ('', '0000-00-00')
                GROUP BY pi2.item_id
            ) ei ON ei.item_id = i.id
            {$whereClause}
            ORDER BY {$orderSql}
            LIMIT {$limit}
        ";

        $finalParams = array_merge($params, $orderParams);
        $rows = DB::select($sql, $finalParams);

        // Fallback: for rows without branch-specific expiry, try cross-branch
        $noExpIds = collect($rows)->filter(fn ($r) => empty($r->exp_date))->pluck('id')->all();
        $expiryFallback = [];
        if (! empty($noExpIds)) {
            $ph = implode(',', array_fill(0, count($noExpIds), '?'));
            $fbSql = "
                SELECT pi2.item_id,
                       COALESCE(
                           MIN(CASE WHEN pi2.exp_date >= '{$todayDateStr}' THEN pi2.exp_date ELSE NULL END),
                           MIN(pi2.exp_date)
                       ) AS exp_date
                FROM purchase_invoice_items pi2
                WHERE pi2.item_id IN ({$ph})
                  AND pi2.exp_date IS NOT NULL
                  AND CAST(pi2.exp_date AS CHAR) NOT IN ('', '0000-00-00')
                GROUP BY pi2.item_id
            ";
            foreach (DB::select($fbSql, $noExpIds) as $fb) {
                $expiryFallback[$fb->item_id] = $fb->exp_date;
            }
        }

        $result = [];
        foreach ($rows as $row) {
            $expRaw = $row->exp_date ?? ($expiryFallback[$row->id] ?? null);
            $exp = null;
            if (! empty($expRaw) && $expRaw !== '0000-00-00') {
                try {
                    $exp = \Carbon\Carbon::parse($expRaw)->format('Y-m-d');
                } catch (\Throwable) {
                    $exp = (string) $expRaw;
                }
            }

            if ($expiry !== '' && (! $exp || ! str_contains($exp, $expiry))) {
                continue;
            }

            $displayCode = $row->item_code ?: ($row->ean_upc_code ?: '');
            $availWithReserved = (float) $row->qty + (float) ($reservedByItem[(int) $row->id] ?? 0);
            $result[] = [
                'id'       => $row->id,
                'name'     => $row->name,
                'code'     => $displayCode,
                'barcode'  => $row->ean_upc_code,
                'item_code'=> $row->item_code,
                'exp_date' => $exp,
                'qty'      => $availWithReserved,
                'available_qty' => $availWithReserved,
                'unit_cost' => (float) ($row->unit_cost ?? 0),
                'cost_price' => (float) ($row->unit_cost ?? 0),
                'mrp'       => (float) ($row->mrp ?? 0),
            ];
        }

        return response()->json(['items' => $result]);
    }

    public function searchItems(Request $request)
    {
        $q = trim($request->input('q', ''));
        if (strlen($q) < 1) {
            return response()->json([]);
        }

        $branchId = (int) ($request->input('branch_id') ?: $request->input('from_branch_id') ?: $this->resolveActiveBranchId($request));

        $items = Item::where('status', true)
            ->whereHas('stocks', function ($query) use ($branchId) {
                $query->where('branch_id', $branchId)->where('quantity', '>', 0);
            })
            ->with([
                'gstTax',
                'brand',
                'stocks' => fn ($query) => $query->where('branch_id', $branchId),
            ])
            ->where(function ($query) use ($q) {
                $query->where('name', 'like', "%{$q}%")
                    ->orWhere('alias', 'like', "%{$q}%");
            })
            ->orderBy('name')
            ->limit(50)
            ->get();

        return response()->json($items->map(function ($item) {
            $stock = $item->stocks->first();
            $displayCode = $item->item_code ?: ($item->ean_upc_code ? "Barcode: {$item->ean_upc_code}" : "");
            $codeStr = $displayCode ? " [{$displayCode}]" : "";

            return [
                'id' => $item->id,
                'text' => "{$item->name}{$codeStr}",
                'name' => $item->name,
                'code' => $item->item_code ?: ($item->ean_upc_code ?: ''),
                'item_code' => $item->item_code ?: '',
                'barcode' => $item->ean_upc_code ?: '',
                'brand' => $item->brand?->name ?? '-',
                'available_qty' => (float) ($stock?->quantity ?? 0),
                'exp_date' => $this->resolveItemExpiry($item, $stock),
                'unit_cost' => (float) (($stock && (float)$stock->cost_price > 0) ? $stock->cost_price : ($item->cost_price ?: ($item->landing_cost ?: ($item->sell_price ?: 0)))),
                'cost_price' => (float) (($stock && (float)$stock->cost_price > 0) ? $stock->cost_price : ($item->cost_price ?: ($item->landing_cost ?: ($item->sell_price ?: 0)))),
                'mrp' => (float) (($stock && (float)$stock->mrp > 0) ? $stock->mrp : ($item->mrp ?? 0)),
            ];
        }));
    }

    public function getItemByCode(Request $request)
    {
        $code = trim($request->input('code', ''));
        $itemId = (int) $request->input('item_id');
        if ($code === '' && ! $itemId) {
            return response()->json(['found' => false]);
        }

        $branchId = (int) ($request->input('branch_id') ?: $request->input('from_branch_id') ?: $this->resolveActiveBranchId($request));

        $query = Item::where('status', true)
            ->with(['stocks' => fn ($query) => $query->where('branch_id', $branchId)]);

        if ($itemId > 0) {
            $query->where('id', $itemId);
        } else {
            $query->where(function ($q) use ($code) {
                $q->where('item_code', $code)
                  ->orWhere('ean_upc_code', $code)
                  ->orWhere('alias', $code);
            });
        }

        $item = $query->first();

        if (! $item) {
            return response()->json(['found' => false]);
        }

        [$reservedByItem, $reservedByBatch] = $this->resolveEditTransferReservation($request, $branchId);
        $reservedForItem = (float) ($reservedByItem[$item->id] ?? 0);

        $stock = $item->stocks->first();
        $avail = (float) ($stock?->quantity ?? 0) + $reservedForItem;
        if ($avail <= 0) {
            return response()->json([
                'found' => false,
                'error' => "Product '{$item->name}' has 0 available stock in this branch. Cannot transfer.",
            ]);
        }

        $batchService = app(\App\Services\Inventory\BatchStockService::class);
        $resolvedBatches = $batchService->getItemBatches($item->id, $branchId);

        $batches = [];
        $matchedBatchKeys = [];
        foreach ($resolvedBatches as $b) {
            $displayBatchNo = !empty($b['batch_no']) ? trim($b['batch_no']) : '';
            $rawBatchNo     = isset($b['raw_batch_no']) ? trim((string) $b['raw_batch_no']) : $displayBatchNo;
            $bExp = ! empty($b['exp_date']) ? substr((string) $b['exp_date'], 0, 10) : '';
            $bMrp = number_format((float) ($b['mrp'] ?? 0), 2, '.', '');
            $bKey = "{$item->id}|{$rawBatchNo}|{$bExp}|{$bMrp}";
            $matchedBatchKeys[$bKey] = true;
            $remQty = (float) ($b['remaining_qty'] ?? 0) + (float) ($reservedByBatch[$bKey] ?? 0);
            if ($remQty > 0) {
                $batches[] = [
                    'productname'  => $item->name,
                    'code'         => $item->item_code ?: ($item->ean_upc_code ?: ''),
                    'batch_no'     => $displayBatchNo,   // shown in UI badge / modal
                    'raw_batch_no' => $rawBatchNo,        // stored in hidden input & submitted to DB
                    'exp_date'     => $b['exp_date'],
                    'qty'          => $remQty,
                    'available_qty'=> $remQty,
                    'cost_price'   => (float) ($b['cost_price'] > 0 ? $b['cost_price'] : ($item->cost_price ?: ($item->landing_cost ?: ($item->sell_price ?: 0)))),
                    'sell_price'   => (float) ($b['sell_price'] ?: ($item->sell_price ?: 0)),
                    'mrp'          => (float) ($b['mrp'] ?: ($item->mrp ?: 0)),
                ];
            }
        }
        foreach ($reservedByBatch as $bKey => $resQty) {
            if ($resQty <= 0 || isset($matchedBatchKeys[$bKey]) || ! str_starts_with($bKey, "{$item->id}|")) {
                continue;
            }
            [, $rBatchNo, $rExp, $rMrp] = explode('|', $bKey);
            $batches[] = [
                'productname'  => $item->name,
                'code'         => $item->item_code ?: ($item->ean_upc_code ?: ''),
                'batch_no'     => $rBatchNo,
                'raw_batch_no' => $rBatchNo,
                'exp_date'     => $rExp ?: null,
                'qty'          => $resQty,
                'available_qty'=> $resQty,
                'cost_price'   => (float) ($item->cost_price ?: ($item->landing_cost ?: ($item->sell_price ?: 0))),
                'sell_price'   => (float) ($item->sell_price ?: 0),
                'mrp'          => (float) ($rMrp ?: ($item->mrp ?: 0)),
            ];
        }

        if (empty($batches) && $avail > 0) {
            $batches[] = [
                'productname'  => $item->name,
                'code'         => $item->item_code ?: ($item->ean_upc_code ?: ''),
                'batch_no'     => '',
                'raw_batch_no' => '',
                'exp_date'     => $this->resolveItemExpiry($item, $stock),
                'qty'          => $avail,
                'available_qty'=> $avail,
                'cost_price'   => (float) ($item->cost_price ?: ($item->landing_cost ?: ($item->sell_price ?: 0))),
                'sell_price'   => (float) ($item->sell_price ?: 0),
                'mrp'          => (float) ($item->mrp ?: 0),
            ];
        }

        $todayStr = now()->toDateString();

        // Sort batches: unexpired batches first (FEFO: earliest unexpired exp_date ASC), expired batches at the end
        usort($batches, function ($a, $b) use ($todayStr) {
            $aExpired = !empty($a['exp_date']) && $a['exp_date'] < $todayStr;
            $bExpired = !empty($b['exp_date']) && $b['exp_date'] < $todayStr;

            if ($aExpired !== $bExpired) {
                return $aExpired ? 1 : -1; // unexpired comes first
            }

            $aExp = $a['exp_date'] ?: '9999-12-31';
            $bExp = $b['exp_date'] ?: '9999-12-31';
            if ($aExp !== $bExp) {
                return strcmp($aExp, $bExp);
            }

            return ($b['qty'] ?? 0) <=> ($a['qty'] ?? 0);
        });

        // Default to the first UNEXPIRED batch if available, otherwise first batch
        $defaultBatch = null;
        foreach ($batches as $b) {
            if (empty($b['exp_date']) || $b['exp_date'] >= $todayStr) {
                $defaultBatch = $b;
                break;
            }
        }
        if (!$defaultBatch && !empty($batches)) {
            $defaultBatch = $batches[0];
        }

        // Use the RAW batch_no (actual DB value) for top-level item.batch_no so hidden input is correct
        $rawDefaultBatchNo = $defaultBatch ? ($defaultBatch['raw_batch_no'] ?? '') : null;
        $expDate  = $defaultBatch ? $defaultBatch['exp_date'] : $this->resolveItemExpiry($item, $stock);
        $availQty = $defaultBatch ? (float) $defaultBatch['qty'] : $avail;

        // Block ONLY if ALL available stock is expired!
        $allExpired = !empty($batches) && collect($batches)->every(function ($b) use ($todayStr) {
            return !empty($b['exp_date']) && $b['exp_date'] < $todayStr;
        });

        if ($allExpired && $expDate && $expDate < $todayStr) {
            return response()->json([
                'found' => false,
                'error' => "All stock for '{$item->name}' has expired (expired on {$expDate}). Transfer of expired items is not permitted.",
            ]);
        }

        $displayCode = $item->item_code ?: ($item->ean_upc_code ? "Barcode: {$item->ean_upc_code}" : "");
        $codeStr = $displayCode ? " [{$displayCode}]" : "";

        $defaultCost = $defaultBatch ? (float) ($defaultBatch['cost_price'] ?? 0) : 0;
        if ($defaultCost <= 0) {
            $defaultCost = (float) ($item->cost_price ?: ($item->landing_cost ?: ($item->sell_price ?: 0)));
        }

        return response()->json([
            'found' => true,
            'item' => [
                'id'            => $item->id,
                'name'          => $item->name,
                'text'          => "{$item->name}{$codeStr}",
                'code'          => $item->item_code ?: ($item->ean_upc_code ?: ''),
                'item_code'     => $item->item_code ?: '',
                'barcode'       => $item->ean_upc_code ?: '',
                'batch_no'      => $rawDefaultBatchNo,   // actual DB batch value (may be '' for unbatched)
                'available_qty' => $availQty,
                'exp_date'      => $expDate,
                'unit_cost'     => $defaultCost,
                'cost_price'    => $defaultCost,
                'mrp'           => (float) ($defaultBatch ? ($defaultBatch['mrp'] ?? ($item->mrp ?? 0)) : ($item->mrp ?? 0)),
                'batches'       => $batches,
            ],
        ]);
    }

    private function resolveItemExpiry(Item $item, ?ItemStock $stock): ?string
    {
        if (!empty($stock?->exp_date) && (string)$stock->exp_date !== '0000-00-00') {
            try {
                return \Carbon\Carbon::parse($stock->exp_date)->format('Y-m-d');
            } catch (\Throwable) {}
        }

        $fbExp = DB::table('purchase_invoice_items')
            ->where('item_id', $item->id)
            ->whereNotNull('exp_date')
            ->whereNotIn('exp_date', ['', '0000-00-00'])
            ->orderBy('id', 'desc')
            ->value('exp_date');

        if ($fbExp) {
            try {
                return \Carbon\Carbon::parse($fbExp)->format('Y-m-d');
            } catch (\Throwable) {}
        }

        $fbExp = DB::table('stock_ledger')
            ->where('item_id', $item->id)
            ->whereNotNull('exp_date')
            ->whereNotIn('exp_date', ['', '0000-00-00'])
            ->orderByDesc('id')
            ->value('exp_date');

        if ($fbExp) {
            try {
                return \Carbon\Carbon::parse($fbExp)->format('Y-m-d');
            } catch (\Throwable) {}
        }

        $fbExp = DB::table('opening_stock_items')
            ->where('item_id', $item->id)
            ->whereNotNull('exp_date')
            ->whereNotIn('exp_date', ['', '0000-00-00'])
            ->orderByDesc('id')
            ->value('exp_date');

        if ($fbExp) {
            try {
                return \Carbon\Carbon::parse($fbExp)->format('Y-m-d');
            } catch (\Throwable) {}
        }

        return null;
    }

    private function nextNumber(?int $branchId = null, ?string $date = null): string
    {
        $branchId = $branchId ?: session('active_branch_id', auth()->user()?->branch_id);

        return app(\App\Services\Accounting\DocumentNumberingService::class)->generate(
            'stock_transfer',
            $branchId ? (int) $branchId : null,
            $date
        );
    }

    private function formOptions(): array
    {
        return [
            'branches' => Branch::where('status', true)->orderBy('name')->pluck('name', 'id'),
        ];
    }

    private function validateData(Request $request): array
    {
        // 1. Pre-normalize transfer_date (handles DD/MM/YYYY and DDMMYYYY)
        if ($request->filled('transfer_date')) {
            $request->merge(['transfer_date' => $this->normalizeDate($request->input('transfer_date'))]);
        }

        // 2. Pre-filter items to drop empty rows and pre-normalize exp_date before validation
        if ($request->has('items') && is_array($request->input('items'))) {
            $filteredItems = array_values(array_filter($request->input('items'), function ($line) {
                return !empty($line['item_id']) && (!isset($line['qty']) || (float)$line['qty'] > 0);
            }));
            foreach ($filteredItems as $k => $item) {
                if (!empty($item['exp_date'])) {
                    $filteredItems[$k]['exp_date'] = $this->normalizeDate($item['exp_date']);
                }
            }
            $request->merge(['items' => $filteredItems]);
        }

        $today = date('Y-m-d');
        $headerRules = [
            'transfer_date' => ['required', 'date', "before_or_equal:{$today}"],
            'from_branch_id' => ['required', 'exists:branches,id', 'different:to_branch_id'],
            'to_branch_id' => ['required', 'exists:branches,id', 'different:from_branch_id'],
            'remarks' => ['nullable', 'string'],
            'posting_key' => ['nullable', 'string', 'max:100'],
        ];

        $headerMessages = [
            'transfer_date.before_or_equal' => 'Future date is not allowed for Transfer Date.',
            'from_branch_id.different' => 'From Branch must be different from Destination Branch.',
            'to_branch_id.different' => 'To Branch must be different from Source Branch.',
        ];

        $dynamicService = app(\App\Services\DynamicValidationService::class);
        $dynamicService->applyTo('stock_transfers', $headerRules, $headerMessages);

        $header = $request->validate($headerRules, $headerMessages);

        $header['transfer_date'] = $this->normalizeDate($header['transfer_date']);

        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.item_id' => ['required', 'exists:items,id'],
            'items.*.batch_no' => ['nullable', 'string', 'max:100'],
            'items.*.exp_date' => ['nullable', 'date'],
            'items.*.qty' => ['required', 'integer', 'min:1'],
            'items.*.unit_cost' => ['nullable', 'numeric'],
            'items.*.mrp' => ['nullable', 'numeric', 'min:0'],
        ], [
            'items.*.qty.integer' => 'Transfer Quantity must be a whole number (decimals are not permitted).',
            'items.*.qty.min' => 'Transfer Quantity must be at least 1.',
        ]);

        $todayStr = now()->toDateString();
        $expiredItems = [];

        $items = collect($validated['items'])->map(function ($line) use ($todayStr, &$expiredItems) {
            $normalizedExp = $this->normalizeDate($line['exp_date'] ?? null);
            $line['exp_date'] = $normalizedExp;

            if (!empty($normalizedExp) && $normalizedExp < $todayStr) {
                $item = Item::find($line['item_id']);
                $itemName = $item ? $item->name : "Item #{$line['item_id']}";
                $expiredItems[] = "{$itemName} (Expired on {$normalizedExp})";
            }

            return $line;
        })->all();

        if (!empty($expiredItems)) {
            throw ValidationException::withMessages([
                'items' => 'Cannot transfer out expired products: ' . implode(', ', $expiredItems) . '. Transfer of expired items is not permitted.',
            ]);
        }

        return ['header' => $header, 'items' => $items];
    }
}
