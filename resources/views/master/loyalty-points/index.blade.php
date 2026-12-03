@extends('adminlte::page')

@section('title', 'Loyalty Points Update')

@section('plugins.Select2', true)

@section('content_header')
    <div class="d-flex flex-wrap justify-content-between align-items-center" style="gap: 10px;">
        <div>
            <h1 class="text-dark font-weight-bold mb-0"><i class="fas fa-coins text-warning mr-2"></i>Loyalty Points Update</h1>
            <small class="text-muted">Search any customer by name or mobile, inspect balance, and adjust points with audit trail</small>
        </div>
        <div class="d-flex align-items-center" style="gap: 8px;">
            <a href="{{ route('master.coupons.index') }}" class="btn btn-outline-secondary btn-sm font-weight-bold">
                <i class="fas fa-ticket-alt mr-1"></i>Coupons
            </a>
            <a href="{{ route('master.loyalty-programs.index') }}" class="btn btn-outline-primary btn-sm font-weight-bold">
                <i class="fas fa-award mr-1"></i>Loyalty Programs
            </a>
            <a href="{{ route('finance.reports.customer-loyalty') }}" class="btn btn-outline-info btn-sm font-weight-bold">
                <i class="fas fa-chart-line mr-1"></i>Loyalty Report
            </a>
        </div>
    </div>
@stop

@section('content')
<div style="padding-bottom: 85px;">
    @if(session('status'))
        <div class="alert alert-success alert-dismissible fade show shadow-sm" role="alert">
            <i class="fas fa-check-circle mr-1"></i> {{ session('status') }}
            <button type="button" class="close" data-dismiss="alert" aria-label="Close">
                <span aria-hidden="true">&times;</span>
            </button>
        </div>
    @endif

    <x-error-summary />

    {{-- Top KPI Summary Cards --}}
    <div class="row mb-3">
        <div class="col-md-4 col-sm-6 mb-2 mb-md-0">
            <div class="card border-0 shadow-sm mb-0" style="border-left: 4px solid #28a745 !important;">
                <div class="card-body py-2 px-3 d-flex justify-content-between align-items-center">
                    <div>
                        <div class="text-muted text-uppercase font-weight-bold" style="font-size: 0.72rem;">Total Points Added</div>
                        <div class="h5 font-weight-bold text-success mb-0">+{{ number_format($stats['added'] ?? 0, 2) }} <small>pts</small></div>
                    </div>
                    <i class="fas fa-plus-circle text-success fa-lg opacity-75"></i>
                </div>
            </div>
        </div>
        <div class="col-md-4 col-sm-6 mb-2 mb-md-0">
            <div class="card border-0 shadow-sm mb-0" style="border-left: 4px solid #dc3545 !important;">
                <div class="card-body py-2 px-3 d-flex justify-content-between align-items-center">
                    <div>
                        <div class="text-muted text-uppercase font-weight-bold" style="font-size: 0.72rem;">Total Points Deducted</div>
                        <div class="h5 font-weight-bold text-danger mb-0">-{{ number_format($stats['deducted'] ?? 0, 2) }} <small>pts</small></div>
                    </div>
                    <i class="fas fa-minus-circle text-danger fa-lg opacity-75"></i>
                </div>
            </div>
        </div>
        <div class="col-md-4 col-sm-12">
            <div class="card border-0 shadow-sm mb-0" style="border-left: 4px solid #007bff !important;">
                <div class="card-body py-2 px-3 d-flex justify-content-between align-items-center">
                    <div>
                        <div class="text-muted text-uppercase font-weight-bold" style="font-size: 0.72rem;">Manual Adjustment Logs</div>
                        <div class="h5 font-weight-bold text-primary mb-0">{{ number_format($stats['entries'] ?? 0) }} <small>entries</small></div>
                    </div>
                    <i class="fas fa-history text-primary fa-lg opacity-75"></i>
                </div>
            </div>
        </div>
    </div>

    <div class="row">
        {{-- Left: Adjustment Form --}}
        <div class="col-lg-5 mb-3">
            <div class="card card-outline card-primary shadow-sm mb-0">
                <div class="card-header bg-white py-2 px-3">
                    <h6 class="font-weight-bold text-primary mb-0">
                        <i class="fas fa-edit mr-1"></i> Adjust Customer Points
                    </h6>
                </div>
                <form action="{{ route('master.loyalty-points.store') }}" method="POST">
                    @csrf
                    <div class="card-body p-3">
                        <div class="form-group mb-3">
                            <label for="customer_id" class="font-weight-bold small mb-1">Select Customer <span class="text-danger">*</span></label>
                            <select name="customer_id" id="customer_id" class="form-control loyalty-customer-ajax" required style="width: 100%;">
                                <option value="">-- Type customer name or mobile --</option>
                                @foreach($customers as $c)
                                    @php $phoneDisp = $c->mobile ?: ($c->phone ?: 'No phone'); @endphp
                                    <option value="{{ $c->id }}" {{ old('customer_id', request('customer_id')) == $c->id ? 'selected' : '' }}>
                                        {{ $c->name }} ({{ $phoneDisp }})
                                    </option>
                                @endforeach
                            </select>
                        </div>

                        {{-- Live Customer Balance Box --}}
                        <div id="customer-info-box" class="alert alert-light border shadow-none d-none py-2 px-3 mb-3">
                            <div class="d-flex justify-content-between align-items-center">
                                <div>
                                    <div class="font-weight-bold text-dark" id="info-cust-name"></div>
                                    <div class="small text-muted" id="info-cust-mobile"></div>
                                    <div class="mt-1" id="info-loyalty-status"></div>
                                </div>
                                <div class="text-right">
                                    <div class="text-muted font-weight-bold text-uppercase" style="font-size: 0.7rem;">Current Balance</div>
                                    <h4 class="mb-0 text-primary font-weight-bold"><span id="info-pts-balance">0.00</span> <small class="text-muted" style="font-size: 12px;">pts</small></h4>
                                    <div class="small text-success font-weight-bold">≈ ₹<span id="info-rupee-val">0.00</span></div>
                                </div>
                            </div>
                        </div>

                        <div class="form-group mb-3">
                            <label class="font-weight-bold small d-block mb-1">Action Type <span class="text-danger">*</span></label>
                            <div class="btn-group btn-group-toggle w-100" data-toggle="buttons">
                                <label class="btn btn-sm btn-outline-success {{ old('direction', 'Add') === 'Add' ? 'active' : '' }}" id="lbl-add">
                                    <input type="radio" name="direction" id="dir-add" value="Add" {{ old('direction', 'Add') === 'Add' ? 'checked' : '' }} autocomplete="off">
                                    <i class="fas fa-plus-circle mr-1"></i>Add Points (+)
                                </label>
                                <label class="btn btn-sm btn-outline-danger {{ old('direction') === 'Deduct' ? 'active' : '' }}" id="lbl-deduct">
                                    <input type="radio" name="direction" id="dir-deduct" value="Deduct" {{ old('direction') === 'Deduct' ? 'checked' : '' }} autocomplete="off">
                                    <i class="fas fa-minus-circle mr-1"></i>Deduct Points (-)
                                </label>
                            </div>
                        </div>

                        <div class="form-group mb-3">
                            <div class="d-flex justify-content-between align-items-center mb-1">
                                <label for="points" class="font-weight-bold small mb-0">Points <span class="text-danger">*</span></label>
                                <div class="d-flex" style="gap: 4px;">
                                    @foreach([50, 100, 250, 500] as $preset)
                                        <button type="button" class="btn btn-xs btn-outline-secondary font-weight-bold btn-loyalty-preset" data-pts="{{ $preset }}">+{{ $preset }}</button>
                                    @endforeach
                                </div>
                            </div>
                            <div class="input-group input-group-sm">
                                <input type="number" step="0.5" min="0.5" name="points" id="points" class="form-control font-weight-bold" placeholder="Enter points (e.g. 50)" value="{{ old('points') }}" required>
                                <div class="input-group-append"><span class="input-group-text font-weight-bold">pts</span></div>
                            </div>
                        </div>

                        <div class="form-group mb-0">
                            <label for="remarks" class="font-weight-bold small mb-1">Reason / Remarks <span class="text-danger">*</span></label>
                            <textarea name="remarks" id="remarks" rows="2" class="form-control form-control-sm" placeholder="e.g. Promotional bonus, billing adjustment, goodwill credit..." required>{{ old('remarks') }}</textarea>
                        </div>
                    </div>
                    <div class="card-footer bg-light py-2 px-3 d-flex justify-content-end">
                        <button type="submit" class="btn btn-primary btn-sm font-weight-bold px-4 shadow-sm">
                            <i class="fas fa-check-circle mr-1"></i> Post Adjustment
                        </button>
                    </div>
                </form>
            </div>
        </div>

        {{-- Right: Adjustment History --}}
        <div class="col-lg-7">
            <div class="card card-outline card-secondary shadow-sm mb-0">
                <div class="card-header bg-white py-2 px-3">
                    <div class="d-flex flex-wrap justify-content-between align-items-center" style="gap: 8px;">
                        <h6 class="font-weight-bold text-dark mb-0">
                            <i class="fas fa-history text-secondary mr-1"></i> Adjustment History
                        </h6>
                        <div class="d-flex flex-wrap align-items-center" style="gap: 6px;">
                            <form method="GET" action="{{ route('master.loyalty-points.index') }}" class="form-inline mb-0" style="gap: 6px;">
                                <input type="text" name="search" value="{{ $search ?? '' }}" class="form-control form-control-sm" placeholder="Name, phone, remarks..." style="width: 170px;">
                                <select name="type" class="form-control form-control-sm" onchange="this.form.submit()">
                                    <option value="manual" @selected(($filterType ?? 'manual') === 'manual')>Manual Adjustments</option>
                                    <option value="all" @selected(($filterType ?? '') === 'all')>All Loyalty Ledger</option>
                                </select>
                                <button type="submit" class="btn btn-primary btn-sm font-weight-bold"><i class="fas fa-search"></i></button>
                                @if(!empty($search) || request('customer_id') || ($filterType ?? 'manual') !== 'manual')
                                    <a href="{{ route('master.loyalty-points.index') }}" class="btn btn-sm btn-outline-secondary" title="Reset"><i class="fas fa-times"></i></a>
                                @endif
                            </form>
                            <x-table-column-customizer table-key="master.loyalty-points" table-id="loyalty-points-table" button-class="btn btn-sm btn-light border text-secondary" />
                        </div>
                    </div>
                </div>
                <div class="card-body p-0 table-responsive">
                    <table id="loyalty-points-table" class="table table-hover table-sm mb-0" style="font-size: 0.85rem;">
                        <thead class="thead-light">
                            <tr>
                                <th style="width: 45px;">#</th>
                                <th>Date &amp; Time</th>
                                <th>Customer</th>
                                <th class="text-center">Type</th>
                                <th class="text-right">Points</th>
                                <th>Reason / Remarks</th>
                                <th>By</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($adjustments as $index => $row)
                                @php
                                    $isPositive = in_array($row->type, ['Earn', 'Adjustment_Add'], true);
                                    $badgeLabel = match($row->type) {
                                        'Adjustment_Add' => 'Added',
                                        'Adjustment_Deduct' => 'Deducted',
                                        'Earn' => 'Earned',
                                        'Redeem' => 'Redeemed',
                                        default => $row->type,
                                    };
                                @endphp
                                <tr>
                                    <td class="text-muted">{{ ($adjustments->firstItem() ?? 1) + $index }}</td>
                                    <td class="text-nowrap">
                                        <div class="font-weight-bold text-dark">{{ $row->created_at->format('d-m-Y') }}</div>
                                        <small class="text-muted">{{ $row->created_at->format('h:i A') }}</small>
                                    </td>
                                    <td>
                                        <div class="font-weight-bold text-primary">{{ $row->customer?->name ?: 'Customer #'.$row->customer_id }}</div>
                                        <small class="text-muted">{{ $row->customer?->mobile ?: $row->customer?->phone }}</small>
                                    </td>
                                    <td class="text-center">
                                        <span class="badge badge-{{ $isPositive ? 'success' : 'danger' }}">{{ $badgeLabel }}</span>
                                    </td>
                                    <td class="text-right font-weight-bold {{ $isPositive ? 'text-success' : 'text-danger' }}">
                                        {{ $isPositive ? '+' : '-' }}{{ number_format((float) $row->points, 2) }}
                                    </td>
                                    <td><small class="text-dark">{{ $row->remarks }}</small></td>
                                    <td><small class="badge badge-light border">{{ $row->creator?->name ?? 'System' }}</small></td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="7" class="text-center py-5 text-muted">
                                        <i class="fas fa-coins fa-2x mb-2 text-warning"></i><br>
                                        No loyalty point entries found.
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                @if($adjustments->hasPages())
                    <div class="card-footer bg-white py-2 px-3">
                        {{ $adjustments->links() }}
                    </div>
                @endif
            </div>
        </div>
    </div>
</div>
@stop

@push('js')
<script>
$(function () {
    const $custSelect = $('#customer_id');
    if ($custSelect.hasClass('select2-hidden-accessible')) {
        $custSelect.select2('destroy');
    }

    $custSelect.select2({
        theme: 'bootstrap4',
        width: '100%',
        placeholder: 'Search customer by name or mobile...',
        minimumInputLength: 0,
        allowClear: true,
        ajax: {
            url: '{{ route("sales.sales-bills.customer-search") }}',
            dataType: 'json',
            delay: 200,
            data: function (params) {
                return { q: params.term || '' };
            },
            processResults: function (data) {
                const list = Array.isArray(data) ? data : (data.results || []);
                return {
                    results: list.map(function (c) {
                        return { id: c.id, text: c.text || (c.name + (c.mobile ? ' (' + c.mobile + ')' : '')) };
                    })
                };
            },
            cache: true
        }
    });

    $custSelect.on('change', function () {
        const customerId = $(this).val();
        if (!customerId) {
            $('#customer-info-box').addClass('d-none');
            return;
        }

        $.ajax({
            url: "{{ url('master/loyalty-points/customer') }}/" + customerId,
            type: 'GET',
            dataType: 'json',
            success: function (data) {
                $('#info-cust-name').text(data.customer_name || 'Customer');
                $('#info-cust-mobile').text(data.mobile || '');
                $('#info-pts-balance').text(Number(data.balance_points || 0).toFixed(2));
                $('#info-rupee-val').text(Number(data.rupee_value || 0).toFixed(2));

                if (data.is_excluded) {
                    $('#info-loyalty-status').html('<span class="badge badge-danger"><i class="fas fa-ban mr-1"></i>Excluded from Rewards</span>');
                } else if (data.enable_loyalty) {
                    $('#info-loyalty-status').html('<span class="badge badge-success"><i class="fas fa-check mr-1"></i>Loyalty Eligible</span>');
                } else {
                    $('#info-loyalty-status').html('<span class="badge badge-warning"><i class="fas fa-exclamation-triangle mr-1"></i>Category Loyalty Inactive</span>');
                }

                $('#customer-info-box').removeClass('d-none');
            }
        });
    });

    $(document).on('click', '.btn-loyalty-preset', function () {
        $('#points').val($(this).data('pts')).focus();
    });

    if ($custSelect.val()) {
        $custSelect.trigger('change');
    }
});
</script>
@endpush
