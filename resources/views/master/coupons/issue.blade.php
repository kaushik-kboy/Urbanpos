@extends('adminlte::page')

@section('title', 'Issue & Send Coupon')

@section('plugins.Select2', true)

@section('css')
<style>
    .badge-orange { background-color: #fd7e14; color: #fff; }
    .shop-cat-pill { cursor: pointer; user-select: none; border: 1.5px solid #dee2e6; border-radius: 8px; padding: 6px 10px; background: #fff; }
    .shop-cat-pill.active { border-color: #28a745; background: #f3fbf5; box-shadow: 0 0 0 1px #28a745; }
</style>
@stop

@section('content_header')
    <div class="d-flex justify-content-between align-items-center">
        <h1><i class="fab fa-whatsapp text-success mr-2"></i> Issue &amp; Send: {{ $coupon->name }}</h1>
        <a href="{{ route('master.coupons.index') }}" class="btn btn-default">Back to Coupons</a>
    </div>
@stop

@section('content')
    @if(session('status'))
        <div class="alert alert-success">{{ session('status') }}</div>
    @endif
    @if($errors->any())
        <div class="alert alert-danger">{{ $errors->first() }}</div>
    @endif

    <div class="card card-success card-outline">
        <div class="card-body">
            <form method="POST" action="{{ route('master.coupons.issue', $coupon) }}">
                @csrf
                <div class="row">
                    <div class="col-md-5 form-group">
                        <label class="font-weight-bold">Select Specific Customer(s)</label>
                        <select name="customer_ids[]" id="issue-customers" class="form-control" multiple></select>
                        <small class="text-muted">Search by name or mobile. Customers marked "Exclude from Rewards" are skipped.</small>
                    </div>
                    <div class="col-md-4 form-group">
                        <label class="font-weight-bold">OR Customer Category (e.g. Retail)</label>
                        <select name="customer_category_id" class="form-control">
                            <option value="">-- Select Customer Category --</option>
                            @foreach($categories as $cat)
                                <option value="{{ $cat->id }}">{{ $cat->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-3 form-group d-flex align-items-end">
                        <div class="custom-control custom-checkbox mb-2">
                            <input type="checkbox" class="custom-control-input" id="send_whatsapp" name="send_whatsapp" value="1" checked>
                            <label class="custom-control-label font-weight-bold" for="send_whatsapp">Send WhatsApp</label>
                        </div>
                    </div>
                </div>

                <div class="border rounded p-2 bg-light mb-3">
                    <label class="font-weight-bold small mb-2 d-block">
                        <i class="fas fa-shopping-bag text-primary mr-1"></i> OR Filter &amp; Send by Shopping Category (Follow-Up Band)
                    </label>
                    <div class="d-flex flex-wrap" style="gap: 8px;">
                        @foreach($shoppingCategoryBands ?? [] as $bandKey => $band)
                            <label class="shop-cat-pill mb-0 d-flex align-items-center">
                                <input type="checkbox" name="shopping_categories[]" value="{{ $bandKey }}" class="mr-2 issue-shop-cat-cb">
                                <span class="badge {{ $band['color'] ?? 'badge-secondary' }} mr-1">{{ $band['label'] ?? $bandKey }}</span>
                                <small class="text-muted font-weight-bold">({{ $band['range_label'] ?? '' }})</small>
                            </label>
                        @endforeach
                    </div>
                </div>

                <button type="submit" class="btn btn-success font-weight-bold">
                    <i class="fab fa-whatsapp mr-1"></i> Generate &amp; Send Coupons
                </button>
            </form>
        </div>
    </div>

    <div class="card">
        <div class="card-header"><h5 class="mb-0">Recently Issued ({{ $recentIssued->count() }})</h5></div>
        <div class="card-body table-responsive p-0">
            <table class="table table-sm table-striped mb-0">
                <thead>
                    <tr>
                        <th>Code</th>
                        <th>Customer</th>
                        <th>Status</th>
                        <th>Expires</th>
                        <th>WhatsApp</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($recentIssued as $cc)
                        <tr>
                            <td><code>{{ $cc->unique_code }}</code></td>
                            <td>{{ $cc->customer?->name }} ({{ $cc->customer?->mobile ?: $cc->customer?->phone }})</td>
                            <td>
                                <span class="badge badge-{{ $cc->status === 'active' ? 'success' : ($cc->status === 'used' ? 'primary' : 'secondary') }}">
                                    {{ strtoupper($cc->status) }}
                                </span>
                            </td>
                            <td>{{ $cc->expires_at?->format('d M Y') ?: 'No Expiry' }}</td>
                            <td>
                                @if($cc->whatsapp_sent_at)
                                    <span class="text-success small">Sent {{ $cc->whatsapp_sent_at->format('d M H:i') }}</span>
                                @elseif($cc->whatsapp_error)
                                    <span class="text-danger small">{{ $cc->whatsapp_error }}</span>
                                @else
                                    <span class="text-muted small">Not sent</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="text-center text-muted py-3">No coupons issued yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
@stop

@section('js')
<script>
$(function () {
    $(document).on('change', '.issue-shop-cat-cb', function () {
        $(this).closest('.shop-cat-pill').toggleClass('active', $(this).is(':checked'));
    });

    $('#issue-customers').select2({
        theme: 'bootstrap4',
        width: '100%',
        placeholder: 'Search customer name or mobile...',
        ajax: {
            url: '{{ route("sales.sales-bills.customer-search") }}',
            dataType: 'json',
            delay: 250,
            data: function (params) { return { q: params.term }; },
            processResults: function (data) {
                return {
                    results: (data.results || data || []).map(function (c) {
                        return { id: c.id, text: c.text || (c.name + (c.mobile ? ' (' + c.mobile + ')' : '')) };
                    })
                };
            }
        }
    });
});
</script>
@stop
