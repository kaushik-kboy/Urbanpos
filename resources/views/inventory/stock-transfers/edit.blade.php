@extends('adminlte::page')

@section('title', 'Edit Stock Transfer ' . $stockTransfer->transfer_number)

@section('plugins.Select2', true)

@section('content_header')
    <div class="d-flex justify-content-between align-items-center flex-wrap">
        <h1 class="mb-0">
            Edit Stock Transfer {{ $stockTransfer->transfer_number }}
            @if ($stockTransfer->status === 'Requested')
                <span class="badge badge-info ml-2" style="font-size: 0.72rem; vertical-align: middle;">Requested (Awaiting Dispatch)</span>
            @else
                <span class="badge badge-warning text-dark ml-2" style="font-size: 0.72rem; vertical-align: middle;">Dispatched (In-Transit)</span>
            @endif
        </h1>
        <a href="{{ route('inventory.stock-transfers.show', $stockTransfer) }}" class="btn btn-sm btn-outline-info">
            <i class="fas fa-eye mr-1"></i> Back to View
        </a>
    </div>
@stop

@section('content')
    <div class="card card-primary card-outline">
        <form action="{{ route('inventory.stock-transfers.update', $stockTransfer) }}" method="POST" id="transfer-form" novalidate>
            @csrf
            @method('PUT')
            <input type="hidden" name="save_action" id="st-save-action" value="{{ $stockTransfer->status === 'Requested' ? 'dispatch' : 'save' }}">
            <div class="card-body">
                @if ($stockTransfer->status === 'Dispatched')
                    <div class="alert alert-warning py-2 mb-2 small">
                        <i class="fas fa-info-circle mr-1"></i>
                        This transfer is currently <strong>Dispatched</strong> (not yet received at {{ $stockTransfer->toBranch?->name }}).
                        <strong>Available</strong> column shows your branch's current shelf stock plus the qty already allocated in this transfer; saving adjusts source branch stock automatically.
                    </div>
                @else
                    <div class="alert alert-info py-2 mb-2 small">
                        <i class="fas fa-info-circle mr-1"></i>
                        Adjust item quantities (<code>+ / -</code>) or add/remove items. Choose <strong>Save Changes</strong> to keep as Requested, or <strong>Save &amp; Dispatch Transfer</strong> to deduct stock immediately.
                    </div>
                @endif
                <x-error-summary />
                @include('inventory.stock-transfers._form', [
                    'stockTransfer' => $stockTransfer,
                    'editReservedByItem' => $editReservedByItem ?? [],
                    'editReservedByBatch' => $editReservedByBatch ?? [],
                ])
            </div>
            <x-transaction-rich-footer
                total-id="display-st-total-cost"
                items-badge-id="st-total-items-badge"
                save-btn-id="st-main-save-btn"
                :save-btn-text="$stockTransfer->status === 'Requested' ? 'Save & Dispatch Transfer' : 'Save Changes'"
                :cancel-route="route('inventory.stock-transfers.show', $stockTransfer)"
                reset-btn-id="btn-reset-form"
            >
                @if ($stockTransfer->status === 'Requested')
                    <x-slot:customRight>
                        <button type="button" id="st-save-draft-btn" class="btn btn-primary btn-sm font-weight-bold mr-2 shadow-xs" title="Save updated quantities without dispatching yet">
                            <i class="fas fa-save mr-1"></i> Save Changes
                        </button>
                    </x-slot:customRight>
                @endif
            </x-transaction-rich-footer>
        </form>
    </div>
@stop
