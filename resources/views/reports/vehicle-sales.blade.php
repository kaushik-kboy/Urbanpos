@extends('adminlte::page')

@section('title', 'Vehicle & Mechanic Sales Report')

@section('content_header')
    <div class="d-flex justify-content-between align-items-center">
        <div>
            <h1 class="m-0 font-weight-bold text-dark"><i class="fas fa-car text-primary mr-2"></i>Vehicle &amp; Mechanic Sales Report</h1>
            <small class="text-muted">Track bills by Vehicle Number, Car Model, Odometer KM, and Mechanic / Fitter</small>
        </div>
        <a href="{{ request()->fullUrlWithQuery(['export' => 'csv']) }}" class="btn btn-success btn-sm shadow-sm">
            <i class="fas fa-file-excel mr-1"></i> Export CSV
        </a>
    </div>
@stop

@section('content')
    <div class="row mb-3">
        <div class="col-md-4">
            <div class="info-box shadow-sm">
                <span class="info-box-icon bg-primary"><i class="fas fa-file-invoice"></i></span>
                <div class="info-box-content">
                    <span class="info-box-text">Total Bills (Period)</span>
                    <span class="info-box-number">{{ number_format($summary['total_bills']) }}</span>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="info-box shadow-sm">
                <span class="info-box-icon bg-info"><i class="fas fa-car"></i></span>
                <div class="info-box-content">
                    <span class="info-box-text">Vehicle-Tagged Bills</span>
                    <span class="info-box-number">{{ number_format($summary['vehicle_bills']) }}</span>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="info-box shadow-sm">
                <span class="info-box-icon bg-success"><i class="fas fa-rupee-sign"></i></span>
                <div class="info-box-content">
                    <span class="info-box-text">Total Sales Amount</span>
                    <span class="info-box-number">₹{{ number_format($summary['total_amount'], 2) }}</span>
                </div>
            </div>
        </div>
    </div>

    <div class="card shadow-sm">
        <div class="card-header bg-white">
            <form method="GET" action="{{ route('reports.vehicle-sales') }}" class="row g-2 align-items-end">
                <div class="col-md-2">
                    <label class="small font-weight-bold mb-1">From Date</label>
                    <input type="date" name="from_date" value="{{ $from }}" class="form-control form-control-sm">
                </div>
                <div class="col-md-2">
                    <label class="small font-weight-bold mb-1">To Date</label>
                    <input type="date" name="to_date" value="{{ $to }}" class="form-control form-control-sm">
                </div>
                <div class="col-md-2">
                    <label class="small font-weight-bold mb-1">Vehicle No</label>
                    <input type="text" name="vehicle_no" value="{{ request('vehicle_no') }}" placeholder="GJ-08-..." class="form-control form-control-sm text-uppercase">
                </div>
                <div class="col-md-2">
                    <label class="small font-weight-bold mb-1">Mechanic</label>
                    <input type="text" name="mechanic_name" value="{{ request('mechanic_name') }}" placeholder="Mechanic name" class="form-control form-control-sm">
                </div>
                <div class="col-md-2">
                    <label class="small font-weight-bold mb-1">Search</label>
                    <input type="text" name="search" value="{{ request('search') }}" placeholder="Bill / Customer / Model" class="form-control form-control-sm">
                </div>
                <div class="col-md-2 d-flex" style="gap: 6px;">
                    <button type="submit" class="btn btn-primary btn-sm flex-fill"><i class="fas fa-search mr-1"></i> Filter</button>
                    <a href="{{ route('reports.vehicle-sales') }}" class="btn btn-outline-secondary btn-sm">Reset</a>
                </div>
            </form>
        </div>

        <div class="card-body p-0 table-responsive">
            <table class="table table-hover table-striped mb-0">
                <thead class="thead-light">
                    <tr>
                        <th>Bill No</th>
                        <th>Date</th>
                        <th>Customer</th>
                        <th>Vehicle No</th>
                        <th>Car Model</th>
                        <th>Odometer</th>
                        <th>Mechanic</th>
                        <th class="text-right">Total</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($bills as $bill)
                        <tr>
                            <td>
                                <a href="{{ route('sales.sales-bills.show', $bill->id) }}" class="font-weight-bold">
                                    {{ $bill->bill_number }}
                                </a>
                            </td>
                            <td>{{ optional($bill->bill_date)->format('d-m-Y') ?? $bill->bill_date }}</td>
                            <td>{{ $bill->customer?->name ?? 'Walk-in' }}</td>
                            <td>
                                @if($bill->vehicle_no)
                                    <span class="badge badge-primary">{{ strtoupper($bill->vehicle_no) }}</span>
                                @else
                                    <span class="text-muted">-</span>
                                @endif
                            </td>
                            <td>{{ $bill->vehicle_model ?: '-' }}</td>
                            <td>{{ $bill->odometer_km ? number_format($bill->odometer_km) . ' km' : '-' }}</td>
                            <td>{{ $bill->mechanic_name ?: '-' }}</td>
                            <td class="text-right font-weight-bold">₹{{ number_format((float) $bill->total, 2) }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="text-center text-muted py-4">No sales bills found for the selected criteria.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if($bills->hasPages())
            <div class="card-footer bg-white">
                {{ $bills->links() }}
            </div>
        @endif
    </div>
@stop
