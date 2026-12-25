@extends('adminlte::page')

@section('title', 'Item Consumption Lifecycle Auto-Tag')

@section('content_header')
    <div class="d-flex align-items-center justify-content-between flex-wrap">
        <div>
            <h1 class="m-0 font-weight-bold text-dark">
                <i class="fas fa-tags text-primary mr-2"></i>Item Consumption Lifecycle Auto-Tag
            </h1>
            <small class="text-muted">Auto-detect pack weight &amp; care category across SKUs and save in bulk</small>
        </div>
        <a href="{{ route('follow-up-cockpit.index') }}" class="btn btn-outline-secondary btn-sm">
            <i class="fas fa-arrow-left mr-1"></i> Back to Cockpit
        </a>
    </div>
@stop

@section('content')
    @if (session('status'))
        <div class="alert alert-success alert-dismissible fade show">
            <i class="fas fa-check-circle mr-1"></i> {{ session('status') }}
            <button type="button" class="close" data-dismiss="alert">&times;</button>
        </div>
    @endif

    <div class="card shadow-sm">
        <div class="card-header bg-light d-flex justify-content-between align-items-center flex-wrap">
            <form method="GET" action="{{ route('follow-up-cockpit.bulk-classify') }}" class="form-inline">
                <select name="filter" class="form-control form-control-sm mr-2" onchange="this.form.submit()">
                    <option value="untagged" @selected($filter === 'untagged')>Untagged Items Only</option>
                    <option value="tagged" @selected($filter === 'tagged')>Tagged Items</option>
                    <option value="all" @selected($filter === 'all')>All Items</option>
                </select>
                <input type="text" name="search" value="{{ $search }}" class="form-control form-control-sm mr-2" placeholder="Search item name or code…">
                <button type="submit" class="btn btn-sm btn-primary"><i class="fas fa-search mr-1"></i> Filter</button>
            </form>
            <div>
                <button type="button" class="btn btn-sm btn-outline-info" onclick="selectAllSuggestedRows()">
                    <i class="fas fa-magic mr-1"></i> Select Rows With Auto-Suggestion
                </button>
            </div>
        </div>

        <form method="POST" action="{{ route('follow-up-cockpit.bulk-classify.save') }}">
            @csrf
            <div class="table-responsive">
                <table class="table table-hover table-sm mb-0">
                    <thead class="thead-light">
                        <tr>
                            <th style="width: 36px;"><input type="checkbox" onclick="toggleAllApplyBoxes(this)"></th>
                            <th>Item</th>
                            <th>Category</th>
                            <th>Species</th>
                            <th>Weight (g)</th>
                            <th>Default Days</th>
                            <th>Multiply Qty?</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($items as $item)
                            @php
                                $sug = $suggestions[$item->id] ?? [];
                                $catVal = $item->consumption_category ?? ($sug['consumption_category'] ?? '');
                                $spVal = $item->pet_species ?? ($sug['pet_species'] ?? '');
                                $wtVal = $item->pack_weight_grams ?? ($sug['pack_weight_grams'] ?? '');
                                $daysVal = $item->default_cycle_days ?? ($sug['default_cycle_days'] ?? '');
                                $multVal = $item->consumption_category ? $item->multiply_cycle_by_qty : ($sug['multiply_cycle_by_qty'] ?? true);
                                $hasSuggestion = ! empty($sug['consumption_category']);
                            @endphp
                            <tr>
                                <td>
                                    <input type="checkbox"
                                           class="apply-row-cb {{ $hasSuggestion ? 'has-suggestion' : '' }}"
                                           name="items[{{ $item->id }}][apply]"
                                           value="1">
                                </td>
                                <td>
                                    <div class="font-weight-bold text-dark">{{ $item->name }}</div>
                                    <small class="text-muted">
                                        {{ $item->item_code }}
                                        @if ($hasSuggestion && ! $item->consumption_category)
                                            · <span class="badge badge-info">Auto-Suggested</span>
                                        @endif
                                    </small>
                                </td>
                                <td>
                                    <select name="items[{{ $item->id }}][consumption_category]" class="form-control form-control-sm">
                                        <option value="">None</option>
                                        <option value="food" @selected($catVal === 'food')>Food</option>
                                        <option value="acute_medicine" @selected($catVal === 'acute_medicine')>Acute Medicine</option>
                                        <option value="preventive_care" @selected($catVal === 'preventive_care')>Preventive Care</option>
                                        <option value="supplement" @selected($catVal === 'supplement')>Supplement</option>
                                    </select>
                                </td>
                                <td>
                                    <select name="items[{{ $item->id }}][pet_species]" class="form-control form-control-sm">
                                        <option value="">Any</option>
                                        <option value="Dog" @selected($spVal === 'Dog')>Dog</option>
                                        <option value="Cat" @selected($spVal === 'Cat')>Cat</option>
                                        <option value="All" @selected($spVal === 'All')>All</option>
                                    </select>
                                </td>
                                <td style="width: 110px;">
                                    <input type="number" name="items[{{ $item->id }}][pack_weight_grams]" value="{{ $wtVal }}" class="form-control form-control-sm" placeholder="g">
                                </td>
                                <td style="width: 100px;">
                                    <input type="number" name="items[{{ $item->id }}][default_cycle_days]" value="{{ $daysVal }}" class="form-control form-control-sm" placeholder="days">
                                </td>
                                <td style="width: 110px;">
                                    <select name="items[{{ $item->id }}][multiply_cycle_by_qty]" class="form-control form-control-sm">
                                        <option value="1" @selected($multVal)>Yes</option>
                                        <option value="0" @selected(! $multVal)>No</option>
                                    </select>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="7" class="text-center text-muted py-4">No items matched this filter.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <div class="card-footer d-flex justify-content-between align-items-center">
                <div>{{ $items->links() }}</div>
                <button type="submit" class="btn btn-success font-weight-bold">
                    <i class="fas fa-save mr-1"></i> Save Selected Lifecycle Rules
                </button>
            </div>
        </form>
    </div>
@stop

@section('js')
<script>
function toggleAllApplyBoxes(master) {
    document.querySelectorAll('.apply-row-cb').forEach(function (cb) {
        cb.checked = master.checked;
    });
}
function selectAllSuggestedRows() {
    document.querySelectorAll('.apply-row-cb.has-suggestion').forEach(function (cb) {
        cb.checked = true;
    });
}
</script>
@stop
