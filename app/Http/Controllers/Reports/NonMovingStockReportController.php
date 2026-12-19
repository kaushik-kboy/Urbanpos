<?php

namespace App\Http\Controllers\Reports;

use App\Exports\GenericReportExport;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Brand;
use App\Models\ItemCategoryValue;
use App\Models\ItemStock;
use App\Models\StockLedger;
use App\Models\Supplier;
use App\Services\Reports\ReportPermissionRegistry;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class NonMovingStockReportController extends Controller
{
    public const PER_PAGE = 25;

    /**
     * Ordered non-selling bucket definitions.
     *
     * @return array<string, array{label: string, short: string, hint: string, badge: string, border: string, text: string}>
     */
    public static function bucketMeta(): array
    {
        return [
            '0_30' => [
                'label'  => '0 – 30 Days',
                'short'  => '0–30',
                'hint'   => 'Active',
                'badge'  => 'badge-success',
                'border' => 'border-success',
                'text'   => 'text-success',
            ],
            '31_60' => [
                'label'  => '31 – 60 Days',
                'short'  => '31–60',
                'hint'   => 'Slow Moving',
                'badge'  => 'badge-info',
                'border' => 'border-info',
                'text'   => 'text-info',
            ],
            '61_90' => [
                'label'  => '61 – 90 Days',
                'short'  => '61–90',
                'hint'   => 'Very Slow',
                'badge'  => 'badge-warning',
                'border' => 'border-warning',
                'text'   => 'text-warning',
            ],
            '91_180' => [
                'label'  => '91 – 180 Days',
                'short'  => '91–180',
                'hint'   => 'Non-Moving',
                'badge'  => 'badge-orange',
                'border' => 'border-warning',
                'text'   => 'text-orange',
            ],
            'gt_180' => [
                'label'  => '> 180 Days',
                'short'  => '> 180',
                'hint'   => 'Dead Stock',
                'badge'  => 'badge-danger',
                'border' => 'border-danger',
                'text'   => 'text-danger',
            ],
            'never_sold' => [
                'label'  => 'Never Sold',
                'short'  => 'Never Sold',
                'hint'   => 'No Sales History',
                'badge'  => 'badge-purple',
                'border' => 'border-secondary',
                'text'   => 'text-purple',
            ],
        ];
    }

    public function index(Request $request): View|Response|BinaryFileResponse|StreamedResponse
    {
        $user = auth()->user();
        if (! $user) {
            abort(401);
        }
        if (! ReportPermissionRegistry::canAccess($user, 'non-moving-stock', 'view')) {
            abort(403, "Unauthorized access. You do not have permission to view the 'non-moving-stock' report.");
        }

        $canExport = ReportPermissionRegistry::canAccess($user, 'non-moving-stock', 'export');
        $exportType = $request->query('export');
        if ($exportType && ! $canExport) {
            abort(403, "Unauthorized access. You do not have permission to export the 'non-moving-stock' report.");
        }

        $todayIso = now()->format('Y-m-d');
        $asOnDate = $this->parseAsOnDate($request->input('as_on_date'), $todayIso);
        $asOnCarbon = Carbon::parse($asOnDate)->startOfDay();
        $isHistoricalAsOn = $asOnDate < $todayIso;

        $branches = $this->getBranchesForUser();
        $branchId = $this->resolveBranchId($request);
        $brandId = $request->filled('brand_id') ? (int) $request->input('brand_id') : null;
        $supplierId = $request->filled('supplier_id') ? (int) $request->input('supplier_id') : null;
        $categoryValueId = $request->filled('category_value_id') ? (int) $request->input('category_value_id') : null;
        $search = trim((string) $request->input('search', ''));

        $bucketMeta = self::bucketMeta();
        $rawBucket = trim((string) $request->input('bucket', 'all'));
        $selectedBucket = array_key_exists($rawBucket, $bucketMeta) ? $rawBucket : 'all';

        // Default to "Show only items with stock" checked unless explicitly submitted as 0
        $onlyInStock = $request->has('only_in_stock')
            ? $request->boolean('only_in_stock')
            : true;

        $viewMode = $request->input('view') === 'category' ? 'category' : 'detail';
        $allowedSorts = ['days_desc', 'never_sold_first', 'value_desc', 'qty_desc', 'name_asc', 'last_sale_asc'];
        $sortBy = in_array($request->input('sort'), $allowedSorts, true) ? (string) $request->input('sort') : 'days_desc';

        // 1. Base ItemStock query (excluding Service / Non-Inventory items)
        $stockQuery = ItemStock::query()
            ->join('items', 'items.id', '=', 'item_stocks.item_id')
            ->with(['item.brand', 'item.supplier', 'item.categoryValue', 'branch'])
            ->select('item_stocks.*')
            ->where(function ($q): void {
                $q->whereNull('items.product_type')
                    ->orWhereNotIn('items.product_type', ['Service', 'Service Component', 'Service Item', 'Non-Inventory']);
            })
            ->whereRaw("LOWER(COALESCE(items.name, '')) NOT LIKE '%pickup and drop service%'")
            ->when($branchId, fn ($q) => $q->where('item_stocks.branch_id', $branchId))
            ->when($brandId, fn ($q) => $q->where('items.brand_id', $brandId))
            ->when($supplierId, fn ($q) => $q->where('items.supplier_id', $supplierId))
            ->when($categoryValueId, fn ($q) => $q->where('items.category_value_id', $categoryValueId))
            ->when($search !== '', function ($q) use ($search): void {
                $q->where(function ($sq) use ($search): void {
                    $sq->where('items.name', 'like', "%{$search}%")
                        ->orWhere('items.item_code', 'like', "%{$search}%")
                        ->orWhere('items.ean_upc_code', 'like', "%{$search}%");
                });
            });

        if (! $isHistoricalAsOn && $onlyInStock) {
            $stockQuery->where('item_stocks.quantity', '>', 0);
        }

        $stockRows = $stockQuery->orderBy('item_stocks.branch_id')->orderBy('item_stocks.id')->get();

        // 2. Historical As-On-Date rollback via StockLedger if needed
        $afterMap = collect();
        if ($isHistoricalAsOn && $stockRows->isNotEmpty()) {
            $afterMap = StockLedger::query()
                ->whereDate('document_date', '>', $asOnDate)
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                ->groupBy('branch_id', 'item_id')
                ->selectRaw('branch_id, item_id, SUM(qty_in - qty_out) as net_after')
                ->get()
                ->keyBy(fn ($r) => $r->branch_id . '_' . $r->item_id);
        }

        // 3. Last Sale Date per (branch_id, item_id) up to $asOnDate
        $lastSalesMap = collect();
        if ($stockRows->isNotEmpty()) {
            $itemIds = $stockRows->pluck('item_id')->unique()->values()->all();
            $lastSalesMap = DB::table('sales_bill_items as sbi')
                ->join('sales_bills as sb', 'sb.id', '=', 'sbi.sales_bill_id')
                ->whereIn('sbi.item_id', $itemIds)
                ->where(function ($q): void {
                    $q->whereNull('sb.status')
                        ->orWhereNotIn('sb.status', ['Cancelled', 'Draft']);
                })
                ->whereDate('sb.bill_date', '<=', $asOnDate)
                ->when($branchId, fn ($q) => $q->where('sb.branch_id', $branchId))
                ->groupBy('sb.branch_id', 'sbi.item_id')
                ->selectRaw('sb.branch_id, sbi.item_id, MAX(DATE(sb.bill_date)) as last_sale_date')
                ->get()
                ->keyBy(fn ($r) => $r->branch_id . '_' . $r->item_id);
        }

        // 4. Build enriched collection & pre-bucket KPI summaries
        $bucketSummary = [];
        foreach ($bucketMeta as $bKey => $bInfo) {
            $bucketSummary[$bKey] = [
                'key'   => $bKey,
                'label' => $bInfo['label'],
                'short' => $bInfo['short'],
                'hint'  => $bInfo['hint'],
                'badge' => $bInfo['badge'],
                'qty'   => 0.0,
                'value' => 0.0,
                'count' => 0,
            ];
        }

        $overallSummary = ['qty' => 0.0, 'value' => 0.0, 'count' => 0];
        $allPrepared = [];

        foreach ($stockRows as $stock) {
            $item = $stock->item;
            if (! $item) {
                continue;
            }

            $key = $stock->branch_id . '_' . $stock->item_id;
            $qty = (float) $stock->quantity;
            if ($isHistoricalAsOn) {
                $netAfter = isset($afterMap[$key]) ? (float) $afterMap[$key]->net_after : 0.0;
                $qty = round($qty - $netAfter, 3);
            }

            if ($onlyInStock && $qty <= 0) {
                continue;
            }

            // Valuation strictly on Cost Price (A2)
            $costPrice = (float) ($stock->cost_price > 0 ? $stock->cost_price : ($item->cost_price ?? 0));
            $sellPrice = (float) ($stock->sell_price > 0 ? $stock->sell_price : ($item->sell_price ?? 0));
            $mrp = (float) ($stock->mrp > 0 ? $stock->mrp : ($item->mrp ?? 0));
            $stockValue = round($qty * $costPrice, 2);

            $lastSaleRaw = isset($lastSalesMap[$key]) ? $lastSalesMap[$key]->last_sale_date : null;
            $lastSaleDisplay = $lastSaleRaw ? Carbon::parse($lastSaleRaw)->format('d M Y') : null;
            $daysSinceSale = $lastSaleRaw
                ? max(0, (int) Carbon::parse($lastSaleRaw)->startOfDay()->diffInDays($asOnCarbon, false))
                : null;

            $bucketKey = $this->resolveBucketKey($daysSinceSale);

            $overallSummary['qty'] += $qty;
            $overallSummary['value'] += $stockValue;
            $overallSummary['count']++;

            $bucketSummary[$bucketKey]['qty'] += $qty;
            $bucketSummary[$bucketKey]['value'] += $stockValue;
            $bucketSummary[$bucketKey]['count']++;

            $bucketAmounts = array_fill_keys(array_keys($bucketMeta), 0.0);
            $bucketAmounts[$bucketKey] = $stockValue;

            $allPrepared[] = [
                'item_id'           => (int) $item->id,
                'branch_id'         => (int) $stock->branch_id,
                'item_code'         => $item->item_code ?: ($item->ean_upc_code ?: '—'),
                'barcode'           => $item->ean_upc_code ?: '—',
                'item_name'         => $item->name,
                'brand'             => $item->brand?->name ?? '—',
                'category'          => $item->categoryValue?->name ?? 'Uncategorized',
                'supplier'          => $item->supplier?->name ?? '—',
                'branch_name'       => $stock->branch?->name ?? '—',
                'qty'               => $qty,
                'avg_cost'          => round($costPrice, 2),
                'sell_price'        => round($sellPrice, 2),
                'mrp'               => round($mrp, 2),
                'stock_value'       => $stockValue,
                'last_sale_iso'     => $lastSaleRaw,
                'last_sale_display' => $lastSaleDisplay ?: '—',
                'days_since_sale'   => $daysSinceSale,
                'bucket_key'        => $bucketKey,
                'bucket_label'      => $bucketMeta[$bucketKey]['label'],
                'bucket_badge'      => $bucketMeta[$bucketKey]['badge'],
                'bucket_amounts'    => $bucketAmounts,
            ];
        }

        // 5. Filter by selected bucket & sort
        $filtered = collect($allPrepared);
        if ($selectedBucket !== 'all') {
            $filtered = $filtered->where('bucket_key', $selectedBucket)->values();
        }

        $filtered = $this->sortRows($filtered, $sortBy)->values();

        // 6. Compute filtered totals (footer totals across all matching filtered rows)
        $filteredTotals = [
            'count'   => $filtered->count(),
            'qty'     => round((float) $filtered->sum('qty'), 3),
            'value'   => round((float) $filtered->sum('stock_value'), 2),
            'buckets' => [],
        ];
        foreach (array_keys($bucketMeta) as $bKey) {
            $filteredTotals['buckets'][$bKey] = round(
                (float) $filtered->sum(fn (array $r): float => (float) ($r['bucket_amounts'][$bKey] ?? 0)),
                2
            );
        }

        // 7. Category Summary aggregation (respecting all filters including selected bucket)
        $categoryRows = $this->buildCategorySummary($filtered, $bucketMeta, $filteredTotals['value']);

        // 8. Handle Exports (Excel / CSV / PDF Print View)
        if ($exportType === 'excel' || $exportType === 'xlsx') {
            return $this->exportExcel($viewMode, $filtered, $categoryRows, $bucketMeta, $asOnDate);
        }
        if ($exportType === 'csv') {
            return $this->exportCsv($viewMode, $filtered, $categoryRows, $bucketMeta, $asOnDate);
        }
        if ($exportType === 'pdf') {
            $branchTitle = $branchId ? ($branches[$branchId] ?? 'Selected Branch') : 'All Branches';

            return view('reports.non-moving-stock-pdf', compact(
                'viewMode',
                'filtered',
                'categoryRows',
                'bucketMeta',
                'bucketSummary',
                'overallSummary',
                'filteredTotals',
                'asOnDate',
                'branchTitle',
                'selectedBucket',
                'onlyInStock'
            ));
        }

        // 9. Paginate detail rows (or pass full category rows)
        $perPage = in_array($request->integer('per_page'), [15, 25, 50, 100], true)
            ? $request->integer('per_page')
            : self::PER_PAGE;

        $page = max(1, (int) $request->input('page', 1));
        $paginatedRows = new LengthAwarePaginator(
            $filtered->forPage($page, $perPage)->values(),
            $filtered->count(),
            $perPage,
            $page,
            ['path' => $request->url(), 'query' => $request->query()]
        );

        $brands = Brand::orderBy('name')->pluck('name', 'id');
        $suppliers = Supplier::orderBy('name')->pluck('name', 'id');
        $categories = ItemCategoryValue::whereHas('category', fn ($q) => $q->where('name', 'CATEGORY'))
            ->orderBy('name')
            ->pluck('name', 'id');

        return view('reports.non-moving-stock', compact(
            'paginatedRows',
            'categoryRows',
            'bucketMeta',
            'bucketSummary',
            'overallSummary',
            'filteredTotals',
            'branches',
            'brands',
            'suppliers',
            'categories',
            'branchId',
            'brandId',
            'supplierId',
            'categoryValueId',
            'selectedBucket',
            'onlyInStock',
            'search',
            'asOnDate',
            'isHistoricalAsOn',
            'viewMode',
            'sortBy',
            'perPage',
            'canExport'
        ));
    }

    private function parseAsOnDate(?string $raw, string $todayIso): string
    {
        $raw = trim((string) $raw);
        if ($raw === '') {
            return $todayIso;
        }

        try {
            $parsed = Carbon::parse($raw)->format('Y-m-d');
            return $parsed > $todayIso ? $todayIso : $parsed;
        } catch (\Throwable) {
            return $todayIso;
        }
    }

    private function isGlobalAdmin(): bool
    {
        $user = auth()->user();
        if (! $user) {
            return false;
        }

        return $user->email === 'admin@urbanpos.com'
            || $user->branch_id === null
            || $user->hasRole(['Owner', 'Admin', 'Super Admin', 'Administrator']);
    }

    private function getBranchesForUser(): Collection
    {
        $user = auth()->user();
        if (! $this->isGlobalAdmin() && $user && $user->branch_id) {
            return Branch::where('id', $user->branch_id)->pluck('name', 'id');
        }

        return Branch::orderBy('name')->pluck('name', 'id');
    }

    private function resolveBranchId(Request $request): ?int
    {
        $user = auth()->user();
        if (! $this->isGlobalAdmin() && $user && $user->branch_id) {
            return (int) $user->branch_id;
        }

        if ($request->has('branch_id')) {
            $val = $request->input('branch_id');
            if ($val === 'all' || empty($val) || $val === '0') {
                return null;
            }

            return (int) $val;
        }

        $sessionBranch = session('active_branch_id');
        if ($sessionBranch && $sessionBranch !== 'all' && is_numeric($sessionBranch)) {
            return (int) $sessionBranch;
        }

        return null;
    }

    private function resolveBucketKey(?int $daysSinceSale): string
    {
        if ($daysSinceSale === null) {
            return 'never_sold';
        }
        if ($daysSinceSale <= 30) {
            return '0_30';
        }
        if ($daysSinceSale <= 60) {
            return '31_60';
        }
        if ($daysSinceSale <= 90) {
            return '61_90';
        }
        if ($daysSinceSale <= 180) {
            return '91_180';
        }

        return 'gt_180';
    }

    private function sortRows(Collection $rows, string $sortBy): Collection
    {
        return match ($sortBy) {
            'never_sold_first' => $rows->sort(function (array $a, array $b): int {
                $aRank = $a['days_since_sale'] === null ? PHP_INT_MAX : $a['days_since_sale'];
                $bRank = $b['days_since_sale'] === null ? PHP_INT_MAX : $b['days_since_sale'];
                return $bRank <=> $aRank ?: ($b['stock_value'] <=> $a['stock_value']);
            }),
            'value_desc' => $rows->sort(fn (array $a, array $b): int => $b['stock_value'] <=> $a['stock_value']),
            'qty_desc'   => $rows->sort(fn (array $a, array $b): int => $b['qty'] <=> $a['qty']),
            'name_asc'   => $rows->sort(fn (array $a, array $b): int => strcasecmp($a['item_name'], $b['item_name'])),
            'last_sale_asc' => $rows->sort(function (array $a, array $b): int {
                $aDate = $a['last_sale_iso'] ?? '9999-12-31';
                $bDate = $b['last_sale_iso'] ?? '9999-12-31';
                return strcmp($aDate, $bDate) ?: ($b['stock_value'] <=> $a['stock_value']);
            }),
            default => $rows->sort(function (array $a, array $b): int {
                // Default: numeric days high->low first, then Never Sold rows sorted by stock value desc
                $aNever = $a['days_since_sale'] === null ? 1 : 0;
                $bNever = $b['days_since_sale'] === null ? 1 : 0;
                if ($aNever !== $bNever) {
                    return $aNever <=> $bNever;
                }
                if ($aNever === 0 && $a['days_since_sale'] !== $b['days_since_sale']) {
                    return $b['days_since_sale'] <=> $a['days_since_sale'];
                }
                return $b['stock_value'] <=> $a['stock_value'];
            }),
        };
    }

    /**
     * @param  array<string, array<string, string>>  $bucketMeta
     * @return Collection<int, array<string, mixed>>
     */
    private function buildCategorySummary(Collection $filtered, array $bucketMeta, float $grandTotalValue): Collection
    {
        return $filtered->groupBy('category')->map(function (Collection $group, string $catName) use ($bucketMeta, $grandTotalValue): array {
            $value = round((float) $group->sum('stock_value'), 2);
            $buckets = [];
            foreach (array_keys($bucketMeta) as $bKey) {
                $buckets[$bKey] = round((float) $group->sum(fn (array $r): float => (float) ($r['bucket_amounts'][$bKey] ?? 0)), 2);
            }

            return [
                'category'       => $catName,
                'item_count'     => $group->count(),
                'qty'            => round((float) $group->sum('qty'), 3),
                'stock_value'    => $value,
                'bucket_amounts' => $buckets,
                'share_pct'      => $grandTotalValue > 0 ? round(($value / $grandTotalValue) * 100, 1) : 0.0,
            ];
        })->sortByDesc('stock_value')->values();
    }

    /**
     * @return array{0: array<int, string>, 1: array<int, array<int, mixed>>}
     */
    private function buildExportDataset(
        string $viewMode,
        Collection $filtered,
        Collection $categoryRows,
        array $bucketMeta
    ): array {
        if ($viewMode === 'category') {
            $headings = [
                '#',
                'Category',
                'Item Rows',
                'Stock Qty',
                'Stock Value (INR)',
                '0-30 Days (INR)',
                '31-60 Days (INR)',
                '61-90 Days (INR)',
                '91-180 Days (INR)',
                '> 180 Days (INR)',
                'Never Sold (INR)',
                'Share %',
            ];
            $rows = [];
            foreach ($categoryRows as $idx => $cat) {
                $rows[] = [
                    $idx + 1,
                    $cat['category'],
                    $cat['item_count'],
                    $cat['qty'],
                    $cat['stock_value'],
                    $cat['bucket_amounts']['0_30'],
                    $cat['bucket_amounts']['31_60'],
                    $cat['bucket_amounts']['61_90'],
                    $cat['bucket_amounts']['91_180'],
                    $cat['bucket_amounts']['gt_180'],
                    $cat['bucket_amounts']['never_sold'],
                    $cat['share_pct'] . '%',
                ];
            }

            return [$headings, $rows];
        }

        $headings = [
            '#',
            'Item Code',
            'Item Name',
            'Brand',
            'Category',
            'Supplier',
            'Store / Branch',
            'Current Stock Qty',
            'Avg. Cost (INR)',
            'Stock Value (INR)',
            'Last Sale Date',
            'Days Since Sale',
            'Bucket',
            '0-30 Days (INR)',
            '31-60 Days (INR)',
            '61-90 Days (INR)',
            '91-180 Days (INR)',
            '> 180 Days (INR)',
            'Never Sold (INR)',
        ];
        $rows = [];
        foreach ($filtered as $idx => $row) {
            $rows[] = [
                $idx + 1,
                $row['item_code'],
                $row['item_name'],
                $row['brand'],
                $row['category'],
                $row['supplier'],
                $row['branch_name'],
                $row['qty'],
                $row['avg_cost'],
                $row['stock_value'],
                $row['last_sale_display'],
                $row['days_since_sale'] !== null ? ($row['days_since_sale'] . ' days') : 'Never Sold',
                $row['bucket_label'],
                $row['bucket_amounts']['0_30'],
                $row['bucket_amounts']['31_60'],
                $row['bucket_amounts']['61_90'],
                $row['bucket_amounts']['91_180'],
                $row['bucket_amounts']['gt_180'],
                $row['bucket_amounts']['never_sold'],
            ];
        }

        return [$headings, $rows];
    }

    private function exportExcel(
        string $viewMode,
        Collection $filtered,
        Collection $categoryRows,
        array $bucketMeta,
        string $asOnDate
    ): BinaryFileResponse {
        [$headings, $rows] = $this->buildExportDataset($viewMode, $filtered, $categoryRows, $bucketMeta);
        $suffix = $viewMode === 'category' ? 'category-summary' : 'detail';
        $filename = "non-moving-stock-{$suffix}-{$asOnDate}.xlsx";

        return Excel::download(new GenericReportExport($rows, $headings), $filename);
    }

    private function exportCsv(
        string $viewMode,
        Collection $filtered,
        Collection $categoryRows,
        array $bucketMeta,
        string $asOnDate
    ): StreamedResponse {
        [$headings, $rows] = $this->buildExportDataset($viewMode, $filtered, $categoryRows, $bucketMeta);
        $suffix = $viewMode === 'category' ? 'category-summary' : 'detail';
        $filename = "non-moving-stock-{$suffix}-{$asOnDate}.csv";

        return response()->streamDownload(function () use ($headings, $rows): void {
            $handle = fopen('php://output', 'w');
            fwrite($handle, "\xEF\xBB\xBF");
            fputcsv($handle, $headings);
            foreach ($rows as $line) {
                fputcsv($handle, $line);
            }
            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }
}
