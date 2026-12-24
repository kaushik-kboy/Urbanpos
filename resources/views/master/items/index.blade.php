@extends('adminlte::page')

@section('title', 'Items')

@section('content_header')
    <h1>Item</h1>
@stop

@section('content')
    @if (session('status'))
        <div class="alert alert-success">{{ session('status') }}</div>
    @endif

    @include('master.partials.import-result')

    <div class="card card-primary card-outline">
        <div class="card-header d-flex justify-content-between align-items-center">
            <h3 class="card-title font-weight-bold mb-0"><i class="fas fa-box mr-1"></i> Item List</h3>
            <div class="card-tools d-flex align-items-center ml-auto">
                <a href="{{ route('master.items.create') }}" class="btn btn-primary btn-sm mr-2">
                    <i class="fas fa-plus mr-1"></i> Add Item
                </a>
                <x-table-column-customizer table-key="master.items" table-id="items-table" button-class="btn btn-sm btn-outline-secondary mr-2" />
                <x-import-button :import-route="route('master.items.import')" :sample-route="route('master.items.import-sample')" title="Item" />
            </div>
        </div>
        <div class="card-header bg-light border-bottom">
            <form method="GET" action="{{ route('master.items.index') }}" class="row align-items-end" novalidate>
                @if(request('sort'))
                    <input type="hidden" name="sort" value="{{ request('sort') }}">
                @endif
                @if(request('direction'))
                    <input type="hidden" name="direction" value="{{ request('direction') }}">
                @endif
                <div class="col-md-3 col-sm-6 mb-2">
                    <label class="small font-weight-bold mb-1">Search</label>
                    <input type="text" name="name" value="{{ request('name') }}" class="form-control form-control-sm" placeholder="Search name, code, barcode...">
                </div>
                <div class="col-md-2 col-sm-6 mb-2">
                    <label class="small font-weight-bold mb-1">Brand</label>
                    <select name="brand_id" class="form-control form-control-sm">
                        <option value="" {{ request('brand_id') === '' || request('brand_id') === 'all' || !request()->has('brand_id') ? 'selected' : '' }}>All Brands</option>
                        @foreach ($brands as $bId => $bName)
                            <option value="{{ $bId }}" {{ request('brand_id') !== '' && request('brand_id') !== 'all' && (string)request('brand_id') === (string)$bId ? 'selected' : '' }}>{{ $bName }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-2 col-sm-6 mb-2">
                    <label class="small font-weight-bold mb-1">Category</label>
                    <select name="category_value_id" class="form-control form-control-sm">
                        <option value="" {{ request('category_value_id') === '' || request('category_value_id') === 'all' || !request()->has('category_value_id') ? 'selected' : '' }}>All Categories</option>
                        @foreach ($categories as $cId => $cName)
                            <option value="{{ $cId }}" {{ request('category_value_id') !== '' && request('category_value_id') !== 'all' && (string)request('category_value_id') === (string)$cId ? 'selected' : '' }}>{{ $cName }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-2 col-sm-6 mb-2">
                    <label class="small font-weight-bold mb-1">Supplier</label>
                    <select name="supplier_id" class="form-control form-control-sm">
                        <option value="" {{ request('supplier_id') === '' || request('supplier_id') === 'all' || !request()->has('supplier_id') ? 'selected' : '' }}>All Suppliers</option>
                        @foreach ($suppliers as $sId => $sName)
                            <option value="{{ $sId }}" {{ request('supplier_id') !== '' && request('supplier_id') !== 'all' && (string)request('supplier_id') === (string)$sId ? 'selected' : '' }}>{{ $sName }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-2 col-sm-6 mb-2">
                    <label class="small font-weight-bold mb-1">Status</label>
                    <select name="status" class="form-control form-control-sm">
                        <option value="" {{ request('status') === '' || request('status') === 'all' || !request()->has('status') ? 'selected' : '' }}>All (Active & Inactive)</option>
                        <option value="1" {{ request('status') === '1' || request('status') === 'active' ? 'selected' : '' }}>Active Only</option>
                        <option value="0" {{ request('status') === '0' || request('status') === 'inactive' ? 'selected' : '' }}>Inactive Only</option>
                    </select>
                </div>
                <div class="col-md-1 col-sm-12 mb-2">
                    <button type="submit" class="btn btn-sm btn-primary btn-block mb-1">
                        <i class="fas fa-filter"></i> Apply
                    </button>
                    <a href="{{ route('master.items.index') }}" class="btn btn-sm btn-outline-secondary btn-block">
                        <i class="fas fa-undo"></i> Reset
                    </a>
                </div>
            </form>
        </div>
        <div class="card-body p-0">
            <table id="items-table" class="table table-striped mb-0">
                <thead>
                    <tr>
                        <x-sortable-th column="id" label="Id" data-col-key="id" />
                        <x-sortable-th column="item_code" label="Item Code" data-col-key="item_code" />
                        <x-sortable-th column="name" label="Name" data-col-key="name" />
                        <x-sortable-th column="alias" label="Alias" data-col-key="alias" />
                        <x-sortable-th column="sell_price" label="Sell Price" data-col-key="sell_price" />
                        <x-sortable-th column="supplier" label="Supplier" data-col-key="supplier" />
                        <x-sortable-th column="status" label="Status" data-col-key="status" />
                        <x-sortable-th column="updated_at" label="Updated Time" data-col-key="updated_at" />
                        <th class="text-right" data-col-key="actions">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($items as $item)
                        <tr>
                            <td data-col-key="id">{{ $item->id }}</td>
                            <td data-col-key="item_code"><span class="badge badge-light border font-weight-bold">{{ $item->item_code ?: ($item->ean_upc_code ?: '—') }}</span></td>
                            <td data-col-key="name">
                                <div class="font-weight-bold">{{ $item->name }}</div>
                                @if(\App\Models\PosSetting::get('business_type') === 'automobile')
                                    <div class="small mt-1">
                                        @if($item->part_number)
                                            <span class="badge badge-warning text-dark"><i class="fas fa-cog mr-1"></i>Part: {{ $item->part_number }}</span>
                                        @endif
                                        @if($item->car_compatibility)
                                            <span class="badge badge-light border text-muted"><i class="fas fa-car mr-1"></i>{{ $item->car_compatibility }}</span>
                                        @endif
                                        @if($item->warranty_months)
                                            <span class="badge badge-info"><i class="fas fa-shield-alt mr-1"></i>{{ $item->warranty_months }}M Warranty</span>
                                        @endif
                                    </div>
                                @endif
                            </td>
                            <td data-col-key="alias">{{ $item->alias }}</td>
                            <td data-col-key="sell_price">{{ number_format($item->sell_price, 2) }}</td>
                            <td data-col-key="supplier">{{ $item->supplier?->name }}</td>
                            <td data-col-key="status">
                                @if($item->status)
                                    <span class="badge badge-success px-2 py-1"><i class="fas fa-check-circle mr-1"></i>Active</span>
                                @else
                                    <span class="badge badge-secondary px-2 py-1"><i class="fas fa-times-circle mr-1"></i>Inactive</span>
                                @endif
                            </td>
                            <td data-col-key="updated_at">{{ $item->updated_at->format('d-m-Y H:i') }}</td>
                            <td class="text-right text-nowrap" data-col-key="actions">
                                <a href="{{ route('master.barcodes.print', ['item_id' => $item->id, 'qty' => 1, 'format' => '38x38_2up']) }}" target="_blank" class="btn btn-xs btn-outline-warning mr-1" title="Print Barcode Stickers (38x38mm 2-Up)"><i class="fas fa-barcode"></i></a>
                                <a href="{{ route('reports.smart-analytics', ['item_id' => $item->id]) }}" class="btn btn-xs btn-outline-info mr-1" title="View Sales History (360° Analytics)"><i class="fas fa-chart-line"></i></a>
                                <a href="{{ route('master.items.create', ['copy_from' => $item->id]) }}" class="btn btn-xs btn-outline-primary mr-1" title="Copy Item (New Unique Barcode)"><i class="fas fa-copy"></i></a>
                                <a href="{{ route('master.items.edit', $item) }}" class="btn btn-xs btn-outline-secondary" title="Edit Item"><i class="fas fa-pen"></i></a>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="9" class="text-center text-muted py-3">No items yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="card-footer d-flex justify-content-between align-items-center flex-wrap">
            <x-per-page-select :current="$items->perPage()" />
            {{ $items->appends(request()->query())->links() }}
        </div>
    </div>
@stop
