@extends('adminlte::page')

@section('title', 'Purchase Invoices')

@section('content_header')
    <h1>Purchase Invoices</h1>
@stop

@section('content')
    @if (session('status'))
        <div class="alert alert-success">{{ session('status') }}</div>
    @endif

    <div class="card card-default mb-3 shadow-none border">
        <div class="card-body p-3">
            <form method="GET" action="{{ route('purchase.purchase-invoices.index') }}" class="row align-items-end">
                @if(request('sort'))
                    <input type="hidden" name="sort" value="{{ request('sort') }}">
                @endif
                @if(request('direction'))
                    <input type="hidden" name="direction" value="{{ request('direction') }}">
                @endif
                <div class="col-md-3 col-sm-6 mb-2">
                    <label class="small font-weight-bold mb-1">Search</label>
                    <input type="text" name="search" class="form-control form-control-sm" placeholder="Inv / PO / GRN / Supplier / Item Code / Barcode / Name..." value="{{ request('search') }}">
                </div>
                <div class="col-md-2 col-sm-6 mb-2">
                    <label class="small font-weight-bold mb-1">From Date</label>
                    <input type="date" name="date_from" class="form-control form-control-sm" value="{{ request('date_from') }}">
                </div>
                <div class="col-md-2 col-sm-6 mb-2">
                    <label class="small font-weight-bold mb-1">To Date</label>
                    <input type="date" name="date_to" class="form-control form-control-sm" value="{{ request('date_to') }}">
                </div>
                <div class="col-md-2 col-sm-6 mb-2">
                    <label class="small font-weight-bold mb-1">Branch</label>
                    @php
                        $selectedBranchId = $effectiveBranchId ?? (request('branch_id') ?: 'all');
                    @endphp
                    <select name="branch_id" class="form-control form-control-sm">
                        <option value="all" {{ (string) $selectedBranchId === 'all' ? 'selected' : '' }}>All Branches</option>
                        @foreach ($branches as $bId => $bName)
                            <option value="{{ $bId }}" {{ (string) $selectedBranchId === (string) $bId ? 'selected' : '' }}>
                                {{ $bName }}
                            </option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-3 col-sm-6 mb-2">
                    <label class="small font-weight-bold mb-1">Supplier</label>
                    <select name="supplier_id" class="form-control form-control-sm">
                        <option value="all" {{ (!request('supplier_id') || request('supplier_id') === 'all') ? 'selected' : '' }}>All Suppliers</option>
                        @foreach ($suppliers as $sId => $sName)
                            <option value="{{ $sId }}" {{ (string)request('supplier_id') === (string)$sId ? 'selected' : '' }}>
                                {{ $sName }}
                            </option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-2 col-sm-6 mb-2">
                    <label class="small font-weight-bold mb-1">Purchase Type</label>
                    <select name="purchase_type" class="form-control form-control-sm">
                        <option value="all" {{ (!request('purchase_type') || request('purchase_type') === 'all') ? 'selected' : '' }}>All Types</option>
                        @foreach ($purchaseTypes as $pt)
                            <option value="{{ $pt }}" {{ request('purchase_type') == $pt ? 'selected' : '' }}>
                                {{ ucfirst(str_replace('_', ' ', $pt)) }}
                            </option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-4 col-sm-12 mb-2">
                    <button type="submit" class="btn btn-primary btn-sm mr-1"><i class="fas fa-filter"></i> Apply Filter</button>
                    <a href="{{ route('purchase.purchase-invoices.index', ['reset' => 1]) }}" class="btn btn-outline-secondary btn-sm"><i class="fas fa-undo"></i> Reset</a>
                </div>
            </form>
        </div>
    </div>

    <div class="card card-primary card-outline">
        <div class="card-header d-flex justify-content-between align-items-center">
            <h3 class="card-title font-weight-bold mb-0"><i class="fas fa-list mr-1"></i> Purchase Invoices</h3>
            <div class="card-tools d-flex align-items-center ml-auto">
                <a href="{{ route('purchase.purchase-invoices.export', request()->query()) }}" class="btn btn-success btn-sm mr-2" title="Download Filtered / All Purchase Invoices as Excel (.xlsx)">
                    <i class="fas fa-file-excel mr-1"></i> Export Excel (.xlsx)
                </a>
                <a href="{{ route('purchase.purchase-invoices.create') }}" class="btn btn-primary btn-sm mr-2">
                    <i class="fas fa-plus"></i> Add Purchase Invoice
                </a>
                <x-table-column-customizer table-key="purchase.purchase-invoices" table-id="purchaseInvoicesTable" button-class="btn btn-sm btn-light border text-secondary" />
            </div>
        </div>
        <div class="card-body p-0">
            <table class="table table-striped mb-0" id="purchaseInvoicesTable">
                <thead>
                    <tr>
                        <x-sortable-th column="supplier_inv_no" label="Supplier Inv No." />
                        <x-sortable-th column="grn_number" label="GRN No" />
                        <x-sortable-th column="invoice_date" label="Invoice Date" />
                        <x-sortable-th column="supplier" label="Supplier" />
                        <th>Branch</th>
                        <th>PO No</th>
                        <x-sortable-th column="total" label="Total" align="right" />
                        <th class="text-right">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($purchaseInvoices as $invoice)
                        <tr>
                            <td>
                                <strong>{{ $invoice->supplier_inv_no ?: '-' }}</strong>
                                @if($invoice->invoice_number)
                                    <br><small class="text-muted">{{ $invoice->invoice_number }}</small>
                                @endif
                                @php $matchedItems = $invoice->getAttribute('matched_items'); @endphp
                                @if($matchedItems && $matchedItems->isNotEmpty())
                                    <div class="mt-1">
                                        @foreach($matchedItems->take(2) as $mItem)
                                            <span class="badge badge-info font-weight-normal text-left" style="white-space: normal;">
                                                <i class="fas fa-box-open mr-1"></i>{{ $mItem->item_code ? "[{$mItem->item_code}] " : '' }}{{ \Illuminate\Support\Str::limit($mItem->name, 40) }}
                                            </span>
                                        @endforeach
                                        @if($matchedItems->count() > 2)
                                            <span class="badge badge-secondary">+{{ $matchedItems->count() - 2 }} more</span>
                                        @endif
                                    </div>
                                @endif
                            </td>
                            <td><span class="badge badge-light border text-dark font-weight-bold">{{ $invoice->grn_number ?: '-' }}</span></td>
                            <td>{{ optional($invoice->invoice_date)->format('d-m-Y') ?: '-' }}</td>
                            <td>{{ $invoice->supplier?->name }}</td>
                            <td>{{ $invoice->branch?->name }}</td>
                            <td>{{ $invoice->purchaseOrder?->po_number ?: '-' }}</td>
                            <td class="text-right">{{ number_format($invoice->total, 2) }}</td>
                            <td class="text-right text-nowrap">
                                <a href="{{ route('master.barcodes.print', ['purchase_invoice_id' => $invoice->id, 'format' => '50x38_2up']) }}" target="_blank" class="btn btn-xs btn-outline-warning mr-1" title="Print Barcode Stickers (TSC TE244)"><i class="fas fa-barcode"></i> Stickers</a>
                                <a href="{{ route('purchase.purchase-invoices.show', array_merge(['purchase_invoice' => $invoice->id], request()->query())) }}" class="btn btn-xs btn-outline-info mr-1" title="View"><i class="fas fa-eye"></i> View</a>
                                <a href="{{ route('purchase.purchase-invoices.print', $invoice) }}" target="_blank" class="btn btn-xs btn-outline-primary mr-1" title="Print"><i class="fas fa-print"></i> Print</a>
                                <a href="{{ route('purchase.purchase-invoices.edit', array_merge(['purchase_invoice' => $invoice->id], request()->query())) }}" class="btn btn-xs btn-outline-secondary" title="Edit"><i class="fas fa-pen"></i> Edit</a>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="8" class="text-center text-muted py-3">No purchase invoices yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="card-footer">{{ $purchaseInvoices->links() }}</div>
    </div>
@stop
