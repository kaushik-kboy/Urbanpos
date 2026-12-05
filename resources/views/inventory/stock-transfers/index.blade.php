@extends('adminlte::page')

@section('title', 'Stock Transfers')

@section('content_header')
    <h1>Stock Transfers (Dispatch)</h1>
@stop

@section('content')
    @if (session('status'))
        <div class="alert alert-success">{{ session('status') }}</div>
    @endif

    <div class="card card-default mb-3 shadow-none border">
        <div class="card-body p-3">
            <form method="GET" action="{{ route('inventory.stock-transfers.index') }}" class="row align-items-end">
                @if(request('sort'))
                    <input type="hidden" name="sort" value="{{ request('sort') }}">
                @endif
                @if(request('direction'))
                    <input type="hidden" name="direction" value="{{ request('direction') }}">
                @endif
                <div class="col-md-2 col-sm-6 mb-2">
                    <label class="small font-weight-bold mb-1">Search</label>
                    <input type="text" name="search" class="form-control form-control-sm" placeholder="Transfer No..." value="{{ request('search') }}">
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
                    <label class="small font-weight-bold mb-1">From Branch</label>
                    <select name="from_branch_id" class="form-control form-control-sm" {{ !$isGlobalAdmin ? 'disabled' : '' }}>
                        @if($isGlobalAdmin)
                            <option value="all" {{ (string)$selectedFromBranch === 'all' ? 'selected' : '' }}>All Branches</option>
                        @endif
                        @foreach ($branches as $branch)
                            @if($isGlobalAdmin || $branch->id == $selectedFromBranch)
                                <option value="{{ $branch->id }}" {{ (string)$selectedFromBranch === (string)$branch->id ? 'selected' : '' }}>
                                    {{ $branch->name }}
                                </option>
                            @endif
                        @endforeach
                    </select>
                    @if(!$isGlobalAdmin)
                        <input type="hidden" name="from_branch_id" value="{{ $selectedFromBranch }}">
                    @endif
                </div>
                <div class="col-md-2 col-sm-6 mb-2">
                    <label class="small font-weight-bold mb-1">To Branch</label>
                    <select name="to_branch_id" class="form-control form-control-sm">
                        <option value="">All Branches</option>
                        @foreach ($branches as $branch)
                            <option value="{{ $branch->id }}" {{ request('to_branch_id') == $branch->id ? 'selected' : '' }}>
                                {{ $branch->name }}
                            </option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-2 col-sm-6 mb-2">
                    <label class="small font-weight-bold mb-1">Status</label>
                    <select name="status" class="form-control form-control-sm">
                        <option value="">All Statuses</option>
                        @foreach ($statuses as $st)
                            <option value="{{ $st }}" {{ request('status') == $st ? 'selected' : '' }}>
                                {{ $st }}
                            </option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-4 col-sm-12 mb-2">
                    <button type="submit" class="btn btn-primary btn-sm mr-1"><i class="fas fa-filter"></i> Apply Filter</button>
                    <a href="{{ route('inventory.stock-transfers.index') }}" class="btn btn-outline-secondary btn-sm"><i class="fas fa-undo"></i> Reset</a>
                </div>
            </form>
        </div>
    </div>

    <div class="card card-primary card-outline">
        <div class="card-header d-flex justify-content-between align-items-center">
            <h3 class="card-title font-weight-bold mb-0"><i class="fas fa-list mr-1"></i> Stock Transfers</h3>
            <div class="card-tools d-flex align-items-center ml-auto">
                <a href="{{ route('inventory.stock-transfers.create') }}" class="btn btn-primary btn-sm mr-2">
                    <i class="fas fa-plus"></i> New Transfer
                </a>
                <x-table-column-customizer table-key="inventory.stock-transfers" table-id="stockTransfersTable" button-class="btn btn-sm btn-light border text-secondary" />
            </div>
        </div>
        <div class="card-body p-0">
            <table class="table table-striped mb-0" id="stockTransfersTable">
                <thead>
                    <tr>
                        <x-sortable-th column="transfer_number" label="Transfer No" />
                        <x-sortable-th column="transfer_date" label="Date" />
                        <th>From Branch (Source)</th>
                        <th>Created By</th>
                        <th>To Branch (Dest)</th>
                        <th>Received By</th>
                        <th>Total Qty</th>
                        <th>Total Value</th>
                        <x-sortable-th column="status" label="Status" />
                        <th class="text-right">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($stockTransfers as $transfer)
                        <tr>
                            <td class="font-weight-bold">
                                <a href="{{ route('inventory.stock-transfers.show', $transfer) }}" class="text-primary">
                                    {{ $transfer->transfer_number }}
                                </a>
                            </td>
                            <td>{{ $transfer->transfer_date->format('d-m-Y') }}</td>
                            <td><span class="badge badge-light border"><i class="fas fa-store mr-1 text-muted"></i>{{ $transfer->fromBranch?->name }}</span></td>
                            <td>
                                <span class="font-weight-bold text-dark"><i class="fas fa-user-edit mr-1 text-muted"></i>{{ $transfer->creator?->name ?? 'Staff' }}</span>
                            </td>
                            <td><span class="badge badge-light border"><i class="fas fa-store mr-1 text-muted"></i>{{ $transfer->toBranch?->name }}</span></td>
                            <td>
                                @if ($transfer->receiver)
                                    <span class="font-weight-bold text-success"><i class="fas fa-user-check mr-1 text-success"></i>{{ $transfer->receiver->name }}</span>
                                @elseif ($transfer->status === 'Received')
                                    <span class="text-success font-weight-bold"><i class="fas fa-check mr-1"></i>Received</span>
                                @elseif ($transfer->status === 'Cancelled')
                                    <span class="text-muted small">Cancelled</span>
                                @else
                                    <span class="badge badge-warning text-dark"><i class="fas fa-clock mr-1"></i>Pending</span>
                                @endif
                            </td>
                            <td class="font-weight-bold">{{ number_format($transfer->total_qty, 0) }}</td>
                            <td>₹ {{ number_format($transfer->total_value, 2) }}</td>
                            <td>
                                @php
                                    $badge = match ($transfer->status) {
                                        'Requested' => 'info',
                                        'Dispatched' => 'warning',
                                        'Received' => 'success',
                                        'Cancelled' => 'secondary',
                                        default => 'light',
                                    };
                                @endphp
                                <span class="badge badge-{{ $badge }}">{{ $transfer->status }}</span>
                            </td>
                            <td class="text-right text-nowrap">
                                @php
                                    $uIdx = auth()->user();
                                    $isGlobalIdx = $uIdx && (! $uIdx->branch_id || $uIdx->hasRole(['Owner', 'Admin', 'Super Admin', 'Administrator']) || $uIdx->email === 'admin@urbanpos.com');
                                    $canEditIdx = $uIdx && $uIdx->can('stock-transfers.create') && in_array($transfer->status, ['Requested', 'Dispatched'], true) && ($isGlobalIdx || (int) $uIdx->branch_id === (int) $transfer->from_branch_id);
                                @endphp
                                <a href="{{ route('inventory.stock-transfers.show', $transfer) }}" class="btn btn-xs btn-outline-info mr-1" title="View"><i class="fas fa-eye"></i> View</a>
                                @if ($canEditIdx)
                                    <a href="{{ route('inventory.stock-transfers.edit', $transfer) }}" class="btn btn-xs btn-outline-warning mr-1" title="Edit / Adjust Qty"><i class="fas fa-edit"></i> Edit</a>
                                @endif
                                <a href="{{ route('inventory.stock-transfers.print', $transfer) }}" target="_blank" class="btn btn-xs btn-outline-primary mr-1" title="Print"><i class="fas fa-print"></i> Print</a>
                                @if ($transfer->status === 'Requested')
                                    <form action="{{ route('inventory.stock-transfers.dispatch', $transfer) }}" method="POST" class="d-inline" onsubmit="return confirm('Confirm dispatch? Stock will be deducted from source branch.')">
                                        @csrf
                                        <button class="btn btn-xs btn-primary mr-1" title="Confirm Dispatch"><i class="fas fa-truck-loading"></i> Dispatch</button>
                                    </form>
                                @endif
                                @if (in_array($transfer->status, ['Requested', 'Dispatched'], true))
                                    <form action="{{ route('inventory.stock-transfers.cancel', $transfer) }}" method="POST" class="d-inline" onsubmit="return confirm('Cancel this transfer?')">
                                        @csrf
                                        <button class="btn btn-xs btn-outline-danger" title="Cancel"><i class="fas fa-times"></i></button>
                                    </form>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="10" class="text-center text-muted py-3">No stock transfers yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="card-footer">{{ $stockTransfers->links() }}</div>
    </div>
@stop
