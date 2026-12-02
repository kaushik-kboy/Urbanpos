<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\PurchaseReceiptNote;
use App\Services\Accounting\DocumentNumberingService;
use App\Services\Audit\AuditLogger;
use App\Services\Inventory\StockLedgerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PurchaseOrderController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $query = PurchaseOrder::with(['supplier:id,name,phone,mobile', 'branch:id,name'])
            ->withCount('items');

        if ($request->filled('supplier_id')) {
            $query->where('supplier_id', $request->query('supplier_id'));
        }

        if ($request->filled('status')) {
            $status = $request->query('status');
            if ($status !== 'all') {
                $query->where('status', $status);
            }
        } else {
            $query->where('status', 'Open');
        }

        if ($user && $user->branch_id && ! $user->hasRole('Owner') && $user->email !== 'admin@urbanpos.com') {
            $query->where('branch_id', $user->branch_id);
        } elseif ($request->filled('branch_id')) {
            $query->where('branch_id', $request->query('branch_id'));
        }

        if ($request->filled('search')) {
            $search = trim($request->query('search'));
            $query->where(function ($q) use ($search) {
                $q->where('po_number', 'like', "%{$search}%")
                    ->orWhereHas('supplier', function ($sq) use ($search) {
                        $sq->where('name', 'like', "%{$search}%");
                    });
            });
        }

        $orders = $query->orderByDesc('po_date')->limit(50)->get()->map(function ($po) {
            return [
                'id' => (string) $po->id,
                'po_number' => $po->po_number,
                'po_date' => $po->po_date ? $po->po_date->format('Y-m-d') : null,
                'supplier_id' => (string) $po->supplier_id,
                'supplier_name' => $po->supplier?->name ?? 'Unknown Supplier',
                'supplier_phone' => $po->supplier?->mobile ?? $po->supplier?->phone,
                'branch_id' => (string) $po->branch_id,
                'branch_name' => $po->branch?->name ?? 'Main Branch',
                'status' => $po->status,
                'total_qty' => (float) $po->total_qty,
                'total_items' => $po->items_count,
                'total_amount' => (float) $po->total,
                'remarks' => $po->remarks,
            ];
        });

        return response()->json(['data' => $orders]);
    }

    public function show(Request $request, int|string $id): JsonResponse
    {
        $po = PurchaseOrder::with([
            'supplier:id,name,phone,mobile',
            'branch:id,name',
            'items.item:id,name,item_code,ean_upc_code,mrp,cost_price,sell_price',
        ])->find($id);

        if (! $po) {
            return response()->json(['message' => 'Purchase order not found.'], 404);
        }

        $items = $po->items->map(function ($poItem) {
            $item = $poItem->item;

            return [
                'id' => (string) $poItem->id,
                'po_item_id' => (string) $poItem->id,
                'item_id' => (string) $poItem->item_id,
                'name' => $item?->name ?? 'Unknown Item',
                'item_code' => $item?->item_code,
                'barcode' => $item?->ean_upc_code ?? $item?->item_code ?? '',
                'ordered_qty' => (float) $poItem->qty,
                'received_qty' => (float) $poItem->received_qty,
                'cost_price' => (float) $poItem->cost_price,
                'mrp' => (float) $poItem->mrp,
            ];
        });

        return response()->json([
            'data' => [
                'id' => (string) $po->id,
                'po_number' => $po->po_number,
                'po_date' => $po->po_date ? $po->po_date->format('Y-m-d') : null,
                'supplier_id' => (string) $po->supplier_id,
                'supplier_name' => $po->supplier?->name ?? 'Unknown Supplier',
                'branch_id' => (string) $po->branch_id,
                'branch_name' => $po->branch?->name ?? 'Main Branch',
                'status' => $po->status,
                'total_qty' => (float) $po->total_qty,
                'total_items' => $po->items->count(),
                'total_amount' => (float) $po->total,
                'remarks' => $po->remarks,
                'items' => $items,
            ],
        ]);
    }

    /**
     * Direct PO Inward (GRN) from Mobile App:
     * Creates a PurchaseReceiptNote linked to the PO, posts PURCHASE_RECEIPT to StockLedger,
     * increments PurchaseOrderItem.received_qty, and updates PurchaseOrder status (Open / Closed).
     */
    public function inward(
        Request $request,
        int|string $id,
        StockLedgerService $stockLedger,
        DocumentNumberingService $numbering,
        AuditLogger $auditLogger
    ): JsonResponse {
        $po = PurchaseOrder::with(['items.item', 'supplier:id,name', 'branch:id,name'])->find($id);
        if (! $po) {
            return response()->json(['message' => 'Purchase order not found.'], 404);
        }

        $user = $request->user();
        $isGlobalAdmin = $user && (
            $user->hasRole(['Owner', 'Admin', 'Super Admin', 'Administrator']) ||
            $user->email === 'admin@urbanpos.com' ||
            ! $user->branch_id
        );

        if (! $isGlobalAdmin && (int) $po->branch_id !== (int) $user->branch_id) {
            return response()->json(['message' => 'You cannot inward a Purchase Order belonging to another branch.'], 403);
        }

        if ($po->status === 'Cancelled') {
            return response()->json(['message' => 'Cannot inward a cancelled Purchase Order.'], 422);
        }

        $validated = $request->validate([
            'receipt_date' => ['nullable', 'date'],
            'supplier_challan_no' => ['nullable', 'string', 'max:100'],
            'remarks' => ['nullable', 'string', 'max:500'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.po_item_id' => ['required', 'integer'],
            'items.*.received_qty' => ['required', 'integer', 'min:1'],
            'items.*.rejected_qty' => ['nullable', 'integer', 'min:0'],
            'items.*.batch_no' => ['nullable', 'string', 'max:100'],
            'items.*.exp_date' => ['nullable', 'date'],
        ]);

        $receiptDate = ! empty($validated['receipt_date'])
            ? \Carbon\Carbon::parse($validated['receipt_date'])->toDateString()
            : now()->toDateString();

        $poItemsById = $po->items->keyBy('id');
        foreach ($validated['items'] as $idx => $line) {
            if (! $poItemsById->has((int) $line['po_item_id'])) {
                return response()->json([
                    'message' => "Item line #{$idx} does not belong to Purchase Order {$po->po_number}.",
                ], 422);
            }
        }

        $receiptNote = DB::transaction(function () use ($po, $validated, $receiptDate, $user, $stockLedger, $numbering, $auditLogger) {
            $lockedPo = PurchaseOrder::with('items')->whereKey($po->id)->lockForUpdate()->firstOrFail();
            $lockedItems = $lockedPo->items->keyBy('id');

            $totOrdered = 0.0;
            $totReceived = 0.0;
            $totAccepted = 0.0;
            $totRejected = 0.0;
            $totAmount = 0.0;
            $preparedLines = [];

            foreach ($validated['items'] as $line) {
                /** @var PurchaseOrderItem $poItem */
                $poItem = $lockedItems->get((int) $line['po_item_id']);
                $receivedQty = (int) $line['received_qty'];
                $rejectedQty = (int) ($line['rejected_qty'] ?? 0);
                $acceptedQty = max(0, $receivedQty - $rejectedQty);
                $unitCost = (float) ($poItem->cost_price ?? 0);

                $totOrdered += (float) $poItem->qty;
                $totReceived += $receivedQty;
                $totAccepted += $acceptedQty;
                $totRejected += $rejectedQty;
                $totAmount += round($acceptedQty * $unitCost, 2);

                $preparedLines[] = [
                    'po_item' => $poItem,
                    'ordered_qty' => (float) $poItem->qty,
                    'received_qty' => $receivedQty,
                    'accepted_qty' => $acceptedQty,
                    'rejected_qty' => $rejectedQty,
                    'unit_cost' => $unitCost,
                    'mrp' => $poItem->mrp !== null ? (float) $poItem->mrp : null,
                    'batch_no' => $line['batch_no'] ?? null,
                    'exp_date' => $line['exp_date'] ?? null,
                ];
            }

            $receiptNumber = $numbering->generate('purchase_receipt_note', (int) $lockedPo->branch_id, $receiptDate);

            $rn = PurchaseReceiptNote::create([
                'receipt_number' => $receiptNumber,
                'receipt_date' => $receiptDate,
                'supplier_id' => $lockedPo->supplier_id,
                'branch_id' => $lockedPo->branch_id,
                'purchase_order_id' => $lockedPo->id,
                'supplier_challan_no' => $validated['supplier_challan_no'] ?? null,
                'total_ordered_qty' => $totOrdered,
                'total_received_qty' => $totReceived,
                'total_accepted_qty' => $totAccepted,
                'total_rejected_qty' => $totRejected,
                'total_amount' => $totAmount,
                'status' => 'Received',
                'remarks' => $validated['remarks'] ?? 'Mobile app PO inward',
                'created_by_id' => $user?->id,
            ]);

            foreach ($preparedLines as $pLine) {
                /** @var PurchaseOrderItem $poItem */
                $poItem = $pLine['po_item'];

                $rn->items()->create([
                    'purchase_order_item_id' => $poItem->id,
                    'item_id' => $poItem->item_id,
                    'ordered_qty' => $pLine['ordered_qty'],
                    'received_qty' => $pLine['received_qty'],
                    'accepted_qty' => $pLine['accepted_qty'],
                    'rejected_qty' => $pLine['rejected_qty'],
                    'unit_cost' => $pLine['unit_cost'],
                    'mrp' => $pLine['mrp'],
                    'batch_no' => $pLine['batch_no'],
                    'exp_date' => $pLine['exp_date'],
                ]);

                if ($pLine['accepted_qty'] > 0) {
                    $stockLedger->post(
                        itemId: (int) $poItem->item_id,
                        branchId: (int) $lockedPo->branch_id,
                        movementType: 'PURCHASE_RECEIPT',
                        qtyDelta: (float) $pLine['accepted_qty'],
                        unitCost: $pLine['unit_cost'],
                        referenceType: PurchaseReceiptNote::class,
                        referenceId: $rn->id,
                        documentDate: $receiptDate,
                        userId: $user?->id,
                        expDate: $pLine['exp_date'],
                        batchNo: $pLine['batch_no'],
                    );

                    $poItem->increment('received_qty', $pLine['accepted_qty']);
                }
            }

            $freshPo = PurchaseOrder::with('items')->find($lockedPo->id);
            $allReceived = $freshPo->items->every(fn ($item) => (float) ($item->received_qty ?? 0) >= (float) $item->qty);
            $freshPo->update(['status' => $allReceived ? 'Closed' : 'Open']);

            $auditLogger->log('create', $rn, [], $rn->toArray(), 'Mobile app PO inward GRN created');

            return $rn->load(['purchaseOrder.items']);
        });

        return response()->json([
            'message' => "PO {$po->po_number} inwarded successfully (GRN {$receiptNote->receipt_number}).",
            'data' => [
                'receipt_note_id' => (string) $receiptNote->id,
                'receipt_number' => $receiptNote->receipt_number,
                'po_id' => (string) $po->id,
                'po_number' => $po->po_number,
                'po_status' => $receiptNote->purchaseOrder?->status ?? $po->status,
                'total_accepted_qty' => (int) $receiptNote->total_accepted_qty,
            ],
        ], 201);
    }
}
