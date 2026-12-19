@extends('adminlte::page')

@section('title', 'Non-Moving Stock Report')

@section('content_header')
    <div class="d-flex flex-wrap justify-content-between align-items-center">
        <div>
            <h1 class="m-0"><i class="fas fa-hourglass-half text-primary mr-2"></i> Non-Moving Stock Report</h1>
            <small class="text-muted">Identify products not sold for a number of days (based on last sale date &amp; cost price valuation)</small>
        </div>
        <div class="d-flex flex-wrap align-items-center mt-2 mt-md-0" style="gap: 6px;">
            <button type="button" class="btn btn-sm btn-outline-info" data-toggle="modal" data-target="#howItWorksModal">
                <i class="fas fa-info-circle mr-1"></i> How it works?
            </button>
            @if ($canExport)
                <a href="{{ request()->fullUrlWithQuery(['export' => 'excel', 'page' => null]) }}" class="btn btn-sm btn-success font-weight-bold shadow-sm">
                    <i class="fas fa-file-excel mr-1"></i> Export Excel
                </a>
                <a href="{{ request()->fullUrlWithQuery(['export' => 'pdf', 'page' => null]) }}" target="_blank" class="btn btn-sm btn-outline-danger font-weight-bold">
                    <i class="fas fa-file-pdf mr-1"></i> Export PDF
                </a>
                <a href="{{ request()->fullUrlWithQuery(['export' => 'csv', 'page' => null]) }}" class="btn btn-sm btn-outline-success">
                    <i class="fas fa-file-csv mr-1"></i> CSV
                </a>
            @endif
            <button type="button" onclick="window.print()" class="btn btn-sm btn-outline-secondary">
                <i class="fas fa-print mr-1"></i> Print
            </button>
        </div>
    </div>
@stop

@section('content')
    <div class="card card-primary card-outline">
        <div class="card-header py-2 d-flex justify-content-between align-items-center">
            <h3 class="card-title font-weight-bold text-muted small mb-0">
                <i class="fas fa-filter mr-1"></i> Filters &amp; Aging Summary
            </h3>
            <div class="card-tools d-flex align-items-center ml-auto">
                @if ($viewMode === 'detail')
                    <x-table-column-customizer table-key="reports.non-moving-stock" table-id="non-moving-stock-table" button-class="btn btn-sm btn-light border text-secondary" />
                @else
                    <x-table-column-customizer table-key="reports.non-moving-stock-category" table-id="non-moving-category-table" button-class="btn btn-sm btn-light border text-secondary" />
                @endif
            </div>
        </div>

        <div class="card-body">
            {{-- Filter Bar (POS base form-control-sm style) --}}
            <form method="GET" action="{{ route('reports.non-moving-stock') }}" id="nonMovingFilterForm" class="mb-3 no-print">
                <input type="hidden" name="view" value="{{ $viewMode }}">
                <input type="hidden" name="only_in_stock" value="0">

                <div class="row align-items-end">
                    <div class="col-md-2 col-sm-6 mb-2">
                        <label class="small font-weight-bold mb-1">As On Date</label>
                        <input type="date" name="as_on_date" value="{{ $asOnDate }}" max="{{ date('Y-m-d') }}" class="form-control form-control-sm">
                    </div>

                    <div class="col-md-2 col-sm-6 mb-2">
                        <label class="small font-weight-bold mb-1">Branch</label>
                        <select name="branch_id" class="form-control form-control-sm" {{ count($branches) <= 1 ? 'readonly style=pointer-events:none;background:#f4f6f9;' : '' }}>
                            @if (count($branches) > 1)
                                <option value="all" @selected(! $branchId)>All Locations</option>
                            @endif
                            @foreach ($branches as $bId => $bName)
                                <option value="{{ $bId }}" @selected((string) $branchId === (string) $bId)>{{ $bName }}</option>
                            @endforeach
                        </select>
                    </div>

                    <div class="col-md-2 col-sm-6 mb-2">
                        <label class="small font-weight-bold mb-1">Category</label>
                        <select name="category_value_id" class="form-control form-control-sm">
                            <option value="">All Categories</option>
                            @foreach ($categories as $cId => $cName)
                                <option value="{{ $cId }}" @selected((string) $categoryValueId === (string) $cId)>{{ $cName }}</option>
                            @endforeach
                        </select>
                    </div>

                    <div class="col-md-2 col-sm-6 mb-2">
                        <label class="small font-weight-bold mb-1">Brand</label>
                        <select name="brand_id" class="form-control form-control-sm">
                            <option value="">All Brands</option>
                            @foreach ($brands as $bId => $bName)
                                <option value="{{ $bId }}" @selected((string) $brandId === (string) $bId)>{{ $bName }}</option>
                            @endforeach
                        </select>
                    </div>

                    <div class="col-md-2 col-sm-6 mb-2">
                        <label class="small font-weight-bold mb-1">Supplier</label>
                        <select name="supplier_id" class="form-control form-control-sm">
                            <option value="">All Suppliers</option>
                            @foreach ($suppliers as $sId => $sName)
                                <option value="{{ $sId }}" @selected((string) $supplierId === (string) $sId)>{{ $sName }}</option>
                            @endforeach
                        </select>
                    </div>

                    <div class="col-md-2 col-sm-6 mb-2">
                        <label class="small font-weight-bold mb-1">Non-Selling Days</label>
                        <select name="bucket" id="bucketFilterSelect" class="form-control form-control-sm">
                            <option value="all" @selected($selectedBucket === 'all')>All Buckets</option>
                            @foreach ($bucketMeta as $bKey => $bInfo)
                                <option value="{{ $bKey }}" @selected($selectedBucket === $bKey)>{{ $bInfo['label'] }} ({{ $bInfo['hint'] }})</option>
                            @endforeach
                        </select>
                    </div>

                    <div class="col-md-4 col-sm-12 mb-2">
                        <label class="small font-weight-bold mb-1">Search Item</label>
                        <input type="text" name="search" value="{{ $search }}" class="form-control form-control-sm" placeholder="Search by item name / item code / barcode...">
                    </div>

                    <div class="col-md-2 col-sm-6 mb-2">
                        <label class="small font-weight-bold mb-1">Sort By</label>
                        <select name="sort" class="form-control form-control-sm" onchange="this.form.submit();">
                            <option value="days_desc" @selected($sortBy === 'days_desc')>Days Since Last Sale (High to Low)</option>
                            <option value="never_sold_first" @selected($sortBy === 'never_sold_first')>Never Sold First</option>
                            <option value="value_desc" @selected($sortBy === 'value_desc')>Stock Value (High to Low)</option>
                            <option value="qty_desc" @selected($sortBy === 'qty_desc')>Stock Qty (High to Low)</option>
                            <option value="last_sale_asc" @selected($sortBy === 'last_sale_asc')>Oldest Last Sale Date</option>
                            <option value="name_asc" @selected($sortBy === 'name_asc')>Item Name (A–Z)</option>
                        </select>
                    </div>

                    <div class="col-md-3 col-sm-6 mb-2">
                        <div class="custom-control custom-checkbox mt-2">
                            <input type="checkbox" class="custom-control-input" id="onlyInStockCheck" name="only_in_stock" value="1" @checked($onlyInStock) onchange="this.form.submit();">
                            <label class="custom-control-label small font-weight-bold" for="onlyInStockCheck">Show only items with stock (&gt; 0)</label>
                        </div>
                    </div>

                    <div class="col-md-3 col-sm-12 mb-2 d-flex">
                        <button type="submit" class="btn btn-primary btn-sm mr-1 flex-fill">
                            <i class="fas fa-filter mr-1"></i> Apply
                        </button>
                        <a href="{{ route('reports.non-moving-stock') }}" class="btn btn-outline-secondary btn-sm">
                            <i class="fas fa-undo mr-1"></i> Reset
                        </a>
                    </div>
                </div>
            </form>

            @if ($isHistoricalAsOn)
                <div class="alert alert-info py-2 px-3 small mb-3">
                    <i class="fas fa-history mr-1"></i>
                    Showing historical stock aging as of <strong>{{ \Carbon\Carbon::parse($asOnDate)->format('d M Y') }}</strong> (read-only rollback via Stock Ledger &amp; bills on or before this date).
                </div>
            @endif

            {{-- Total Stock + 6 Non-Selling Aging Summary Cards --}}
            <div class="row mb-3">
                <div class="col-lg-3 col-md-4 mb-2">
                    <a href="{{ request()->fullUrlWithQuery(['bucket' => 'all', 'page' => null]) }}"
                       class="card mb-0 h-100 text-decoration-none nm-bucket-card {{ $selectedBucket === 'all' ? 'nm-bucket-active border-primary' : 'border' }}">
                        <div class="card-body py-2 px-3 d-flex align-items-center justify-content-between">
                            <div>
                                <div class="text-xs font-weight-bold text-uppercase text-muted">Total Stock ({{ number_format($overallSummary['count']) }} SKUs)</div>
                                <div class="font-weight-bold text-primary" style="font-size: 1.15rem;">
                                    ₹ {{ number_format($overallSummary['value'], 2) }}
                                </div>
                                <div class="small text-muted">Qty: <strong>{{ number_format($overallSummary['qty']) }}</strong></div>
                            </div>
                            <i class="fas fa-cubes fa-2x text-primary opacity-50"></i>
                        </div>
                    </a>
                </div>

                <div class="col-lg-9 col-md-8">
                    <div class="row">
                        @foreach ($bucketSummary as $bKey => $bCard)
                            <div class="col-xl-2 col-md-4 col-6 mb-2">
                                <a href="{{ request()->fullUrlWithQuery(['bucket' => ($selectedBucket === $bKey ? 'all' : $bKey), 'page' => null]) }}"
                                   class="card mb-0 h-100 text-decoration-none nm-bucket-card {{ $selectedBucket === $bKey ? 'nm-bucket-active border-dark' : 'border' }}"
                                   title="Click to filter: {{ $bCard['label'] }}">
                                    <div class="card-body py-2 px-2">
                                        <div class="d-flex justify-content-between align-items-center mb-1">
                                            <span class="badge {{ $bCard['badge'] }}">{{ $bCard['label'] }}</span>
                                            <small class="text-muted font-weight-bold">{{ $bCard['count'] }}</small>
                                        </div>
                                        <div class="small text-dark">Qty: <strong>{{ number_format($bCard['qty']) }}</strong></div>
                                        <div class="font-weight-bold text-dark" style="font-size: 0.85rem;">₹ {{ number_format($bCard['value'], 0) }}</div>
                                    </div>
                                </a>
                            </div>
                        @endforeach
                    </div>
                </div>
            </div>

            {{-- View Mode Tabs + Filtered Counter --}}
            <div class="d-flex flex-wrap justify-content-between align-items-center mb-2 pb-2 border-bottom no-print">
                <div class="btn-group btn-group-sm">
                    <a href="{{ request()->fullUrlWithQuery(['view' => 'detail', 'page' => null]) }}"
                       class="btn {{ $viewMode === 'detail' ? 'btn-primary' : 'btn-outline-secondary' }}">
                        <i class="fas fa-list mr-1"></i> Item-wise Detail ({{ number_format($filteredTotals['count']) }})
                    </a>
                    <a href="{{ request()->fullUrlWithQuery(['view' => 'category', 'page' => null]) }}"
                       class="btn {{ $viewMode === 'category' ? 'btn-primary' : 'btn-outline-secondary' }}">
                        <i class="fas fa-chart-bar mr-1"></i> Summary by Category ({{ $categoryRows->count() }})
                    </a>
                </div>

                @if ($viewMode === 'detail')
                    <form method="GET" action="{{ route('reports.non-moving-stock') }}" class="form-inline mt-2 mt-sm-0">
                        @foreach (request()->except(['per_page', 'page']) as $qKey => $qVal)
                            @if (! is_array($qVal))
                                <input type="hidden" name="{{ $qKey }}" value="{{ $qVal }}">
                            @endif
                        @endforeach
                        <label class="small text-muted mr-1">Rows:</label>
                        <select name="per_page" class="form-control form-control-sm" onchange="this.form.submit();">
                            @foreach ([15, 25, 50, 100] as $opt)
                                <option value="{{ $opt }}" @selected($perPage === $opt)>{{ $opt }}</option>
                            @endforeach
                        </select>
                    </form>
                @endif
            </div>

            {{-- Main Report Table --}}
            @if ($viewMode === 'category')
                <div class="table-responsive">
                    <table id="non-moving-category-table" class="table table-sm table-striped table-hover mb-0">
                        <thead class="bg-light">
                            <tr>
                                <th>#</th>
                                <th>Category</th>
                                <th class="text-right">Item Rows</th>
                                <th class="text-right">Total Qty</th>
                                <th class="text-right">Total Stock Value (₹)</th>
                                <th class="text-right">0–30 Days (₹)</th>
                                <th class="text-right">31–60 Days (₹)</th>
                                <th class="text-right">61–90 Days (₹)</th>
                                <th class="text-right">91–180 Days (₹)</th>
                                <th class="text-right">&gt; 180 Days (₹)</th>
                                <th class="text-right">Never Sold (₹)</th>
                                <th class="text-right">% Share</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($categoryRows as $cat)
                                <tr>
                                    <td class="text-muted">{{ $loop->iteration }}</td>
                                    <td class="font-weight-bold">{{ $cat['category'] }}</td>
                                    <td class="text-right">{{ number_format($cat['item_count']) }}</td>
                                    <td class="text-right font-weight-bold">{{ number_format($cat['qty']) }}</td>
                                    <td class="text-right font-weight-bold text-primary">₹ {{ number_format($cat['stock_value'], 2) }}</td>
                                    @foreach (array_keys($bucketMeta) as $bKey)
                                        @php $bVal = (float) ($cat['bucket_amounts'][$bKey] ?? 0); @endphp
                                        <td class="text-right">
                                            @if ($bVal > 0)
                                                {{ number_format($bVal, 2) }}
                                            @else
                                                <span class="text-muted">—</span>
                                            @endif
                                        </td>
                                    @endforeach
                                    <td class="text-right"><span class="badge badge-light border">{{ number_format($cat['share_pct'], 1) }}%</span></td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="12" class="text-center text-muted py-4">No stock rows matched the selected filters.</td>
                                </tr>
                            @endforelse
                        </tbody>
                        @if ($categoryRows->isNotEmpty())
                            <tfoot>
                                <tr class="font-weight-bold bg-light">
                                    <td colspan="2" class="text-right">Total ({{ number_format($filteredTotals['count']) }} items):</td>
                                    <td class="text-right">{{ number_format($filteredTotals['count']) }}</td>
                                    <td class="text-right">{{ number_format($filteredTotals['qty']) }}</td>
                                    <td class="text-right text-primary">₹ {{ number_format($filteredTotals['value'], 2) }}</td>
                                    @foreach (array_keys($bucketMeta) as $bKey)
                                        <td class="text-right">₹ {{ number_format($filteredTotals['buckets'][$bKey] ?? 0, 2) }}</td>
                                    @endforeach
                                    <td class="text-right">100.0%</td>
                                </tr>
                            </tfoot>
                        @endif
                    </table>
                </div>
            @else
                <div class="table-responsive">
                    <table id="non-moving-stock-table" class="table table-sm table-striped table-hover mb-0">
                        <thead class="bg-light">
                            <tr>
                                <th>#</th>
                                <th>Item Code</th>
                                <th>Item Name</th>
                                <th>Brand</th>
                                <th>Category</th>
                                <th>Store / Branch</th>
                                <th class="text-right">Current Stock Qty</th>
                                <th class="text-right">Avg. Cost (₹)</th>
                                <th class="text-right">Stock Value (₹)</th>
                                <th>Last Sale Date</th>
                                <th class="text-center">Days Since Sale</th>
                                <th class="text-right">0–30 (₹)</th>
                                <th class="text-right">31–60 (₹)</th>
                                <th class="text-right">61–90 (₹)</th>
                                <th class="text-right">91–180 (₹)</th>
                                <th class="text-right">&gt; 180 (₹)</th>
                                <th class="text-right">Never Sold (₹)</th>
                                <th class="text-center no-print">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($paginatedRows as $row)
                                <tr>
                                    <td class="text-muted small">{{ ($paginatedRows->firstItem() ?? 1) + $loop->index }}</td>
                                    <td><code>{{ $row['item_code'] }}</code></td>
                                    <td class="font-weight-bold">{{ $row['item_name'] }}</td>
                                    <td class="small">{{ $row['brand'] }}</td>
                                    <td class="small">{{ $row['category'] }}</td>
                                    <td class="small font-weight-bold">{{ $row['branch_name'] }}</td>
                                    <td class="text-right font-weight-bold {{ $row['qty'] > 0 ? 'text-dark' : 'text-danger' }}">{{ number_format($row['qty']) }}</td>
                                    <td class="text-right">{{ number_format($row['avg_cost'], 2) }}</td>
                                    <td class="text-right font-weight-bold">₹ {{ number_format($row['stock_value'], 2) }}</td>
                                    <td class="small text-nowrap">{{ $row['last_sale_display'] }}</td>
                                    <td class="text-center text-nowrap">
                                        @if ($row['days_since_sale'] !== null)
                                            <span class="badge {{ $row['bucket_badge'] }} px-2 py-1">{{ $row['days_since_sale'] }} days</span>
                                        @else
                                            <span class="badge badge-purple px-2 py-1">Never Sold</span>
                                        @endif
                                    </td>
                                    @foreach (array_keys($bucketMeta) as $bKey)
                                        @php $cellVal = (float) ($row['bucket_amounts'][$bKey] ?? 0); @endphp
                                        <td class="text-right text-nowrap">
                                            @if ($cellVal > 0)
                                                <span class="badge {{ $bucketMeta[$bKey]['badge'] }} font-weight-bold">{{ number_format($cellVal, 2) }}</span>
                                            @else
                                                <span class="text-muted">—</span>
                                            @endif
                                        </td>
                                    @endforeach
                                    <td class="text-center no-print">
                                        <button type="button"
                                                class="btn btn-xs btn-outline-secondary nm-detail-btn"
                                                data-toggle="modal"
                                                data-target="#itemDetailModal"
                                                data-item='@json($row)'
                                                title="View item &amp; supplier details">
                                            <i class="fas fa-ellipsis-h"></i>
                                        </button>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="18" class="text-center text-muted py-4">
                                        <i class="fas fa-boxes fa-2x mb-2 d-block"></i>
                                        No non-moving stock records matched the selected filters.
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                        @if ($paginatedRows->isNotEmpty())
                            <tfoot>
                                <tr class="font-weight-bold bg-light">
                                    <td colspan="6" class="text-right">Total ({{ number_format($filteredTotals['count']) }} items):</td>
                                    <td class="text-right">{{ number_format($filteredTotals['qty']) }}</td>
                                    <td class="text-right">—</td>
                                    <td class="text-right text-primary">₹ {{ number_format($filteredTotals['value'], 2) }}</td>
                                    <td colspan="2"></td>
                                    @foreach (array_keys($bucketMeta) as $bKey)
                                        <td class="text-right">₹ {{ number_format($filteredTotals['buckets'][$bKey] ?? 0, 2) }}</td>
                                    @endforeach
                                    <td class="no-print"></td>
                                </tr>
                            </tfoot>
                        @endif
                    </table>
                </div>

                @if ($paginatedRows->hasPages() || $paginatedRows->total() > 0)
                    <div class="d-flex justify-content-between align-items-center flex-wrap mt-3 no-print">
                        <div class="small text-muted">
                            Showing {{ $paginatedRows->firstItem() }} to {{ $paginatedRows->lastItem() }} of {{ number_format($paginatedRows->total()) }} items
                        </div>
                        <div>{{ $paginatedRows->links() }}</div>
                    </div>
                @endif
            @endif

            {{-- Legend Strip --}}
            <div class="border-top mt-3 pt-2 small text-muted d-flex flex-wrap align-items-center" style="gap: 12px;">
                <strong class="text-dark">Non-Selling Category (Days Since Last Sale):</strong>
                @foreach ($bucketMeta as $bInfo)
                    <span>
                        <span class="badge {{ $bInfo['badge'] }}">{{ $bInfo['label'] }}</span>
                        ({{ $bInfo['hint'] }})
                    </span>
                @endforeach
            </div>
        </div>
    </div>

    {{-- How It Works Modal --}}
    <div class="modal fade" id="howItWorksModal" tabindex="-1" role="dialog" aria-hidden="true">
        <div class="modal-dialog modal-lg" role="document">
            <div class="modal-content">
                <div class="modal-header py-2 bg-light">
                    <h5 class="modal-title font-weight-bold"><i class="fas fa-info-circle text-info mr-1"></i> How Non-Moving Stock Report Works</h5>
                    <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span>&times;</span></button>
                </div>
                <div class="modal-body small">
                    <ul class="mb-2 pl-3">
                        <li><strong>Days Since Last Sale:</strong> Calculated per branch &times; item from the latest non-cancelled, posted POS sales bill date up to the selected <strong>As On Date</strong>.</li>
                        <li><strong>Never Sold:</strong> Items that currently hold stock in a branch but have zero sales bills recorded in that branch up to the selected date.</li>
                        <li><strong>Stock Valuation:</strong> Uses Cost Price (<code>item_stocks.cost_price</code>, falling back to <code>items.cost_price</code>) &times; Stock Qty. Service / Non-Inventory items are excluded.</li>
                        <li><strong>Historical As On Date:</strong> If a past date is selected, stock quantity is rolled back read-only using <code>stock_ledger</code> movements after that date.</li>
                    </ul>
                    <div class="d-flex flex-wrap" style="gap: 8px;">
                        @foreach ($bucketMeta as $bInfo)
                            <span class="badge {{ $bInfo['badge'] }} p-2">{{ $bInfo['label'] }} &mdash; {{ $bInfo['hint'] }}</span>
                        @endforeach
                    </div>
                </div>
            </div>
        </div>
    </div>

    {{-- Item Detail Modal (...) --}}
    <div class="modal fade" id="itemDetailModal" tabindex="-1" role="dialog" aria-hidden="true">
        <div class="modal-dialog" role="document">
            <div class="modal-content">
                <div class="modal-header py-2 bg-light">
                    <h5 class="modal-title font-weight-bold" id="nmModalTitle">Item Details</h5>
                    <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span>&times;</span></button>
                </div>
                <div class="modal-body p-0">
                    <table class="table table-sm mb-0">
                        <tbody>
                            <tr><th class="w-40 bg-light pl-3">Item Code</th><td id="nmCode">—</td></tr>
                            <tr><th class="bg-light pl-3">Barcode (EAN/UPC)</th><td id="nmBarcode">—</td></tr>
                            <tr><th class="bg-light pl-3">Store / Branch</th><td id="nmBranch">—</td></tr>
                            <tr><th class="bg-light pl-3">Brand</th><td id="nmBrand">—</td></tr>
                            <tr><th class="bg-light pl-3">Category</th><td id="nmCategory">—</td></tr>
                            <tr><th class="bg-light pl-3">Supplier</th><td id="nmSupplier">—</td></tr>
                            <tr><th class="bg-light pl-3">Stock Qty</th><td id="nmQty">—</td></tr>
                            <tr><th class="bg-light pl-3">Avg. Cost / Sell / MRP</th><td id="nmPrices">—</td></tr>
                            <tr><th class="bg-light pl-3">Stock Value (Cost)</th><td class="font-weight-bold text-primary" id="nmValue">—</td></tr>
                            <tr><th class="bg-light pl-3">Last Sale Date</th><td id="nmLastSale">—</td></tr>
                            <tr><th class="bg-light pl-3">Aging Status</th><td id="nmBucket">—</td></tr>
                        </tbody>
                    </table>
                </div>
                <div class="modal-footer py-2">
                    <a href="#" id="nmSmart360Link" class="btn btn-sm btn-warning font-weight-bold">
                        <i class="fas fa-bolt mr-1"></i> Open in Smart Item 360°
                    </a>
                    <button type="button" class="btn btn-sm btn-secondary" data-dismiss="modal">Close</button>
                </div>
            </div>
        </div>
    </div>
@stop

@push('css')
<style>
    .badge-orange {
        background-color: #fd7e14;
        color: #fff;
    }
    .badge-purple {
        background-color: #6f42c1;
        color: #fff;
    }
    .text-orange { color: #d9480f; }
    .text-purple { color: #6f42c1; }
    .nm-bucket-card {
        transition: box-shadow .15s ease, transform .15s ease;
    }
    .nm-bucket-card:hover {
        box-shadow: 0 .2rem .5rem rgba(0,0,0,.1);
        transform: translateY(-1px);
    }
    .nm-bucket-active {
        box-shadow: 0 0 0 2px rgba(0, 123, 255, .35);
    }
    @media print {
        .no-print, .main-sidebar, .main-header, .card-tools { display: none !important; }
        .content-wrapper { margin-left: 0 !important; }
    }
</style>
@endpush

@push('js')
<script>
    $(function () {
        var smart360Base = @json(route('reports.smart-analytics'));
        $('.nm-detail-btn').on('click', function () {
            var row = $(this).data('item');
            if (!row) return;
            $('#nmModalTitle').text(row.item_name || 'Item Details');
            $('#nmCode').text(row.item_code || '—');
            $('#nmBarcode').text(row.barcode || '—');
            $('#nmBranch').text(row.branch_name || '—');
            $('#nmBrand').text(row.brand || '—');
            $('#nmCategory').text(row.category || '—');
            $('#nmSupplier').text(row.supplier || '—');
            $('#nmQty').text(Number(row.qty || 0).toLocaleString('en-IN'));
            $('#nmPrices').text('₹' + Number(row.avg_cost || 0).toFixed(2) + ' / ₹' + Number(row.sell_price || 0).toFixed(2) + ' / ₹' + Number(row.mrp || 0).toFixed(2));
            $('#nmValue').text('₹ ' + Number(row.stock_value || 0).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 }));
            $('#nmLastSale').text(row.last_sale_display || 'Never Sold');
            $('#nmBucket').text((row.days_since_sale !== null ? row.days_since_sale + ' days — ' : '') + (row.bucket_label || ''));
            $('#nmSmart360Link').attr('href', smart360Base + '?item_id=' + encodeURIComponent(row.item_id) + '&branch_id=' + encodeURIComponent(row.branch_id));
        });
    });
</script>
@endpush
