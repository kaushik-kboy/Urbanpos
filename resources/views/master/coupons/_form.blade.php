@if($errors->any())
    <div class="alert alert-danger shadow-sm">
        <ul class="mb-0 pl-3">
            @foreach($errors->all() as $err)
                <li>{{ $err }}</li>
            @endforeach
        </ul>
    </div>
@endif

{{-- CARD 1: Campaign, Discount & Schedule --}}
<div class="card card-outline card-primary mb-3 shadow-sm">
    <div class="card-header bg-white py-2 px-3 d-flex justify-content-between align-items-center">
        <h6 class="m-0 font-weight-bold text-primary">
            <i class="fas fa-ticket-alt mr-1"></i> Campaign, Discount &amp; Schedule
        </h6>
        <small class="text-muted">Fields marked <span class="text-danger">*</span> are required</small>
    </div>
    <div class="card-body p-3">
        <div class="row">
            <div class="col-md-3 col-sm-6 form-group mb-2">
                <label class="font-weight-bold small mb-1">Branch</label>
                <select name="branch_id" class="form-control form-control-sm">
                    <option value="">All Branches</option>
                    @foreach($branches as $bId => $bName)
                        <option value="{{ $bId }}" @selected((string) old('branch_id', $coupon->branch_id ?? '') === (string) $bId)>{{ $bName }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-4 col-sm-6 form-group mb-2">
                <label class="font-weight-bold small mb-1">Campaign Name <span class="text-danger">*</span></label>
                <input type="text" name="name" value="{{ old('name', $coupon->name ?? '') }}" class="form-control form-control-sm" required placeholder="e.g. 2nd Visit Comeback ₹150 Off">
            </div>
            <div class="col-md-2 col-sm-4 form-group mb-2">
                <label class="font-weight-bold small mb-1">Code Prefix <span class="text-danger">*</span></label>
                <input type="text" name="code_prefix" value="{{ old('code_prefix', $coupon->code_prefix ?? 'PET150') }}" class="form-control form-control-sm text-uppercase font-weight-bold" required>
            </div>
            <div class="col-md-2 col-sm-4 form-group mb-2">
                <label class="font-weight-bold small mb-1">Channel</label>
                <select name="channel" class="form-control form-control-sm">
                    @foreach(['both' => 'Both (Retail + Spa)', 'retail' => 'Retail Only', 'spa' => 'Pet Spa Only'] as $k => $lbl)
                        <option value="{{ $k }}" @selected(old('channel', $coupon->channel ?? 'both') === $k)>{{ $lbl }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-1 col-sm-4 form-group mb-2">
                <label class="font-weight-bold small mb-1">Days <span class="text-danger">*</span></label>
                <input type="number" name="valid_days" min="1" max="365" value="{{ old('valid_days', $coupon->valid_days ?? 20) }}" class="form-control form-control-sm" required>
            </div>
        </div>

        <div class="row mt-1">
            <div class="col-md-3 col-sm-6 form-group mb-2">
                <label class="font-weight-bold small mb-1">Coupon Scope</label>
                <select name="scope" id="coupon-scope" class="form-control form-control-sm font-weight-bold">
                    @foreach(['bill' => 'Total Bill-Wise', 'item' => 'Specific Item(s)', 'brand' => 'Specific Brand(s)', 'category' => 'Specific Category'] as $k => $lbl)
                        <option value="{{ $k }}" @selected(old('scope', $coupon->scope ?? 'bill') === $k)>{{ $lbl }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-3 col-sm-6 form-group mb-2">
                <label class="font-weight-bold small mb-1">Discount Type</label>
                <select name="discount_type" id="coupon-discount-type" class="form-control form-control-sm">
                    <option value="flat" @selected(old('discount_type', $coupon->discount_type ?? 'flat') === 'flat')>Flat Amount (₹)</option>
                    <option value="percent" @selected(old('discount_type', $coupon->discount_type ?? 'flat') === 'percent')>Percentage (%)</option>
                </select>
            </div>
            <div class="col-md-2 col-sm-4 form-group mb-2">
                <label class="font-weight-bold small mb-1">Discount Value <span class="text-danger">*</span></label>
                <input type="number" step="0.01" min="0.01" name="discount_value" value="{{ old('discount_value', $coupon->discount_value ?? '') }}" class="form-control form-control-sm font-weight-bold" required placeholder="e.g. 150">
            </div>
            <div class="col-md-2 col-sm-4 form-group mb-2">
                <label class="font-weight-bold small mb-1">Max Cap (₹)</label>
                <input type="number" step="0.01" min="0" name="max_discount_cap" value="{{ old('max_discount_cap', $coupon->max_discount_cap ?? '') }}" class="form-control form-control-sm" placeholder="Optional">
            </div>
            <div class="col-md-2 col-sm-4 form-group mb-2">
                <label class="font-weight-bold small mb-1">Min Bill (₹)</label>
                <input type="number" step="0.01" min="0" name="min_bill_amount" value="{{ old('min_bill_amount', $coupon->min_bill_amount ?? 0) }}" class="form-control form-control-sm">
            </div>
        </div>

        <div class="row mt-1">
            <div class="col-md-4 col-sm-6 form-group mb-0">
                <label class="font-weight-bold small mb-1">Auto-Trigger Rule</label>
                <select name="trigger_type" id="coupon-trigger-type" class="form-control form-control-sm">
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
            <div class="col-md-2 col-sm-6 form-group mb-0">
                <label class="font-weight-bold small mb-1">Trigger Min Bill</label>
                <input type="number" step="0.01" min="0" name="trigger_min_bill" value="{{ old('trigger_min_bill', $coupon->trigger_min_bill ?? '') }}" class="form-control form-control-sm" placeholder="e.g. 2000">
            </div>
            <div class="col-md-2 col-sm-4 form-group mb-0">
                <label class="font-weight-bold small mb-1">Cycle Days</label>
                <input type="number" min="1" max="365" name="target_followup_days" value="{{ old('target_followup_days', $coupon->target_followup_days ?? '') }}" class="form-control form-control-sm" placeholder="30 or 45">
            </div>
            <div class="col-md-2 col-sm-4 form-group mb-0">
                <label class="font-weight-bold small mb-1">Starts At</label>
                <input type="text" name="starts_at" id="starts_at" value="{{ old('starts_at', isset($coupon) && $coupon->starts_at ? $coupon->starts_at->format('d-m-Y') : '') }}" class="form-control form-control-sm datepicker font-weight-bold" placeholder="DD-MM-YYYY" data-date-format="d-m-Y" autocomplete="off">
            </div>
            <div class="col-md-2 col-sm-4 form-group mb-0">
                <label class="font-weight-bold small mb-1">Ends At</label>
                <input type="text" name="ends_at" id="ends_at" value="{{ old('ends_at', isset($coupon) && $coupon->ends_at ? $coupon->ends_at->format('d-m-Y') : '') }}" class="form-control form-control-sm datepicker font-weight-bold" placeholder="DD-MM-YYYY" data-date-format="d-m-Y" autocomplete="off">
            </div>
        </div>
    </div>
</div>

{{-- CARD 2: POS / SalesBill Style Target Scope & Exclusions --}}
<div class="card card-outline card-info mb-3 shadow-sm">
    <div class="card-header py-2 px-3 bg-white d-flex justify-content-between align-items-center flex-wrap" style="gap: 8px;">
        <h6 class="m-0 font-weight-bold text-info">
            <i class="fas fa-bullseye mr-1"></i> Coupon Target &amp; Exclusion Rules
        </h6>
        <small class="text-muted">Search items by <strong>Item Code, Barcode, or Name</strong> just like POS / Sales Bill.</small>
    </div>
    <div class="card-body p-3">
        {{-- Scope: Total Bill-Wise Hint --}}
        <div id="coupon-bill-scope-banner" class="alert alert-light border py-2 px-3 mb-3 d-none">
            <i class="fas fa-check-circle text-success mr-1"></i>
            <strong>Total Bill-Wise Scope:</strong> Coupon applies to all eligible items in the bill automatically (except any Excluded Items / Brands added below). Change <em>Coupon Scope</em> above if you want Item, Brand, or Category specific targeting.
        </div>

        {{-- Scope: Specific Item(s) --}}
        <div id="coupon-include-items-wrap" class="mb-3 pb-2 border-bottom">
            <label class="font-weight-bold small mb-1 text-dark">
                <i class="fas fa-box-open text-info mr-1"></i> Include Items <span class="badge badge-info ml-1">Item-wise Target</span>
            </label>
            <select id="coupon-include-item-picker" class="form-control form-control-sm coupon-item-ajax-picker" data-target-table="#coupon-included-items-tbody" data-input-name="included_item_ids[]"></select>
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
                            <tr class="empty-target-row"><td colspan="5" class="text-center text-muted small py-2">No items added yet. Search by Code / Barcode / Name above.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>

        {{-- Scope: Specific Brand(s) / Category --}}
        @php
            $incBrandIds = array_map('intval', (array) old('included_brand_ids', $selectedIncludedBrands));
            $excBrandIds = array_map('intval', (array) old('excluded_brand_ids', $selectedExcludedBrands));
        @endphp
        <div class="row">
            <div class="col-md-12 form-group mb-3" id="coupon-include-brands-wrap">
                <label class="font-weight-bold small mb-1 text-dark">
                    <i class="fas fa-tags text-info mr-1"></i> Include Brands <span class="badge badge-info ml-1">Brand-wise Target</span>
                </label>
                <select name="included_brand_ids[]" class="form-control coupon-brand-ajax-picker" multiple data-placeholder="Search Brand Name, Item Name, or Item Code &amp; press Enter...">
                    @foreach($brands as $id => $name)
                        @if(in_array((int) $id, $incBrandIds, true))
                            <option value="{{ $id }}" selected>{{ $name }}</option>
                        @endif
                    @endforeach
                </select>
            </div>
            <div class="col-md-12 form-group mb-3" id="coupon-include-categories-wrap">
                <label class="font-weight-bold small mb-1 text-dark">
                    <i class="fas fa-layer-group text-info mr-1"></i> Include Categories <span class="badge badge-info ml-1">Category-wise Target</span>
                </label>
                <select name="included_category_ids[]" class="form-control select2" multiple data-placeholder="Search &amp; select categories...">
                    @foreach($categories as $id => $name)
                        <option value="{{ $id }}" @selected(in_array($id, old('included_category_ids', $selectedIncludedCategories)))>{{ $name }}</option>
                    @endforeach
                </select>
            </div>
        </div>

        {{-- Exclusions (Always Available) --}}
        <div class="row">
            <div class="col-md-12 form-group mb-3">
                <label class="font-weight-bold small mb-1 text-danger">
                    <i class="fas fa-ban mr-1"></i> Excluded Items <span class="badge badge-danger ml-1">Coupon Will Skip These</span>
                </label>
                <select id="coupon-exclude-item-picker" class="form-control form-control-sm coupon-item-ajax-picker" data-target-table="#coupon-excluded-items-tbody" data-input-name="excluded_item_ids[]"></select>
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

            <div class="col-md-12 form-group mb-0">
                <label class="font-weight-bold small mb-1 text-danger">
                    <i class="fas fa-ban mr-1"></i> Excluded Brands <span class="badge badge-danger ml-1">Coupon Will Skip These</span>
                </label>
                <select name="excluded_brand_ids[]" id="coupon-exclude-brand-picker" class="form-control coupon-brand-ajax-picker" multiple data-placeholder="Search Brand Name, Item Name, or Item Code &amp; press Enter...">
                    @foreach($brands as $id => $name)
                        @if(in_array((int) $id, $excBrandIds, true))
                            <option value="{{ $id }}" selected>{{ $name }}</option>
                        @endif
                    @endforeach
                </select>
                <small class="text-muted">Tip: Type Brand name (e.g. <em>Royal Canin</em>) OR any Item Name / Item Code (e.g. <em>7550</em>) and press <strong>Enter</strong>.</small>
            </div>
        </div>
    </div>
</div>

{{-- CARD 3: WhatsApp Message & Activation --}}
<div class="card card-outline card-success mb-3 shadow-sm">
    <div class="card-header bg-white py-2 px-3 d-flex justify-content-between align-items-center flex-wrap" style="gap: 8px;">
        <h6 class="m-0 font-weight-bold text-success">
            <i class="fab fa-whatsapp mr-1"></i> WhatsApp Message Template &amp; Settings
        </h6>
        <small class="text-muted">Click any token chip below to insert it into the message</small>
    </div>
    <div class="card-body p-3">
        <div class="mb-2 d-flex flex-wrap" style="gap: 6px;">
            @foreach(['{customer_name}', '{pet_name}', '{coupon_code}', '{discount}', '{min_bill}', '{expiry_date}'] as $tok)
                <button type="button" class="btn btn-xs btn-outline-secondary font-weight-bold coupon-wa-token-btn" data-token="{{ $tok }}">+ {{ $tok }}</button>
            @endforeach
        </div>
        <div class="form-group mb-3">
            <textarea id="coupon-whatsapp-template" name="whatsapp_template" rows="3" class="form-control form-control-sm" placeholder="Hi {customer_name}! Use code {coupon_code} for {discount} OFF on bills above {min_bill}. Valid till {expiry_date}.">{{ old('whatsapp_template', $coupon->whatsapp_template ?? '') }}</textarea>
        </div>

        <div class="row">
            <div class="col-md-4 mb-2 mb-md-0">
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
    </div>
    <div class="card-footer bg-light py-2 px-3 d-flex justify-content-between align-items-center">
        <div>
            <button type="submit" class="btn btn-primary font-weight-bold shadow-sm">
                <i class="fas fa-save mr-1"></i> Save Coupon
            </button>
            <a href="{{ route('master.coupons.index') }}" class="btn btn-outline-secondary ml-2">Cancel</a>
        </div>
    </div>
</div>

@push('js')
<script>
$(function () {
    const escapeCouponHtml = (str) => String(str || '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');

    $('.coupon-item-ajax-picker').each(function () {
        const $picker = $(this);
        const targetSelector = $picker.data('target-table');
        const inputName = $picker.data('input-name');

        if ($picker.hasClass('select2-hidden-accessible')) {
            $picker.select2('destroy');
        }

        $picker.select2({
            theme: 'bootstrap4',
            width: '100%',
            placeholder: 'Search by Item Code, Barcode, or Name (e.g. 7550 or Royal Canin)...',
            allowClear: true,
            minimumInputLength: 0,
            ajax: {
                url: '{{ route("master.coupons.search-targets") }}',
                dataType: 'json',
                delay: 200,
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

    $('.coupon-brand-ajax-picker').each(function () {
        const $bp = $(this);
        if ($bp.hasClass('select2-hidden-accessible')) {
            $bp.select2('destroy');
        }
        $bp.select2({
            theme: 'bootstrap4',
            width: '100%',
            placeholder: $bp.data('placeholder') || 'Search Brand Name, Item Name, or Code & press Enter...',
            allowClear: true,
            minimumInputLength: 0,
            ajax: {
                url: '{{ route("master.coupons.search-targets") }}',
                dataType: 'json',
                delay: 200,
                data: function (params) {
                    return { type: 'brand', q: params.term || '' };
                },
                processResults: function (data) {
                    return { results: data.results || [] };
                },
                cache: true
            },
            templateResult: function (b) {
                if (!b.id) return b.text;
                const bName = escapeCouponHtml(b.name || b.text);
                if (b.matched_item) {
                    return $(`
                        <div class="d-flex justify-content-between align-items-center py-1">
                            <strong><i class="fas fa-tag text-info mr-1"></i>${bName}</strong>
                            <small class="text-muted">via ${escapeCouponHtml(b.matched_item)}</small>
                        </div>
                    `);
                }
                return $(`<div class="py-1"><strong><i class="fas fa-tag text-info mr-1"></i>${bName}</strong></div>`);
            }
        });
    });

    $(document).on('click', '.btn-remove-coupon-item', function () {
        const $tbody = $(this).closest('tbody');
        $(this).closest('tr').remove();
        if ($tbody.find('tr[data-item-id]').length === 0) {
            const emptyMsg = $tbody.is('#coupon-included-items-tbody')
                ? 'No items added yet. Search by Code / Barcode / Name above.'
                : 'No excluded items. Search above to skip specific items.';
            $tbody.append(`<tr class="empty-target-row"><td colspan="5" class="text-center text-muted small py-2">${emptyMsg}</td></tr>`);
        }
    });

    function syncCouponScopeVisibility() {
        const scope = $('#coupon-scope').val();
        $('#coupon-bill-scope-banner').toggleClass('d-none', scope !== 'bill');
        $('#coupon-include-items-wrap').toggleClass('d-none', scope !== 'item');
        $('#coupon-include-brands-wrap').toggleClass('d-none', scope !== 'brand');
        $('#coupon-include-categories-wrap').toggleClass('d-none', scope !== 'category');
    }
    $('#coupon-scope').on('change', syncCouponScopeVisibility);
    syncCouponScopeVisibility();

    $(document).on('click', '.coupon-wa-token-btn', function () {
        const token = $(this).data('token');
        const el = document.getElementById('coupon-whatsapp-template');
        if (!el) return;
        const start = el.selectionStart || el.value.length;
        const end = el.selectionEnd || el.value.length;
        el.value = el.value.slice(0, start) + token + el.value.slice(end);
        el.focus();
        el.selectionStart = el.selectionEnd = start + token.length;
    });
});
</script>
@endpush
