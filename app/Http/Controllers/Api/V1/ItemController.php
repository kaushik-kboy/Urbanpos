<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Item;
use App\Models\ItemStock;
use App\Services\Inventory\BatchStockService;
use Illuminate\Http\Request;

class ItemController extends Controller
{
    public function __construct(private BatchStockService $batchStockService)
    {
    }

    /**
     * Paginated product search by item_code / name / ean_upc_code.
     */
    public function search(Request $request)
    {
        $request->validate([
            'q' => ['nullable', 'string', 'max:255'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            // Same product filters the web item master uses (Master\ItemController@index).
            'category_value_id' => ['nullable', 'integer', 'exists:item_category_values,id'],
            'brand_id' => ['nullable', 'integer', 'exists:brands,id'],
        ]);

        $q = trim((string) $request->query('q', ''));
        $perPage = (int) $request->query('per_page', 20);

        $query = Item::query()->where('status', true);

        if ($categoryValueId = $request->query('category_value_id')) {
            $query->where('category_value_id', $categoryValueId);
        }

        if ($brandId = $request->query('brand_id')) {
            $query->where('brand_id', $brandId);
        }

        if ($q !== '') {
            if (Item::where('item_code', $q)->exists()) {
                $query->where('item_code', $q);
            } elseif (Item::where('ean_upc_code', $q)->exists()) {
                $query->where('ean_upc_code', $q);
            } else {
                $query->where(function ($sub) use ($q) {
                    $sub->where('item_code', 'like', "{$q}%")
                        ->orWhere('name', 'like', "%{$q}%")
                        ->orWhere('ean_upc_code', 'like', "{$q}%");
                });
            }
        }

        $items = $query->orderBy('name')
            ->paginate($perPage)
            ->through(fn (Item $item) => [
                'id' => $item->id,
                'item_code' => $item->item_code,
                'name' => $item->name,
                'ean_upc_code' => $item->ean_upc_code,
                'mrp' => $item->mrp,
                'brand_id' => $item->brand_id,
                'category_value_id' => $item->category_value_id,
            ]);

        return response()->json($items);
    }

    /**
     * Lookup by the item's single EAN/UPC barcode.
     */
    public function byBarcode(Request $request, string $code)
    {
        $item = Item::where('ean_upc_code', $code)
            ->orWhere('item_code', $code)
            ->first();

        if (! $item) {
            return response()->json(['message' => 'No item found for this barcode.'], 404);
        }

        return response()->json([
            'data' => [
                'id' => $item->id,
                'item_code' => $item->item_code,
                'name' => $item->name,
                'ean_upc_code' => $item->ean_upc_code,
                'mrp' => $item->mrp,
                'batch_expiry_details' => $item->batch_expiry_details,
                'shelf_life_days' => $item->shelf_life_days,
            ],
        ]);
    }

    /**
     * Batch/expiry reconstruction for an item in a branch, via the read-only
     * BatchStockService — the same source used by the manager's batch view.
     *
     * Blind counting (master prompt §6): a Staff-only user (not also Manager/Owner)
     * must NEVER receive the system quantity in the response body — the 'remaining_qty'
     * key (current system stock for the batch) is stripped entirely, not merely hidden
     * client-side. Manager/Owner responses keep it.
     */
    public function batches(Request $request, Item $item)
    {
        $request->validate([
            'branch_id' => ['required', 'integer', 'exists:branches,id'],
        ]);

        $branchId = (int) $request->query('branch_id');

        $batches = $this->batchStockService->getItemBatches($item->id, $branchId);

        $user = $request->user();
        $isBlindStaff = $user->hasRole('Staff') && ! $user->hasAnyRole(['Manager', 'Owner']);

        $data = $batches->map(function (array $batch) use ($isBlindStaff) {
            if ($isBlindStaff) {
                unset($batch['remaining_qty']);
            }

            return $batch;
        })->values();

        return response()->json(['data' => $data]);
    }

    /**
     * Quick Item View endpoint: returns active branch-wise batches with live remaining
     * quantities across all active branches, putting the caller's branch first.
     */
    public function batchesByBranch(Request $request, Item $item)
    {
        $preferredBranchId = $request->query('preferred_branch_id') ?: $request->user()?->branch_id;

        $branches = Branch::query()
            ->where('status', true)
            ->orderBy('name')
            ->get(['id', 'name'])
            ->sortBy(function (Branch $branch) use ($preferredBranchId) {
                return ($preferredBranchId !== null && (int) $branch->id === (int) $preferredBranchId)
                    ? '0_'.$branch->name
                    : '1_'.$branch->name;
            })
            ->values();

        $stockByBranch = ItemStock::where('item_id', $item->id)
            ->pluck('quantity', 'branch_id');

        $result = $branches->map(function (Branch $branch) use ($item, $stockByBranch) {
            $batches = $this->batchStockService->getItemBatches($item->id, $branch->id)
                ->map(fn (array $b) => [
                    'batch_no' => $b['batch_no'] ?? '-',
                    'raw_batch_no' => $b['raw_batch_no'] ?? '',
                    'exp_date' => $b['exp_date'] ?? null,
                    'remaining_qty' => (float) ($b['remaining_qty'] ?? 0),
                    'mrp' => isset($b['mrp']) ? (float) $b['mrp'] : null,
                    'sell_price' => isset($b['sell_price']) ? (float) $b['sell_price'] : null,
                    'rack_section' => $b['rack_section'] ?? null,
                ])
                ->values();

            $branchStockQty = (float) ($stockByBranch[$branch->id] ?? 0);
            $batchSum = (float) $batches->sum('remaining_qty');

            return [
                'branch_id' => $branch->id,
                'branch_name' => $branch->name,
                'total_qty' => $batches->isNotEmpty() ? $batchSum : $branchStockQty,
                'batches' => $batches,
            ];
        })->values();

        return response()->json(['data' => $result]);
    }
}
