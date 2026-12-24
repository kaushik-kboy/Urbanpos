@extends('adminlte::page')

@section('title', 'Purchase Margin Analysis Report')

@push('css')
<style>
    @media print {
        .no-print, .main-sidebar, .main-header, .content-header { display: none !important; }
        .content-wrapper { margin-left: 0 !important; padding: 0 !important; }
        .card { border: none !important; box-shadow: none !important; }
    }
    .pm-latest-col {
        background-color: #fff7ed !important;
    }
    .pm-cell-link {
        text-decoration: none !important;
        display: block;
    }
    .pm-cell-link:hover {
        opacity: 0.85;
    }
</style>
@endpush

@section('content_header')
    <div class="d-flex justify-content-between align-items-center">
        <div>
            <h1 class="m-0">Purchase Margin Analysis Report</h1>
            <small class="text-muted">Last 6 purchases per item &bull; Each margin is compared with the one to its right</small>
        </div>
        <a href="{{ route('reports.index', ['group' => 'purchase']) }}" class="btn btn-sm btn-outline-secondary no-print">
            <i class="fas fa-arrow-left mr-1"></i> All Purchase Reports
        </a>
    </div>
@stop

@section('content')
    {{-- Filter Panel (Existing UrbanPOS Reports UI) --}}
    <div class="card card-outline card-success mb-3 no-print">
        <div class="card-header"><h3 class="card-title"><i class="fas fa-filter mr-1"></i> Filters</h3></div>
        <div class="card-body">
            <form method="GET" action="{{ route('reports.purchase-margin-analysis') }}" id="filterForm">
                <div class="row">
                    <div class="col-md-2">
                        <div class="form-group mb-1">
                            <label class="small font-weight-bold">As of Date</label>
                            <input type="date" name="as_of_date" class="form-control form-control-sm" value="{{ $asOfDate }}">
                        </div>
                    </div>
                    <div class="col-md-2">
                        <div class="form-group mb-1">
                            <label class="small font-weight-bold">Branch</label>
                            <select name="branch_id" class="form-control form-control-sm" {{ count($branches) <= 1 ? 'readonly style=pointer-events:none;background:#f4f6f9;' : '' }}>
                                @if(count($branches) > 1)
                                    <option value="all" {{ (!$branchId || $branchId === 'all') ? 'selected' : '' }}>All Branches</option>
                                @endif
                                @foreach ($branches as $id => $name)
                                    <option value="{{ $id }}" {{ (string)$branchId === (string)$id ? 'selected' : '' }}>{{ $name }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                    <div class="col-md-2">
                        <div class="form-group mb-1">
                            <label class="small font-weight-bold">Supplier</label>
                            <select name="supplier_id" class="form-control form-control-sm">
                                <option value="">All Suppliers</option>
                                @foreach ($suppliers as $id => $name)
                                    <option value="{{ $id }}" {{ (string)$supplierId === (string)$id ? 'selected' : '' }}>{{ $name }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                    <div class="col-md-2">
                        <div class="form-group mb-1">
                            <label class="small font-weight-bold">Brand</label>
                            <select name="brand_id" class="form-control form-control-sm">
                                <option value="">All Brands</option>
                                @foreach ($brands as $id => $name)
                                    <option value="{{ $id }}" {{ (string)$brandId === (string)$id ? 'selected' : '' }}>{{ $name }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                    <div class="col-md-2">
                        <div class="form-group mb-1">
                            <label class="small font-weight-bold">Category</label>
                            <select name="category_value_id" class="form-control form-control-sm">
                                <option value="">All Categories</option>
                                @foreach ($categories as $id => $name)
                                    <option value="{{ $id }}" {{ (string)$categoryValueId === (string)$id ? 'selected' : '' }}>{{ $name }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                    <div class="col-md-2">
                        <div class="form-group mb-1">
                            <label class="small font-weight-bold">Latest Trend</label>
                            <select name="trend" class="form-control form-control-sm">
                                <option value="all" {{ $trendFilter === 'all' ? 'selected' : '' }}>All Items</option>
                                <option value="dropped" {{ $trendFilter === 'dropped' ? 'selected' : '' }}>Margin Dropped (↓)</option>
                                <option value="increased" {{ $trendFilter === 'increased' ? 'selected' : '' }}>Margin Increased (↑)</option>
                            </select>
                        </div>
                    </div>
                </div>
                <div class="row mt-2">
                    <div class="col-md-4">
                        <input type="text" name="search" class="form-control form-control-sm" placeholder="Search item code or name…" value="{{ $search }}">
                    </div>
                    <div class="col-md-2">
                        <select name="per_page" class="form-control form-control-sm" onchange="this.form.submit()">
                            <option value="25" {{ $perPage == 25 ? 'selected' : '' }}>25 per page</option>
                            <option value="50" {{ $perPage == 50 ? 'selected' : '' }}>50 per page</option>
                            <option value="100" {{ $perPage == 100 ? 'selected' : '' }}>100 per page</option>
                        </select>
                    </div>
                    <div class="col-md-6 text-right">
                        <button type="submit" class="btn btn-sm btn-primary"><i class="fas fa-search mr-1"></i> Apply</button>
                        <a href="{{ route('reports.purchase-margin-analysis') }}" class="btn btn-sm btn-outline-secondary">Clear</a>
                        <button type="submit" name="export" value="excel" class="btn btn-sm btn-success ml-2 font-weight-bold shadow-sm">
                            <i class="fas fa-file-excel mr-1"></i> Excel
                        </button>
                        <button type="button" class="btn btn-sm btn-outline-primary ml-1 font-weight-bold" onclick="window.print()">
                            <i class="fas fa-file-pdf mr-1"></i> PDF / Print
                        </button>
                    </div>
                </div>
            </form>
        </div>
    </div>

    {{-- Data Table --}}
    <div class="card card-outline card-success">
        <div class="card-header d-flex justify-content-between align-items-center">
            <h3 class="card-title mb-0">
                <i class="fas fa-table mr-1"></i> Purchase Margin Comparison
                <span class="badge badge-secondary ml-2">{{ $items->total() }} items</span>
            </h3>
            <div class="card-tools d-flex align-items-center ml-auto no-print">
                <a href="{{ request()->fullUrlWithQuery(['export' => 'csv', 'page' => null]) }}" class="btn btn-sm btn-outline-success mr-2"><i class="fas fa-file-csv mr-1"></i> CSV</a>
                <a href="{{ request()->fullUrlWithQuery(['export' => 'excel', 'page' => null]) }}" class="btn btn-sm btn-success mr-2 font-weight-bold"><i class="fas fa-file-excel mr-1"></i> Excel</a>
                <button type="button" onclick="window.print()" class="btn btn-sm btn-outline-secondary"><i class="fas fa-print mr-1"></i> Print</button>
            </div>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-sm table-bordered table-hover mb-0" id="purchaseMarginTable">
                    <thead class="thead-dark">
                        <tr>
                            <th style="width: 95px;">Item Code</th>
                            <th>Item Name</th>
                            <th class="text-right" style="width: 100px;">Latest MRP</th>
                            <th class="text-center" style="width: 105px;">Latest</th>
                            <th class="text-center" style="width: 105px;">2nd Last</th>
                            <th class="text-center" style="width: 105px;">3rd Last</th>
                            <th class="text-center" style="width: 105px;">4th Last</th>
                            <th class="text-center" style="width: 105px;">5th Last</th>
                            <th class="text-center" style="width: 105px;">6th Last</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($items as $row)
                            <tr>
                                <td class="align-middle font-weight-bold">{{ $row->item_code }}</td>
                                <td class="align-middle font-weight-bold text-dark">{{ $row->item_name }}</td>
                                <td class="align-middle text-right font-weight-bold">₹{{ number_format($row->latest_mrp, 2) }}</td>
                                @for ($s = 0; $s < 6; $s++)
                                    @php $slot = $row->slots[$s] ?? null; @endphp
                                    <td class="align-middle text-center {{ $s === 0 ? 'pm-latest-col' : '' }}">
                                        @if ($slot && $slot->margin !== null)
                                            @php
                                                $colorClass = $slot->trend === 'up'
                                                    ? 'text-success'
                                                    : ($slot->trend === 'down'
                                                        ? 'text-danger'
                                                        : 'text-secondary');
                                                $arrow = $slot->trend === 'up'
                                                    ? '↑'
                                                    : ($slot->trend === 'down'
                                                        ? '↓'
                                                        : ($slot->trend === 'same' ? '=' : ''));
                                                $tooltip = "Inv: {$slot->invoice_number} ({$slot->date_full})"
                                                    . ($slot->supplier_name ? " | Supplier: {$slot->supplier_name}" : '')
                                                    . " | Landing: ₹" . number_format($slot->landing_cost, 2)
                                                    . " | Sell: ₹" . number_format($slot->sell_price, 2)
                                                    . " | MRP: ₹" . number_format($slot->mrp, 2);
                                            @endphp
                                            <a href="{{ route('purchase.purchase-invoices.show', $slot->invoice_id) }}"
                                               target="_blank"
                                               class="pm-cell-link"
                                               title="{{ $tooltip }}">
                                                <div class="font-weight-bold {{ $colorClass }}" style="font-size: 0.95rem;">
                                                    {{ number_format($slot->margin, 1) }}%{{ $arrow ? ' ' . $arrow : '' }}
                                                </div>
                                                <small class="text-muted">{{ $slot->date_short }}</small>
                                            </a>
                                        @else
                                            <span class="text-muted">—</span>
                                        @endif
                                    </td>
                                @endfor
                            </tr>
                        @empty
                            <tr>
                                <td colspan="9" class="text-center py-4 text-muted font-weight-bold">
                                    No purchase records found for the selected filters.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
        <div class="card-footer d-flex flex-wrap justify-content-between align-items-center small">
            <div>
                <span class="text-success font-weight-bold mr-3">↑ Increased</span>
                <span class="text-danger font-weight-bold mr-3">↓ Decreased</span>
                <span class="text-secondary font-weight-bold mr-3">= Unchanged</span>
                <span class="text-muted">No arrow = Oldest purchase &bull; Margins use Landing Cost vs Sell Price (excl. GST)</span>
            </div>
            <div class="no-print mt-2 mt-md-0">
                {{ $items->links() }}
            </div>
        </div>
    </div>
@stop
