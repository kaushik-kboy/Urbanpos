@if($errors->any())
    <div class="alert alert-danger">
        <ul class="mb-0">
            @foreach($errors->all() as $err)
                <li>{{ $err }}</li>
            @endforeach
        </ul>
    </div>
@endif

<div class="row">
    <div class="col-md-3 form-group">
        <label class="font-weight-bold">Branch</label>
        <select name="branch_id" class="form-control">
            <option value="">All Branches</option>
            @foreach($branches as $bId => $bName)
                <option value="{{ $bId }}" @selected((string) old('branch_id', $coupon->branch_id ?? '') === (string) $bId)>{{ $bName }}</option>
            @endforeach
        </select>
    </div>
    <div class="col-md-4 form-group">
        <label class="font-weight-bold">Campaign Name <span class="text-danger">*</span></label>
        <input type="text" name="name" value="{{ old('name', $coupon->name ?? '') }}" class="form-control" required placeholder="e.g. 2nd Visit Comeback ₹150 Off">
    </div>
    <div class="col-md-2 form-group">
        <label class="font-weight-bold">Code Prefix <span class="text-danger">*</span></label>
        <input type="text" name="code_prefix" value="{{ old('code_prefix', $coupon->code_prefix ?? 'PET150') }}" class="form-control text-uppercase" required>
    </div>
    <div class="col-md-2 form-group">
        <label class="font-weight-bold">Channel</label>
        <select name="channel" class="form-control">
            @foreach(['both' => 'Both (Retail + Spa)', 'retail' => 'Retail Only', 'spa' => 'Pet Spa Only'] as $k => $lbl)
                <option value="{{ $k }}" @selected(old('channel', $coupon->channel ?? 'both') === $k)>{{ $lbl }}</option>
            @endforeach
        </select>
    </div>
    <div class="col-md-1 form-group">
        <label class="font-weight-bold">Days <span class="text-danger">*</span></label>
        <input type="number" name="valid_days" min="1" max="365" value="{{ old('valid_days', $coupon->valid_days ?? 20) }}" class="form-control" required>
    </div>
</div>

<div class="row">
    <div class="col-md-3 form-group">
        <label class="font-weight-bold">Coupon Scope</label>
        <select name="scope" id="coupon-scope" class="form-control">
            @foreach(['bill' => 'Total Bill-Wise', 'item' => 'Specific Item(s)', 'brand' => 'Specific Brand(s)', 'category' => 'Specific Category'] as $k => $lbl)
                <option value="{{ $k }}" @selected(old('scope', $coupon->scope ?? 'bill') === $k)>{{ $lbl }}</option>
            @endforeach
        </select>
    </div>
    <div class="col-md-3 form-group">
        <label class="font-weight-bold">Discount Type</label>
        <select name="discount_type" class="form-control">
            <option value="flat" @selected(old('discount_type', $coupon->discount_type ?? 'flat') === 'flat')>Flat Amount (₹)</option>
            <option value="percent" @selected(old('discount_type', $coupon->discount_type ?? 'flat') === 'percent')>Percentage (%)</option>
        </select>
    </div>
    <div class="col-md-2 form-group">
        <label class="font-weight-bold">Discount Value <span class="text-danger">*</span></label>
        <input type="number" step="0.01" min="0.01" name="discount_value" value="{{ old('discount_value', $coupon->discount_value ?? '') }}" class="form-control" required>
    </div>
    <div class="col-md-2 form-group">
        <label class="font-weight-bold">Max Cap (₹)</label>
        <input type="number" step="0.01" min="0" name="max_discount_cap" value="{{ old('max_discount_cap', $coupon->max_discount_cap ?? '') }}" class="form-control" placeholder="Optional">
    </div>
    <div class="col-md-2 form-group">
        <label class="font-weight-bold">Min Bill (₹)</label>
        <input type="number" step="0.01" min="0" name="min_bill_amount" value="{{ old('min_bill_amount', $coupon->min_bill_amount ?? 0) }}" class="form-control">
    </div>
</div>

<div class="row">
    <div class="col-md-4 form-group">
        <label class="font-weight-bold">Auto-Trigger Rule</label>
        <select name="trigger_type" class="form-control">
            @foreach([
                'manual' => 'Manual / Admin Issue Only',
                'first_visit' => 'New Customer (1st Visit)',
                'second_visit' => '2nd Visit Comeback (After 1st Bill)',
                'spa_cross_sell' => 'Retail ↔ Spa Cross-Sell',
                'followup_cycle' => '30 / 45 Day Refill Cycle',
                'inactive_winback' => '60+ Days Inactive Win-Back',
                'pet_birthday' => 'Pet Birthday Wish + Offer',
            ] as $k => $lbl)
                <option value="{{ $k }}" @selected(old('trigger_type', $coupon->trigger_type ?? 'manual') === $k)>{{ $lbl }}</option>
            @endforeach
        </select>
    </div>
    <div class="col-md-2 form-group">
        <label class="font-weight-bold">Trigger Min Bill</label>
        <input type="number" step="0.01" min="0" name="trigger_min_bill" value="{{ old('trigger_min_bill', $coupon->trigger_min_bill ?? '') }}" class="form-control" placeholder="e.g. 2000">
    </div>
    <div class="col-md-2 form-group">
        <label class="font-weight-bold">Cycle Days</label>
        <input type="number" min="1" max="365" name="target_followup_days" value="{{ old('target_followup_days', $coupon->target_followup_days ?? '') }}" class="form-control" placeholder="30 or 45">
    </div>
    <div class="col-md-2 form-group">
        <label class="font-weight-bold">Starts At</label>
        <input type="text" name="starts_at" id="starts_at" value="{{ old('starts_at', isset($coupon) && $coupon->starts_at ? $coupon->starts_at->format('d-m-Y') : '') }}" class="form-control datepicker font-weight-bold" placeholder="DD-MM-YYYY (e.g. 10042026)" data-date-format="d-m-Y" autocomplete="off">
    </div>
    <div class="col-md-2 form-group">
        <label class="font-weight-bold">Ends At</label>
        <input type="text" name="ends_at" id="ends_at" value="{{ old('ends_at', isset($coupon) && $coupon->ends_at ? $coupon->ends_at->format('d-m-Y') : '') }}" class="form-control datepicker font-weight-bold" placeholder="DD-MM-YYYY (e.g. 10042026)" data-date-format="d-m-Y" autocomplete="off">
    </div>
</div>

<!-- POS / SalesBill Style Item, Brand & Category Target Picker -->
<div class="card card-outline card-info mb-3 shadow-none border">
    <div class="card-header py-2 bg-light d-flex justify-content-between align-items-center flex-wrap" style="gap: 8px;">
        <h6 class="m-0 font-weight-bold text-dark">
            <i class="fas fa-bullseye text-info mr-1"></i> Coupon Target &amp; Exclusion Rules
        </h6>
        <small class="text-muted">Search items by <strong>Code, Barcode, or Name</strong> just like POS / Sales Bill.</small>
    </div>
    <div class="card-body p-3">
        <div class="row">
            <!-- Include Items (POS / Sales Bill Table Format) -->
            <div class="col-md-12 form-group mb-3" id="coupon-include-items-wrap">
                <label class="font-weight-bold">
                    Include Items <span class="badge badge-info ml-1">If Item-wise Scope</span>
                </label>
                <select id="coupon-include-item-picker" class="form-control coupon-item-ajax-picker" data-target-table="#coupon-included-items-tbody" data-input-name="included_item_ids[]"></select>
                <div class="table-responsive mt-2 border rounded">
                    <table class="table table-sm table-bordered table-hover mb-0" style="font-size: 0.84rem;">
                        <thead class="thead-light">
                            <tr>
                                <th style="width: 140px;">Code / Barcode</th>
                                <th>Item Description</th>
                                <th style="width: 160px;">Brand</th>
                                <th class="text-right" style="width: 100px;">MRP (₹)</th>
                                <th class="text-center" style="width: 70px;">Remove</th>
                            </tr>
                        </thead>
                        <tbody id="coupon-included-items-tbody">
                            @forelse($selectedIncludedItemsData ?? [] as $it)
                                <tr data-item-id="{{ $it['id'] }}">
                                    <td class="font-weight-bold text-nowrap">{{ $it['item_code'] }}</td>
                                    <td class="font-weight-bold">
                                        {{ $it['name'] }}
                                        <input type="hidden" name="included_item_ids[]" value="{{ $it['id'] }}">
                                    </td>
                                    <td>{{ $it['brand'] }}</td>
                                    <td class="text-right">₹{{ $it['mrp'] }}</td>
                                    <td class="text-center">
                                        <button type="button" class="btn btn-xs btn-outline-danger btn-remove-coupon-item" title="Remove"><i class="fas fa-times"></i></button>
                                    </td>
                                </tr>
                            @empty
                                <tr class="empty-target-row"><td colspan="5" class="text-center text-muted small py-2">No specific items selected. Search above to add items.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- Include Brands & Include Categories -->
            <div class="col-md-6 form-group mb-3" id="coupon-include-brands-wrap">
                <label class="font-weight-bold">
                    Include Brands <span class="badge badge-info ml-1">If Brand-wise Scope</span>
                </label>
                <select name="included_brand_ids[]" class="form-control select2" multiple data-placeholder="Search & select brands...">
                    @foreach($brands as $id => $name)
                        <option value="{{ $id }}" @selected(in_array($id, old('included_brand_ids', $selectedIncludedBrands)))>{{ $name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-6 form-group mb-3" id="coupon-include-categories-wrap">
                <label class="font-weight-bold">
                    Include Categories <span class="badge badge-info ml-1">If Category-wise Scope</span>
                </label>
                <select name="included_category_ids[]" class="form-control select2" multiple data-placeholder="Search & select categories...">
                    @foreach($categories as $id => $name)
                        <option value="{{ $id }}" @selected(in_array($id, old('included_category_ids', $selectedIncludedCategories)))>{{ $name }}</option>
                    @endforeach
                </select>
            </div>

            <!-- Excluded Items (POS / Sales Bill Table Format) -->
            <div class="col-md-12 form-group mb-3">
                <label class="font-weight-bold text-danger">
                    Excluded Items <span class="badge badge-danger ml-1">Coupon Will Skip These</span>
                </label>
                <select id="coupon-exclude-item-picker" class="form-control coupon-item-ajax-picker" data-target-table="#coupon-excluded-items-tbody" data-input-name="excluded_item_ids[]"></select>
                <div class="table-responsive mt-2 border rounded">
                    <table class="table table-sm table-bordered table-hover mb-0" style="font-size: 0.84rem;">
                        <thead class="thead-light">
                            <tr>
                                <th style="width: 140px;">Code / Barcode</th>
                                <th>Item Description</th>
                                <th style="width: 160px;">Brand</th>
                                <th class="text-right" style="width: 100px;">MRP (₹)</th>
                                <th class="text-center" style="width: 70px;">Remove</th>
                            </tr>
                        </thead>
                        <tbody id="coupon-excluded-items-tbody">
                            @forelse($selectedExcludedItemsData ?? [] as $it)
                                <tr data-item-id="{{ $it['id'] }}">
                                    <td class="font-weight-bold text-nowrap">{{ $it['item_code'] }}</td>
                                    <td class="font-weight-bold">
                                        {{ $it['name'] }}
                                        <input type="hidden" name="excluded_item_ids[]" value="{{ $it['id'] }}">
                                    </td>
                                    <td>{{ $it['brand'] }}</td>
                                    <td class="text-right">₹{{ $it['mrp'] }}</td>
                                    <td class="text-center">
                                        <button type="button" class="btn btn-xs btn-outline-danger btn-remove-coupon-item" title="Remove"><i class="fas fa-times"></i></button>
                                    </td>
                                </tr>
                            @empty
                                <tr class="empty-target-row"><td colspan="5" class="text-center text-muted small py-2">No excluded items. Search above to skip specific items.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- Excluded Brands -->
            <div class="col-md-12 form-group mb-0">
                <label class="font-weight-bold text-danger">Excluded Brands <span class="badge badge-danger ml-1">Coupon Will Skip These</span></label>
                <select name="excluded_brand_ids[]" class="form-control select2" multiple data-placeholder="Search & select brands to exclude...">
                    @foreach($brands as $id => $name)
                        <option value="{{ $id }}" @selected(in_array($id, old('excluded_brand_ids', $selectedExcludedBrands)))>{{ $name }}</option>
                    @endforeach
                </select>
            </div>
        </div>
    </div>
</div>

<div class="form-group">
    <label class="font-weight-bold">WhatsApp Message Template</label>
    <textarea name="whatsapp_template" rows="3" class="form-control" placeholder="Hi {customer_name}! Use code {coupon_code} for {discount} OFF on bills above {min_bill}. Valid till {expiry_date}.">{{ old('whatsapp_template', $coupon->whatsapp_template ?? '') }}</textarea>
    <small class="text-muted">Placeholders: <code>{customer_name}</code>, <code>{pet_name}</code>, <code>{coupon_code}</code>, <code>{discount}</code>, <code>{min_bill}</code>, <code>{expiry_date}</code></small>
</div>

<div class="row mb-3">
    <div class="col-md-4">
        <div class="custom-control custom-checkbox">
            <input type="checkbox" class="custom-control-input" id="allow_with_loyalty" name="allow_with_loyalty" value="1" @checked(old('allow_with_loyalty', $coupon->allow_with_loyalty ?? false))>
            <label class="custom-control-label font-weight-bold" for="allow_with_loyalty">Allow combining with Reward Points</label>
        </div>
    </div>
    <div class="col-md-4">
        <div class="custom-control custom-checkbox">
            <input type="checkbox" class="custom-control-input" id="is_active" name="is_active" value="1" @checked(old('is_active', $coupon->is_active ?? true))>
            <label class="custom-control-label font-weight-bold" for="is_active">Active</label>
        </div>
    </div>
</div>

<button type="submit" class="btn btn-primary font-weight-bold"><i class="fas fa-save mr-1"></i> Save Coupon</button>
<a href="{{ route('master.coupons.index') }}" class="btn btn-default ml-2">Cancel</a>

@push('js')
<script>
$(function () {
    const escapeCouponHtml = (str) => String(str || '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');

    $('.coupon-item-ajax-picker').each(function () {
        const $picker = $(this);
        const targetSelector = $picker.data('target-table');
        const inputName = $picker.data('input-name');

        $picker.select2({
            width: '100%',
            placeholder: 'Type Item Code, Barcode, or Name (e.g. 7550 or Royal Canin)...',
            allowClear: true,
            minimumInputLength: 0,
            ajax: {
                url: '{{ route("master.coupons.search-targets") }}',
                dataType: 'json',
                delay: 250,
                data: function (params) {
                    return { type: 'item', q: params.term || '' };
                },
                processResults: function (data) {
                    return { results: data.results || [] };
                },
                cache: true
            },
            templateResult: function (item) {
                if (!item.id) return item.text;
                const code = escapeCouponHtml(item.item_code || '');
                const name = escapeCouponHtml(item.name || item.text);
                const brand = escapeCouponHtml(item.brand || '—');
                const mrp = escapeCouponHtml(item.mrp || '0.00');
                return $(`
                    <div class="d-flex justify-content-between align-items-center py-1">
                        <div>
                            <span class="badge badge-secondary mr-1">${code}</span>
                            <strong>${name}</strong>
                            <small class="text-muted ml-1">(${brand})</small>
                        </div>
                        <span class="badge badge-light border text-success font-weight-bold">MRP ₹${mrp}</span>
                    </div>
                `);
            }
        });

        $picker.on('select2:select', function (e) {
            const item = e.params.data;
            const $tbody = $(targetSelector);
            $picker.val(null).trigger('change');
            if (!item || !item.id) return;
            if ($tbody.find(`tr[data-item-id="${item.id}"]`).length > 0) return;

            $tbody.find('tr.empty-target-row').remove();
            const rowHtml = `
                <tr data-item-id="${item.id}">
                    <td class="font-weight-bold text-nowrap">${escapeCouponHtml(item.item_code || item.id)}</td>
                    <td class="font-weight-bold">
                        ${escapeCouponHtml(item.name)}
                        <input type="hidden" name="${inputName}" value="${item.id}">
                    </td>
                    <td>${escapeCouponHtml(item.brand || '—')}</td>
                    <td class="text-right">₹${escapeCouponHtml(item.mrp || '0.00')}</td>
                    <td class="text-center">
                        <button type="button" class="btn btn-xs btn-outline-danger btn-remove-coupon-item" title="Remove"><i class="fas fa-times"></i></button>
                    </td>
                </tr>
            `;
            $tbody.append(rowHtml);
        });
    });

    $(document).on('click', '.btn-remove-coupon-item', function () {
        const $tbody = $(this).closest('tbody');
        $(this).closest('tr').remove();
        if ($tbody.find('tr[data-item-id]').length === 0) {
            const emptyMsg = $tbody.is('#coupon-included-items-tbody')
                ? 'No specific items selected. Search above to add items.'
                : 'No excluded items. Search above to skip specific items.';
            $tbody.append(`<tr class="empty-target-row"><td colspan="5" class="text-center text-muted small py-2">${emptyMsg}</td></tr>`);
        }
    });

    function syncCouponScopeHighlights() {
        const scope = $('#coupon-scope').val();
        $('#coupon-include-items-wrap').toggleClass('border border-info rounded p-2 bg-light', scope === 'item');
        $('#coupon-include-brands-wrap').toggleClass('border border-info rounded p-2 bg-light', scope === 'brand');
        $('#coupon-include-categories-wrap').toggleClass('border border-info rounded p-2 bg-light', scope === 'category');
    }
    $('#coupon-scope').on('change', syncCouponScopeHighlights);
    syncCouponScopeHighlights();
});
</script>
@endpush
