@extends('adminlte::page')

@section('title', 'Coupons & WhatsApp Offers')

@section('css')
<style>.badge-orange { background-color: #fd7e14; color: #fff; }</style>
@stop

@section('content_header')
    <div class="d-flex justify-content-between align-items-center">
        <h1><i class="fas fa-ticket-alt text-primary mr-2"></i> Coupons &amp; WhatsApp Offers</h1>
        <div>
            <a href="{{ route('master.loyalty-programs.index') }}" class="btn btn-outline-primary mr-2">
                <i class="fas fa-award mr-1"></i> Loyalty Programs
            </a>
            <a href="{{ route('master.coupons.create') }}" class="btn btn-primary">
                <i class="fas fa-plus mr-1"></i> Create Coupon
            </a>
        </div>
    </div>
@stop

@section('content')
    @if(session('status'))
        <div class="alert alert-success alert-dismissible fade show">
            {{ session('status') }}
            <button type="button" class="close" data-dismiss="alert">&times;</button>
        </div>
    @endif

    <div class="card card-primary card-outline">
        <div class="card-header">
            <form method="GET" action="{{ route('master.coupons.index') }}" class="form-inline">
                <input type="text" name="search" value="{{ $search }}" class="form-control form-control-sm mr-2" placeholder="Search coupon or code...">
                <select name="branch_id" class="form-control form-control-sm mr-2">
                    <option value="">All Branches</option>
                    @foreach($branches as $bId => $bName)
                        <option value="{{ $bId }}" @selected((string) ($branchId ?? '') === (string) $bId)>{{ $bName }}</option>
                    @endforeach
                </select>
                <button type="submit" class="btn btn-sm btn-primary mr-1">Search</button>
                <a href="{{ route('master.coupons.index') }}" class="btn btn-sm btn-default">Reset</a>
            </form>
        </div>
        <div class="card-body table-responsive p-0">
            <table class="table table-hover table-striped mb-0">
                <thead class="bg-light">
                    <tr>
                        <th>Name</th>
                        <th>Prefix</th>
                        <th>Scope &amp; Channel</th>
                        <th>Discount</th>
                        <th>Min Bill</th>
                        <th>Trigger</th>
                        <th>Issued / Used</th>
                        <th>Status</th>
                        <th class="text-right">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($coupons as $c)
                        <tr>
                            <td class="font-weight-bold">
                                {{ $c->name }}
                                <div class="small text-muted">{{ $c->branch?->name ?? 'All Branches' }}</div>
                            </td>
                            <td><code>{{ $c->code_prefix }}</code></td>
                            <td>
                                <span class="badge badge-info text-uppercase">{{ $c->scope }}</span>
                                <span class="badge badge-secondary text-uppercase">{{ $c->channel }}</span>
                            </td>
                            <td class="font-weight-bold text-success">{{ $c->formattedDiscount() }}</td>
                            <td>₹ {{ number_format($c->min_bill_amount, 0) }}</td>
                            <td>
                                <span class="badge badge-light border">{{ $triggerOptions[$c->trigger_type] ?? $c->trigger_type }}</span>
                                @if($c->trigger_type === 'shopping_category' && !empty($c->target_shopping_categories))
                                    <div class="mt-1 d-flex flex-wrap" style="gap: 3px;">
                                        @foreach((array) $c->target_shopping_categories as $scKey)
                                            @php $bandColor = $shoppingCategoryBands[$scKey]['color'] ?? 'badge-secondary'; @endphp
                                            <span class="badge {{ $bandColor }}">{{ $scKey }}</span>
                                        @endforeach
                                    </div>
                                @endif
                            </td>
                            <td>{{ $c->issued_count }} / <strong class="text-primary">{{ $c->used_count }}</strong></td>
                            <td>
                                @if($c->is_active)
                                    <span class="badge badge-success">Active</span>
                                @else
                                    <span class="badge badge-secondary">Inactive</span>
                                @endif
                            </td>
                            <td class="text-right text-nowrap">
                                <a href="{{ route('master.coupons.issue-form', $c) }}" class="btn btn-xs btn-success mr-1" title="Issue & Send WhatsApp">
                                    <i class="fab fa-whatsapp mr-1"></i> Issue / Send
                                </a>
                                <a href="{{ route('master.coupons.edit', $c) }}" class="btn btn-xs btn-outline-primary mr-1" title="Edit">
                                    <i class="fas fa-edit"></i>
                                </a>
                                <form action="{{ route('master.coupons.destroy', $c) }}" method="POST" class="d-inline" onsubmit="return confirm('Deactivate this coupon?')">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="btn btn-xs btn-outline-danger"><i class="fas fa-ban"></i></button>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="9" class="text-center text-muted py-4">No coupons created yet. Click <strong>Create Coupon</strong> to start.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="card-footer">{{ $coupons->links() }}</div>
    </div>
@stop
