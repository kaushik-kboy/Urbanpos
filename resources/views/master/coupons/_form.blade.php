@if($errors->any())
    <div class="alert alert-danger shadow-sm">
        <ul class="mb-0 pl-3">
            @foreach($errors->all() as $err)
                <li>{{ $err }}</li>
            @endforeach
        </ul>
    </div>
@endif

@push('css')
<style>
    .badge-orange { background-color: #fd7e14; color: #fff; }
    .coupon-mode-card { cursor: pointer; transition: all .15s ease; border: 1.5px solid #dee2e6; }
    .coupon-mode-card.active { border-color: #28a745; background: #f3fbf5; box-shadow: 0 0 0 1px #28a745; }
    .shop-cat-pill { cursor: pointer; user-select: none; border: 1.5px solid #dee2e6; border-radius: 8px; padding: 6px 10px; transition: all .15s ease; background: #fff; }
    .shop-cat-pill.active { border-color: #007bff; background: #eef6ff; box-shadow: 0 0 0 1px #007bff; }
</style>
@endpush

{{-- CARD 1: Basic Info, Discount & Validity --}}
<div class="card card-outline card-primary mb-3 shadow-sm">
    <div class="card-header bg-white py-2 px-3 d-flex justify-content-between align-items-center flex-wrap" style="gap: 8px;">
        <h6 class="m-0 font-weight-bold text-primary">
            <i class="fas fa-ticket-alt mr-1"></i> 1. Basic Info, Discount &amp; Validity
        </h6>
        <small class="text-muted">Fields marked <span class="text-danger">*</span> are required</small>
    </div>
    <div class="card-body p-3">
        <div class="row">
            <div class="col-md-3 col-sm-6 form-group mb-2">
                <label class="font-weight-bold small mb-1">Branch</label>
                <select name="branch_id" id="coupon-branch-id" class="form-control form-control-sm">
                    <option value="">All Branches</option>
                    @foreach($branches as $bId => $bName)
                        <option value="{{ $bId }}" @selected((string) old('branch_id', $coupon->branch_id ?? '') === (string) $bId)>{{ $bName }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-4 col-sm-6 form-group mb-2">
                <label class="font-weight-bold small mb-1">Campaign Name <span class="text-danger">*</span></label>
                <input type="text" name="name" value="{{ old('name', $coupon->name ?? '') }}" class="form-control form-control-sm" required placeholder="e.g. 1st Visit Welcome ₹150 Off">
            </div>
            <div class="col-md-2 col-sm-4 form-group mb-2">
                <label class="font-weight-bold small mb-1">Code Prefix <span class="text-danger">*</span></label>
                <input type="text" name="code_prefix" value="{{ old('code_prefix', $coupon->code_prefix ?? 'PET150') }}" class="form-control form-control-sm text-uppercase font-weight-bold" required>
            </div>
            <div class="col-md-3 col-sm-8 form-group mb-2">
                <label class="font-weight-bold small mb-1">Channel</label>
                <select name="channel" class="form-control form-control-sm">
                    @foreach(['both' => 'Both (Retail + Spa)', 'retail' => 'Retail Only', 'spa' => 'Pet Spa Only'] as $k => $lbl)
                        <option value="{{ $k }}" @selected(old('channel', $coupon->channel ?? 'both') === $k)>{{ $lbl }}</option>
                    @endforeach
                </select>
            </div>
        </div>

        <div class="row mt-1">
            <div class="col-md-3 col-sm-6 form-group mb-2">
                <label class="font-weight-bold small mb-1">Discount Type</label>
                <select name="discount_type" id="coupon-discount-type" class="form-control form-control-sm">
                    <option value="flat" @selected(old('discount_type', $coupon->discount_type ?? 'flat') === 'flat')>Flat Amount (₹)</option>
                    <option value="percent" @selected(old('discount_type', $coupon->discount_type ?? 'flat') === 'percent')>Percentage (%)</option>
                </select>
            </div>
            <div class="col-md-3 col-sm-6 form-group mb-2">
                <label class="font-weight-bold small mb-1">Discount Value <span class="text-danger">*</span></label>
                <input type="number" step="0.01" min="0.01" name="discount_value" value="{{ old('discount_value', $coupon->discount_value ?? '') }}" class="form-control form-control-sm font-weight-bold" required placeholder="e.g. 150">
            </div>
            <div class="col-md-3 col-sm-6 form-group mb-2" id="coupon-max-cap-wrap">
                <label class="font-weight-bold small mb-1">Max Discount Cap (₹)</label>
                <input type="number" step="0.01" min="0" name="max_discount_cap" value="{{ old('max_discount_cap', $coupon->max_discount_cap ?? '') }}" class="form-control form-control-sm" placeholder="Optional max ₹">
                <small class="text-muted">Only for % coupons</small>
            </div>
            <div class="col-md-3 col-sm-6 form-group mb-2">
                <label class="font-weight-bold small mb-1">Min Bill to Redeem (₹)</label>
                <input type="number" step="0.01" min="0" name="min_bill_amount" value="{{ old('min_bill_amount', $coupon->min_bill_amount ?? 0) }}" class="form-control form-control-sm" placeholder="0 = Any bill">
            </div>
        </div>

        <div class="row mt-1 bg-light rounded border p-2 mx-0">
            <div class="col-md-4 col-sm-12 form-group mb-md-0 mb-2">
                <label class="font-weight-bold small mb-1 text-primary">
                    <i class="fas fa-hourglass-half mr-1"></i> Coupon Validity (Days after issue) <span class="text-danger">*</span>
                </label>
                <input type="number" name="valid_days" min="1" max="365" value="{{ old('valid_days', $coupon->valid_days ?? 20) }}" class="form-control form-control-sm font-weight-bold" required>
                <small class="text-muted">Customer ko milne ke baad kitne din chalega (e.g. 20 days)</small>
            </div>
            <div class="col-md-4 col-sm-6 form-group mb-sm-0 mb-2">
                <label class="font-weight-bold small mb-1"><i class="far fa-calendar-alt mr-1"></i> Campaign Starts At (Optional)</label>
                <input type="text" name="starts_at" id="starts_at" value="{{ old('starts_at', isset($coupon) && $coupon->starts_at ? $coupon->starts_at->format('d-m-Y') : '') }}" class="form-control form-control-sm datepicker font-weight-bold" placeholder="DD-MM-YYYY (Blank = Immediate)" data-date-format="d-m-Y" autocomplete="off">
                <small class="text-muted">Poori scheme kab start hogi</small>
            </div>
            <div class="col-md-4 col-sm-6 form-group mb-0">
                <label class="font-weight-bold small mb-1"><i class="far fa-calendar-times mr-1"></i> Campaign Ends At (Optional)</label>
                <input type="text" name="ends_at" id="ends_at" value="{{ old('ends_at', isset($coupon) && $coupon->ends_at ? $coupon->ends_at->format('d-m-Y') : '') }}" class="form-control form-control-sm datepicker font-weight-bold" placeholder="DD-MM-YYYY (Blank = No End)" data-date-format="d-m-Y" autocomplete="off">
                <small class="text-muted">Poori scheme kab band hogi</small>
            </div>
        </div>
    </div>
</div>

{{-- CARD 2: Auto-Trigger Rule (When Coupon Auto-Sends) --}}
<div class="card card-outline card-warning mb-3 shadow-sm">
    <div class="card-header bg-white py-2 px-3 d-flex justify-content-between align-items-center flex-wrap" style="gap: 8px;">
        <h6 class="m-0 font-weight-bold text-dark">
            <i class="fas fa-bolt text-warning mr-1"></i> 2. Auto-Trigger Rule (WhatsApp kab auto-send ho?)
        </h6>
        <small class="text-muted">Manual choose karne par auto-trigger band rahega</small>
    </div>
    <div class="card-body p-3">
        <div class="row align-items-start">
            <div class="col-md-6 form-group mb-2">
                <label class="font-weight-bold small mb-1">Auto-Trigger Rule</label>
                <select name="trigger_type" id="coupon-trigger-type" class="form-control form-control-sm font-weight-bold">
                    @foreach($triggerOptions as $k => $lbl)
                        <option value="{{ $k }}" @selected(old('trigger_type', $coupon->trigger_type ?? 'manual') === $k)>{{ $lbl }}</option>
                    @endforeach
                </select>
            </div>

            <div class="col-md-3 form-group mb-2 d-none" id="coupon-trigger-min-bill-wrap">
                <label class="font-weight-bold small mb-1">Trigger Bill Min Amount (₹)</label>
                <input type="number" step="0.01" min="0" name="trigger_min_bill" value="{{ old('trigger_min_bill', $coupon->trigger_min_bill ?? '') }}" class="form-control form-control-sm" placeholder="Optional e.g. 2000">
                <small class="text-muted">Isse upar ke bill par hi trigger hoga</small>
            </div>

            <div class="col-md-3 form-group mb-2 d-none" id="coupon-cycle-days-wrap">
                <label class="font-weight-bold small mb-1">Cycle / Inactive Days</label>
                <input type="number" min="1" max="365" id="coupon-followup-days-input" name="target_followup_days" value="{{ old('target_followup_days', $coupon->target_followup_days ?? '') }}" class="form-control form-control-sm" placeholder="e.g. 30, 45, 60">
                <div class="mt-1">
                    @foreach([30, 45, 60, 90] as $qd)
                        <button type="button" class="btn btn-xs btn-outline-secondary coupon-quick-day" data-days="{{ $qd }}">{{ $qd }}d</button>
                    @endforeach
                </div>
            </div>
        </div>

        {{-- Dynamic Shopping Category Multi-Select (urban.indianpetcompany.com Follow-Ups parity) --}}
        <div id="coupon-shopping-cats-wrap" class="mt-2 p-2 rounded border bg-light d-none">
            <div class="d-flex justify-content-between align-items-center flex-wrap mb-2" style="gap: 8px;">
                <div>
                    <strong class="small text-dark"><i class="fas fa-shopping-bag text-primary mr-1"></i> Select Shopping Category Band(s) (from Follow-Ups)</strong>
                    <div class="small text-muted">Customer jaise hi selected Shopping Category mein aayega, coupon auto-WhatsApp ho jaayega.</div>
                </div>
                <button type="button" id="coupon-refresh-bands-btn" class="btn btn-xs btn-outline-primary">
                    <i class="fas fa-sync-alt mr-1"></i> Sync Bands from CRM
                </button>
            </div>
            <div class="d-flex flex-wrap" id="coupon-shopping-cat-pills" style="gap: 8px;">
                @foreach($shoppingCategoryBands as $bandKey => $band)
                    @php $isChecked = in_array((string) $bandKey, array_map('strval', (array) ($selectedShoppingCategories ?? [])), true); @endphp
                    <label class="shop-cat-pill mb-0 d-flex align-items-center {{ $isChecked ? 'active' : '' }}">
                        <input type="checkbox" name="target_shopping_categories[]" value="{{ $bandKey }}" class="mr-2 coupon-shop-cat-cb" @checked($isChecked)>
                        <span class="badge {{ $band['color'] ?? 'badge-secondary' }} mr-1">{{ $band['label'] ?? $bandKey }}</span>
                        <small class="text-muted font-weight-bold">({{ $band['range_label'] ?? '' }})</small>
                    </label>
                @endforeach
            </div>
        </div>

        <div id="coupon-trigger-help" class="alert alert-light border py-2 px-3 mt-2 mb-0 small text-dark"></div>
    </div>
</div>

{{-- CARD 3: Ultra-Simple 2-Box Item & Brand Rule (Applies vs Skips) --}}
@php $currentScope = old('scope', $coupon->scope ?? 'bill'); @endphp
<div class="card card-outline card-info mb-3 shadow-sm">
    <div class="card-header py-2 px-3 bg-white d-flex justify-content-between align-items-center flex-wrap" style="gap: 8px;">
        <h6 class="m-0 font-weight-bold text-info">
            <i class="fas fa-sliders-h mr-1"></i> 3. Items / Brands Rule (Coupon Kis Par Lagega &amp; Kis Par Nahi Lagega)
        </h6>
        <small class="text-muted">Simple 2 boxes: Green = Coupon Lagega | Red = Coupon Nahi Lagega</small>
    </div>
    <div class="card-body p-3">
        {{-- BOX A (GREEN): Jis Par Coupon LAGEGA --}}
        <div class="rounded border border-success p-3 mb-3" style="background: #f6fcf7;">
            <div class="d-flex justify-content-between align-items-center flex-wrap mb-2" style="gap: 8px;">
                <h6 class="m-0 font-weight-bold text-success">
                    <i class="fas fa-check-circle mr-1"></i> A) Jis Par Coupon LAGEGA (Coupon Applied Here)
                </h6>
                <span class="badge badge-success" id="coupon-included-count-badge">Sabhi Items Par</span>
            </div>

            {{-- Simple Radio Pills for Scope --}}
            <div class="row mb-3">
                @foreach([
                    'bill' => ['title' => 'Sabhi Items Par', 'sub' => 'Poora bill eligible'],
                    'item' => ['title' => 'Selected Items Par', 'sub' => 'Sirf neeche add kiye items'],
                    'brand' => ['title' => 'Selected Brands Par', 'sub' => 'Sirf neeche add kiye brands'],
                    'category' => ['title' => 'Selected Categories Par', 'sub' => 'Sirf neeche add categories'],
                ] as $scopeVal => $scopeMeta)
                    <div class="col-md-3 col-sm-6 mb-2 mb-md-0">
                        <label class="coupon-mode-card rounded p-2 d-block mb-0 {{ $currentScope === $scopeVal ? 'active' : '' }}" data-scope="{{ $scopeVal }}">
                            <div class="d-flex align-items-center">
                                <input type="radio" name="scope" value="{{ $scopeVal }}" class="mr-2 coupon-scope-radio" @checked($currentScope === $scopeVal)>
                                <div>
                                    <div class="font-weight-bold small text-dark">{{ $scopeMeta['title'] }}</div>
                                    <div class="text-muted" style="font-size: 0.72rem;">{{ $scopeMeta['sub'] }}</div>
                                </div>
                            </div>
                        </label>
                    </div>
                @endforeach
            </div>

            {{-- Option: All Items --}}
            <div id="coupon-bill-scope-banner" class="alert alert-success py-2 px-3 mb-0 {{ $currentScope === 'bill' ? '' : 'd-none' }}">
                <i class="fas fa-check-double mr-1"></i>
                <strong>All Items Selected:</strong> Bill ke har item par coupon lagega (sirf neeche Box B mein add kiye gaye Items/Brands chhod kar).
            </div>

            {{-- Option: Specific Item(s) --}}
            <div id="coupon-include-items-wrap" class="{{ $currentScope === 'item' ? '' : 'd-none' }}">
                <label class="font-weight-bold small mb-1 text-dark">
                    <i class="fas fa-search text-success mr-1"></i> Search &amp; Add Items (Jis Par Coupon Lagega):
                </label>
                <select id="coupon-include-item-picker" class="form-control form-control-sm coupon-item-ajax-picker" data-target-table="#coupon-included-items-tbody" data-input-name="included_item_ids[]"></select>
                <div class="table-responsive mt-2 border rounded bg-white">
                    <table class="table table-sm table-bordered table-hover mb-0" style="font-size: 0.84rem;">
                        <thead class="thead-light">
                            <tr>
                                <th style="width: 140px;">Code / Barcode</th>
                                <th>Item Added (Jis Par Coupon Lagega)</th>
                                <th style="width: 160px;">Brand</th>
                                <th class="text-right" style="width: 100px;">MRP (₹)</th>
                                <th class="text-center" style="width: 70px;">Remove</th>
                            </tr>
                        </thead>
                        <tbody id="coupon-included-items-tbody">
                            @forelse($selectedIncludedItemsData ?? [] as $it)
                                <tr data-item-id="{{ $it['id'] }}">
                                    <td class="font-weight-bold text-nowrap">{{ $it['item_code'] }}</td>
                                    <td class="font-weight-bold text-success">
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
                                <tr class="empty-target-row"><td colspan="5" class="text-center text-muted small py-2">Abhi koi item add nahi hai. Upar search karke add karein.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>

            {{-- Option: Specific Brand(s) --}}
            <div id="coupon-include-brands-wrap" class="{{ $currentScope === 'brand' ? '' : 'd-none' }}">
                <label class="font-weight-bold small mb-1 text-dark">
                    <i class="fas fa-search text-success mr-1"></i> Search &amp; Add Brands (Jis Brand Par Coupon Lagega):
                </label>
                <select id="coupon-include-brand-picker" class="form-control form-control-sm coupon-brand-table-picker" data-target-table="#coupon-included-brands-tbody" data-input-name="included_brand_ids[]" data-placeholder="Brand Name, Item Name, ya Item Code likh kar select karein..."></select>
                <div class="table-responsive mt-2 border rounded bg-white">
                    <table class="table table-sm table-bordered table-hover mb-0" style="font-size: 0.84rem;">
                        <thead class="thead-light">
                            <tr>
                                <th>Brand Added (Jis Par Coupon Lagega)</th>
                                <th class="text-center" style="width: 80px;">Remove</th>
                            </tr>
                        </thead>
                        <tbody id="coupon-included-brands-tbody">
                            @forelse($selectedIncludedBrandsData ?? [] as $br)
                                <tr data-brand-id="{{ $br['id'] }}">
                                    <td class="font-weight-bold text-success">
                                        <i class="fas fa-tag mr-1"></i> {{ $br['name'] }}
                                        <input type="hidden" name="included_brand_ids[]" value="{{ $br['id'] }}">
                                    </td>
                                    <td class="text-center">
                                        <button type="button" class="btn btn-xs btn-outline-danger btn-remove-coupon-brand" title="Remove"><i class="fas fa-times"></i></button>
                                    </td>
                                </tr>
                            @empty
                                <tr class="empty-target-row"><td colspan="2" class="text-center text-muted small py-2">Abhi koi brand add nahi hai. Upar search karke select karein.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>

            {{-- Option: Specific Category --}}
            <div id="coupon-include-categories-wrap" class="{{ $currentScope === 'category' ? '' : 'd-none' }}">
                <label class="font-weight-bold small mb-1 text-dark">
                    <i class="fas fa-search text-success mr-1"></i> Search &amp; Add Categories (Jis Category Par Coupon Lagega):
                </label>
                <select id="coupon-include-category-picker" class="form-control form-control-sm coupon-category-table-picker" data-target-table="#coupon-included-categories-tbody" data-input-name="included_category_ids[]">
                    <option value="">-- Search &amp; click category to add --</option>
                    @foreach($categories as $id => $name)
                        <option value="{{ $id }}">{{ $name }}</option>
                    @endforeach
                </select>
                <div class="table-responsive mt-2 border rounded bg-white">
                    <table class="table table-sm table-bordered table-hover mb-0" style="font-size: 0.84rem;">
                        <thead class="thead-light">
                            <tr>
                                <th>Category Added (Jis Par Coupon Lagega)</th>
                                <th class="text-center" style="width: 80px;">Remove</th>
                            </tr>
                        </thead>
                        <tbody id="coupon-included-categories-tbody">
                            @forelse($selectedIncludedCategoriesData ?? [] as $cat)
                                <tr data-cat-id="{{ $cat['id'] }}">
                                    <td class="font-weight-bold text-success">
                                        <i class="fas fa-layer-group mr-1"></i> {{ $cat['name'] }}
                                        <input type="hidden" name="included_category_ids[]" value="{{ $cat['id'] }}">
                                    </td>
                                    <td class="text-center">
                                        <button type="button" class="btn btn-xs btn-outline-danger btn-remove-coupon-cat" title="Remove"><i class="fas fa-times"></i></button>
                                    </td>
                                </tr>
                            @empty
                                <tr class="empty-target-row"><td colspan="2" class="text-center text-muted small py-2">Abhi koi category add nahi hai. Upar se select karein.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        {{-- BOX B (RED): Jis Par Coupon NAHI LAGEGA --}}
        <div class="rounded border border-danger p-3" style="background: #fff7f7;">
            <div class="d-flex justify-content-between align-items-center flex-wrap mb-2" style="gap: 8px;">
                <div>
                    <h6 class="m-0 font-weight-bold text-danger">
                        <i class="fas fa-ban mr-1"></i> B) Jis Par Coupon NAHI LAGEGA (Coupon Will Skip These)
                    </h6>
                    <small class="text-muted">Yahan jo Item ya Brand add karoge, un par coupon bilkul apply NAHI hoga.</small>
                </div>
                <span class="badge badge-danger" id="coupon-excluded-count-badge">0 skipped</span>
            </div>

            <div class="row">
                <div class="col-md-7 form-group mb-3 mb-md-0">
                    <label class="font-weight-bold small mb-1 text-danger">
                        <i class="fas fa-box mr-1"></i> Items Added — Jis Par Coupon Nahi Lagega
                    </label>
                    <select id="coupon-exclude-item-picker" class="form-control form-control-sm coupon-item-ajax-picker" data-target-table="#coupon-excluded-items-tbody" data-input-name="excluded_item_ids[]"></select>
                    <div class="table-responsive mt-2 border rounded bg-white">
                        <table class="table table-sm table-bordered table-hover mb-0" style="font-size: 0.84rem;">
                            <thead class="thead-light">
                                <tr>
                                    <th style="width: 110px;">Code / Barcode</th>
                                    <th>Item Added (No Coupon)</th>
                                    <th style="width: 120px;">Brand</th>
                                    <th class="text-right" style="width: 85px;">MRP</th>
                                    <th class="text-center" style="width: 65px;">Remove</th>
                                </tr>
                            </thead>
                            <tbody id="coupon-excluded-items-tbody">
                                @forelse($selectedExcludedItemsData ?? [] as $it)
                                    <tr data-item-id="{{ $it['id'] }}">
                                        <td class="font-weight-bold text-nowrap">{{ $it['item_code'] }}</td>
                                        <td class="font-weight-bold text-danger">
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
                                    <tr class="empty-target-row"><td colspan="5" class="text-center text-muted small py-2">Koi excluded item nahi hai. Skip karne ke liye upar search karein.</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>

                <div class="col-md-5 form-group mb-0">
                    <label class="font-weight-bold small mb-1 text-danger">
                        <i class="fas fa-tags mr-1"></i> Brands Added — Jis Par Coupon Nahi Lagega
                    </label>
                    <select id="coupon-exclude-brand-picker" class="form-control form-control-sm coupon-brand-table-picker" data-target-table="#coupon-excluded-brands-tbody" data-input-name="excluded_brand_ids[]" data-placeholder="Brand Name, Item Name, ya Code likh kar select karein..."></select>
                    <div class="table-responsive mt-2 border rounded bg-white">
                        <table class="table table-sm table-bordered table-hover mb-0" style="font-size: 0.84rem;">
                            <thead class="thead-light">
                                <tr>
                                    <th>Brand Added (No Coupon)</th>
                                    <th class="text-center" style="width: 65px;">Remove</th>
                                </tr>
                            </thead>
                            <tbody id="coupon-excluded-brands-tbody">
                                @forelse($selectedExcludedBrandsData ?? [] as $br)
                                    <tr data-brand-id="{{ $br['id'] }}">
                                        <td class="font-weight-bold text-danger">
                                            <i class="fas fa-ban mr-1"></i> {{ $br['name'] }}
                                            <input type="hidden" name="excluded_brand_ids[]" value="{{ $br['id'] }}">
                                        </td>
                                        <td class="text-center">
                                            <button type="button" class="btn btn-xs btn-outline-danger btn-remove-coupon-brand" title="Remove"><i class="fas fa-times"></i></button>
                                        </td>
                                    </tr>
                                @empty
                                    <tr class="empty-target-row"><td colspan="2" class="text-center text-muted small py-2">Koi excluded brand nahi hai. Search karke add karein.</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                    <small class="text-muted d-block mt-1">Brand name (e.g. <em>Drools</em>) ya item code (e.g. <em>7550</em>) type karke select karein — saaf row add ho jayegi.</small>
                </div>
            </div>
        </div>
    </div>
</div>

{{-- CARD 4: Choose Customers & Issue Now (Directly on Create / Edit!) --}}
<div class="card card-outline card-secondary mb-3 shadow-sm">
    <div class="card-header bg-white py-2 px-3 d-flex justify-content-between align-items-center flex-wrap" style="gap: 8px;">
        <h6 class="m-0 font-weight-bold text-dark">
            <i class="fas fa-users text-success mr-1"></i> 4. Choose Customers &amp; Issue (Optional — Abhi Bhejna Hai Ya Baad Mein?)
        </h6>
        <div class="d-flex align-items-center" style="gap: 8px;">
            @if(isset($coupon))
                <a href="{{ route('master.coupons.issue-form', $coupon) }}" class="btn btn-xs btn-outline-success font-weight-bold">
                    <i class="fas fa-history mr-1"></i> Issued History: {{ $coupon->customerCoupons()->count() }} ({{ $coupon->customerCoupons()->where('status', 'used')->count() }} Used)
                </a>
            @endif
            <span class="badge badge-light border text-muted">Customers marked "Exclude from Rewards" auto-skip</span>
        </div>
    </div>
    <div class="card-body p-3">
        @php $issueMode = old('issue_mode', 'none'); @endphp
        <div class="row mb-3">
            <div class="col-md-3 col-sm-6 mb-2 mb-md-0">
                <label class="coupon-mode-card rounded p-2 d-block mb-0 {{ $issueMode === 'none' ? 'active' : '' }}" data-mode="none">
                    <div class="d-flex align-items-center">
                        <input type="radio" name="issue_mode" value="none" class="mr-2 coupon-issue-mode-radio" @checked($issueMode === 'none')>
                        <div>
                            <div class="font-weight-bold small">Save Only</div>
                            <div class="text-muted" style="font-size: 0.74rem;">Auto-trigger chalega ya baad mein Issue karein</div>
                        </div>
                    </div>
                </label>
            </div>
            <div class="col-md-3 col-sm-6 mb-2 mb-md-0">
                <label class="coupon-mode-card rounded p-2 d-block mb-0 {{ $issueMode === 'selected' ? 'active' : '' }}" data-mode="selected">
                    <div class="d-flex align-items-center">
                        <input type="radio" name="issue_mode" value="selected" class="mr-2 coupon-issue-mode-radio" @checked($issueMode === 'selected')>
                        <div>
                            <div class="font-weight-bold small text-success">Pick Specific Customers</div>
                            <div class="text-muted" style="font-size: 0.74rem;">Search &amp; tick customers (with Shopping Cat)</div>
                        </div>
                    </div>
                </label>
            </div>
            <div class="col-md-3 col-sm-6 mb-2 mb-sm-0">
                <label class="coupon-mode-card rounded p-2 d-block mb-0 {{ $issueMode === 'shopping_category' ? 'active' : '' }}" data-mode="shopping_category">
                    <div class="d-flex align-items-center">
                        <input type="radio" name="issue_mode" value="shopping_category" class="mr-2 coupon-issue-mode-radio" @checked($issueMode === 'shopping_category')>
                        <div>
                            <div class="font-weight-bold small text-primary">By Shopping Category</div>
                            <div class="text-muted" style="font-size: 0.74rem;">Green / Yellow / Orange / Red / Black group</div>
                        </div>
                    </div>
                </label>
            </div>
            <div class="col-md-3 col-sm-6">
                <label class="coupon-mode-card rounded p-2 d-block mb-0 {{ $issueMode === 'customer_category' ? 'active' : '' }}" data-mode="customer_category">
                    <div class="d-flex align-items-center">
                        <input type="radio" name="issue_mode" value="customer_category" class="mr-2 coupon-issue-mode-radio" @checked($issueMode === 'customer_category')>
                        <div>
                            <div class="font-weight-bold small text-info">By Customer Category</div>
                            <div class="text-muted" style="font-size: 0.74rem;">e.g. Retail / Wholesale group</div>
                        </div>
                    </div>
                </label>
            </div>
        </div>

        {{-- Mode: Pick Specific Customers --}}
        <div id="coupon-issue-selected-wrap" class="border rounded p-2 bg-light d-none">
            <div class="row align-items-end mb-2">
                <div class="col-md-3 col-sm-6 form-group mb-1">
                    <label class="small font-weight-bold mb-1">Filter: Shopping Category</label>
                    <select id="coupon-cust-filter-shopcat" class="form-control form-control-sm">
                        <option value="">All Shopping Categories</option>
                        @foreach($shoppingCategoryBands as $bandKey => $band)
                            <option value="{{ $bandKey }}">{{ $band['label'] ?? $bandKey }} ({{ $band['range_label'] ?? '' }})</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-3 col-sm-6 form-group mb-1">
                    <label class="small font-weight-bold mb-1">Filter: Customer Category</label>
                    <select id="coupon-cust-filter-custcat" class="form-control form-control-sm">
                        <option value="">All Customer Categories</option>
                        @foreach($customerCategories as $ccId => $ccName)
                            <option value="{{ $ccId }}">{{ $ccName }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-4 col-sm-8 form-group mb-1">
                    <label class="small font-weight-bold mb-1">Search Name / Mobile</label>
                    <input type="text" id="coupon-cust-filter-q" class="form-control form-control-sm" placeholder="Type customer name or mobile...">
                </div>
                <div class="col-md-2 col-sm-4 form-group mb-1">
                    <button type="button" id="coupon-cust-load-btn" class="btn btn-sm btn-primary btn-block font-weight-bold">
                        <i class="fas fa-search mr-1"></i> Filter
                    </button>
                </div>
            </div>

            <div class="d-flex justify-content-between align-items-center mb-1 px-1">
                <span class="small font-weight-bold text-dark" id="coupon-cust-result-summary">Click Filter or change any dropdown to load customers...</span>
                <span class="badge badge-success" id="coupon-cust-selected-badge">0 selected</span>
            </div>

            <div class="table-responsive border rounded bg-white" style="max-height: 260px; overflow-y: auto;">
                <table class="table table-sm table-hover mb-0" style="font-size: 0.82rem;">
                    <thead class="thead-light" style="position: sticky; top: 0; z-index: 2;">
                        <tr>
                            <th style="width: 36px;" class="text-center">
                                <input type="checkbox" id="coupon-cust-select-all" title="Select / Deselect All Loaded">
                            </th>
                            <th>Customer Name</th>
                            <th>Mobile</th>
                            <th>Customer Cat</th>
                            <th>Last Purchase</th>
                            <th>Shopping Category (Follow-Up)</th>
                        </tr>
                    </thead>
                    <tbody id="coupon-cust-results-tbody">
                        <tr><td colspan="6" class="text-center text-muted py-3">Select "Pick Specific Customers" to load list.</td></tr>
                    </tbody>
                </table>
            </div>
            <div id="coupon-selected-customer-inputs" data-initial-customers="{{ json_encode(array_map('intval', (array) old('issue_customer_ids', []))) }}"></div>
        </div>

        {{-- Mode: Issue by Entire Shopping Category --}}
        <div id="coupon-issue-shopcat-wrap" class="border rounded p-2 bg-light d-none">
            <label class="small font-weight-bold mb-2 d-block">Select Shopping Category Band(s) to issue now (up to 500 matching active customers):</label>
            <div class="d-flex flex-wrap" style="gap: 8px;">
                @foreach($shoppingCategoryBands as $bandKey => $band)
                    <label class="shop-cat-pill mb-0 d-flex align-items-center">
                        <input type="checkbox" name="issue_shopping_categories[]" value="{{ $bandKey }}" class="mr-2 coupon-issue-shopcat-cb">
                        <span class="badge {{ $band['color'] ?? 'badge-secondary' }} mr-1">{{ $band['label'] ?? $bandKey }}</span>
                        <small class="text-muted font-weight-bold">({{ $band['range_label'] ?? '' }})</small>
                    </label>
                @endforeach
            </div>
        </div>

        {{-- Mode: Issue by Customer Category --}}
        <div id="coupon-issue-custcat-wrap" class="border rounded p-2 bg-light d-none">
            <label class="small font-weight-bold mb-1">Select Customer Category to issue now (up to 500 active customers):</label>
            <select name="issue_customer_category_id" class="form-control form-control-sm" style="max-width: 340px;">
                <option value="">-- Select Customer Category --</option>
                @foreach($customerCategories as $ccId => $ccName)
                    <option value="{{ $ccId }}">{{ $ccName }}</option>
                @endforeach
            </select>
        </div>

        <div id="coupon-issue-wa-option" class="mt-2 d-none">
            <div class="custom-control custom-checkbox">
                <input type="checkbox" class="custom-control-input" id="issue_send_whatsapp" name="issue_send_whatsapp" value="1" checked>
                <label class="custom-control-label font-weight-bold text-success" for="issue_send_whatsapp">
                    <i class="fab fa-whatsapp mr-1"></i> Save hote hi selected customers ko WhatsApp bhi send karein
                </label>
            </div>
        </div>
    </div>
</div>

{{-- CARD 5: WhatsApp Message & Approved Meta Template --}}
@php
    $savedMetaTpl = old('whatsapp_template_name', $coupon->whatsapp_template_name ?? '');
    $predefinedMetaKeys = array_keys($metaTemplates ?? []);
    $isCustomMetaTpl = $savedMetaTpl !== '' && ! in_array($savedMetaTpl, $predefinedMetaKeys, true);
    $metaSelectVal = $isCustomMetaTpl ? '__custom__' : $savedMetaTpl;
@endphp
<div class="card card-outline card-success mb-3 shadow-sm">
    <div class="card-header bg-white py-2 px-3 d-flex justify-content-between align-items-center flex-wrap" style="gap: 8px;">
        <h6 class="m-0 font-weight-bold text-success">
            <i class="fab fa-whatsapp mr-1"></i> 5. WhatsApp Message &amp; Meta Approved Template
        </h6>
        <small class="text-muted">Official Meta API ke liye approved template select karein (no 24-hour wait after 1-time approval)</small>
    </div>
    <div class="card-body p-3">
        <div class="row mb-3">
            <div class="col-md-7 form-group mb-2 mb-md-0">
                <label class="font-weight-bold small mb-1 text-dark">
                    <i class="fas fa-check-double text-success mr-1"></i> Select Pre-Approved Meta Template
                </label>
                <select name="whatsapp_template_name" id="coupon-meta-template-select" class="form-control form-control-sm font-weight-bold" data-templates="{{ json_encode($metaTemplates ?? []) }}">
                    <option value="">-- Direct Text Message (Only if QR/Session Connected) --</option>
                    @foreach(($metaTemplates ?? []) as $tKey => $tInfo)
                        <option value="{{ $tKey }}" @selected($metaSelectVal === $tKey)>{{ $tInfo['label'] }} [{{ $tKey }}]</option>
                    @endforeach
                    <option value="__custom__" @selected($metaSelectVal === '__custom__')>Other Custom Approved Meta Template Name...</option>
                </select>
                <small class="text-muted">Client ko pasand aaya template Meta / ChatOnClick par approve karwa kar yahan select karein.</small>
            </div>
            <div class="col-md-5 form-group mb-0 {{ $metaSelectVal === '__custom__' ? '' : 'd-none' }}" id="coupon-meta-custom-wrap">
                <label class="font-weight-bold small mb-1 text-dark">Custom Meta Template Name</label>
                <input type="text" name="whatsapp_template_name_custom" id="coupon-meta-custom-input" value="{{ old('whatsapp_template_name_custom', $isCustomMetaTpl ? $savedMetaTpl : '') }}" class="form-control form-control-sm" placeholder="e.g. my_approved_offer_v1">
                <small class="text-muted">Lowercase letters, numbers, underscore only</small>
            </div>
        </div>

        <div id="coupon-meta-preview-box" class="alert alert-light border py-2 px-3 mb-3 d-none">
            <div class="font-weight-bold small text-success mb-1"><i class="far fa-eye mr-1"></i> Meta Template Preview (Approve hone wala exact format):</div>
            <pre id="coupon-meta-preview-body" class="mb-1 small text-dark" style="white-space: pre-wrap; font-family: inherit;"></pre>
            <div id="coupon-meta-preview-vars" class="small text-muted"></div>
        </div>

        <label class="font-weight-bold small mb-1 text-dark">Custom Offer Note / Direct Text Body</label>
        <div class="mb-2 d-flex flex-wrap" style="gap: 6px;">
            @foreach(['{customer_name}', '{pet_name}', '{coupon_code}', '{discount}', '{min_bill}', '{expiry_date}'] as $tok)
                <button type="button" class="btn btn-xs btn-outline-secondary font-weight-bold coupon-wa-token-btn" data-token="{{ $tok }}">+ {{ $tok }}</button>
            @endforeach
        </div>
        <div class="form-group mb-3">
            <textarea id="coupon-whatsapp-template" name="whatsapp_template" rows="3" class="form-control form-control-sm" placeholder="Hi {customer_name}! Use code {coupon_code} for {discount} OFF on bills above {min_bill}. Valid till {expiry_date}.">{{ old('whatsapp_template', $coupon->whatsapp_template ?? '') }}</textarea>
            <small class="text-muted">Master Offer (`ipc_coupon_offer`) mein ye note variable <code>&#123;&#123;2&#125;&#125;</code> mein jayega; Direct Text mode mein pura message yahi jayega.</small>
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
            <button type="submit" id="coupon-submit-btn" class="btn btn-primary font-weight-bold shadow-sm">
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

    const TRIGGER_HELP = {
        manual: '<i class="fas fa-hand-pointer text-secondary mr-1"></i> <strong>Manual / Admin Only:</strong> Ye coupon apne aap kisi bill par nahi bhejega. Card 4 mein se abhi customers choose karein ya save karne ke baad Issue button se bhejein.',
        first_visit: '<i class="fas fa-user-plus text-success mr-1"></i> <strong>1st Visit Welcome:</strong> Customer ka <strong>1st bill</strong> banne par turant WhatsApp coupon send hoga (jo woh 2nd visit par use kar sakta hai).',
        second_visit: '<i class="fas fa-redo text-primary mr-1"></i> <strong>2nd Visit Comeback:</strong> Customer ka <strong>2nd bill</strong> banne par turant WhatsApp coupon send hoga.',
        third_visit: '<i class="fas fa-crown text-warning mr-1"></i> <strong>3rd Visit VIP Reward:</strong> Customer ka <strong>3rd bill</strong> banne par Loyalty / VIP WhatsApp coupon send hoga.',
        pet_birthday: '<i class="fas fa-birthday-cake text-danger mr-1"></i> <strong>Pet Birthday:</strong> Roz scheduler pet ke birthday par automatic wish + coupon WhatsApp karega (saal mein 1 baar per customer).',
        spa_cross_sell: '<i class="fas fa-cut text-info mr-1"></i> <strong>Retail ↔ Pet Spa Cross-Sell:</strong> Retail bill par Spa coupon ya Spa bill par Retail coupon turant WhatsApp hoga.',
        shopping_category: '<i class="fas fa-shopping-bag text-primary mr-1"></i> <strong>Shopping Category (Follow-Up Band):</strong> Customer jaise hi selected <strong>Green / Yellow / Orange / Red / Black</strong> band mein enter karega, daily scheduler WhatsApp coupon bhejega.',
        followup_cycle: '<i class="fas fa-calendar-check text-info mr-1"></i> <strong>Refill Cycle (30 / 45 Days):</strong> Last bill ke exact cycle days poore hone par refill reminder WhatsApp jayega.',
        inactive_winback: '<i class="fas fa-user-clock text-danger mr-1"></i> <strong>Inactive Win-Back:</strong> Selected dino se koi purchase na karne wale customers ko win-back offer WhatsApp jayega.'
    };

    function syncContextualFields() {
        const discountType = $('#coupon-discount-type').val();
        $('#coupon-max-cap-wrap').toggleClass('d-none', discountType !== 'percent');

        const trigger = $('#coupon-trigger-type').val() || 'manual';
        const visitTriggers = ['first_visit', 'second_visit', 'third_visit', 'spa_cross_sell'];
        const cycleTriggers = ['followup_cycle', 'inactive_winback'];

        $('#coupon-trigger-min-bill-wrap').toggleClass('d-none', !visitTriggers.includes(trigger));
        $('#coupon-cycle-days-wrap').toggleClass('d-none', !cycleTriggers.includes(trigger));
        $('#coupon-shopping-cats-wrap').toggleClass('d-none', trigger !== 'shopping_category');
        $('#coupon-trigger-help').html(TRIGGER_HELP[trigger] || TRIGGER_HELP.manual);
    }

    $('#coupon-discount-type, #coupon-trigger-type').on('change', syncContextualFields);
    syncContextualFields();

    $(document).on('click', '.coupon-quick-day', function () {
        $('#coupon-followup-days-input').val($(this).data('days'));
    });

    $(document).on('change', '.coupon-shop-cat-cb, .coupon-issue-shopcat-cb', function () {
        $(this).closest('.shop-cat-pill').toggleClass('active', $(this).is(':checked'));
    });

    // Item AJAX Picker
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
            const isExcludedItem = targetSelector === '#coupon-excluded-items-tbody';
            const rowHtml = `
                <tr data-item-id="${item.id}">
                    <td class="font-weight-bold text-nowrap">${escapeCouponHtml(item.item_code || item.id)}</td>
                    <td class="font-weight-bold ${isExcludedItem ? 'text-danger' : 'text-success'}">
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
            updateTargetRuleCounts();
        });
    });

    $('.coupon-brand-table-picker').each(function () {
        const $bp = $(this);
        const targetSelector = $bp.data('target-table');
        const inputName = $bp.data('input-name');
        const isExcluded = targetSelector === '#coupon-excluded-brands-tbody';

        if ($bp.hasClass('select2-hidden-accessible')) {
            $bp.select2('destroy');
        }
        $bp.select2({
            theme: 'bootstrap4',
            width: '100%',
            placeholder: $bp.data('placeholder') || 'Search Brand Name, Item Name, or Code...',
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

        $bp.on('select2:select', function (e) {
            const b = e.params.data;
            const $tbody = $(targetSelector);
            $bp.val(null).trigger('change');
            if (!b || !b.id) return;
            if ($tbody.find(`tr[data-brand-id="${b.id}"]`).length > 0) return;

            $tbody.find('tr.empty-target-row').remove();
            const icon = isExcluded ? '<i class="fas fa-ban mr-1"></i>' : '<i class="fas fa-tag mr-1"></i>';
            const cls = isExcluded ? 'text-danger' : 'text-success';
            $tbody.append(`
                <tr data-brand-id="${b.id}">
                    <td class="font-weight-bold ${cls}">
                        ${icon}${escapeCouponHtml(b.name || b.text)}
                        <input type="hidden" name="${inputName}" value="${b.id}">
                    </td>
                    <td class="text-center">
                        <button type="button" class="btn btn-xs btn-outline-danger btn-remove-coupon-brand" title="Remove"><i class="fas fa-times"></i></button>
                    </td>
                </tr>
            `);
            updateTargetRuleCounts();
        });
    });

    if ($('.coupon-category-table-picker').hasClass('select2-hidden-accessible')) {
        $('.coupon-category-table-picker').select2('destroy');
    }
    $('.coupon-category-table-picker').select2({
        theme: 'bootstrap4',
        width: '100%',
        placeholder: 'Search & select category...'
    }).on('select2:select', function (e) {
        const $cp = $(this);
        const cat = e.params.data;
        const $tbody = $($cp.data('target-table'));
        const inputName = $cp.data('input-name');
        $cp.val(null).trigger('change');
        if (!cat || !cat.id) return;
        if ($tbody.find(`tr[data-cat-id="${cat.id}"]`).length > 0) return;

        $tbody.find('tr.empty-target-row').remove();
        $tbody.append(`
            <tr data-cat-id="${cat.id}">
                <td class="font-weight-bold text-success">
                    <i class="fas fa-layer-group mr-1"></i> ${escapeCouponHtml(cat.text)}
                    <input type="hidden" name="${inputName}" value="${cat.id}">
                </td>
                <td class="text-center">
                    <button type="button" class="btn btn-xs btn-outline-danger btn-remove-coupon-cat" title="Remove"><i class="fas fa-times"></i></button>
                </td>
            </tr>
        `);
        updateTargetRuleCounts();
    });

    $(document).on('click', '.btn-remove-coupon-item', function () {
        const $tbody = $(this).closest('tbody');
        $(this).closest('tr').remove();
        if ($tbody.find('tr[data-item-id]').length === 0) {
            const emptyMsg = $tbody.is('#coupon-included-items-tbody')
                ? 'Abhi koi item add nahi hai. Upar search karke add karein.'
                : 'Koi excluded item nahi hai. Skip karne ke liye upar search karein.';
            $tbody.append(`<tr class="empty-target-row"><td colspan="5" class="text-center text-muted small py-2">${emptyMsg}</td></tr>`);
        }
        updateTargetRuleCounts();
    });

    $(document).on('click', '.btn-remove-coupon-brand', function () {
        const $tbody = $(this).closest('tbody');
        $(this).closest('tr').remove();
        if ($tbody.find('tr[data-brand-id]').length === 0) {
            const emptyMsg = $tbody.is('#coupon-included-brands-tbody')
                ? 'Abhi koi brand add nahi hai. Upar search karke select karein.'
                : 'Koi excluded brand nahi hai. Search karke add karein.';
            $tbody.append(`<tr class="empty-target-row"><td colspan="2" class="text-center text-muted small py-2">${emptyMsg}</td></tr>`);
        }
        updateTargetRuleCounts();
    });

    $(document).on('click', '.btn-remove-coupon-cat', function () {
        const $tbody = $(this).closest('tbody');
        $(this).closest('tr').remove();
        if ($tbody.find('tr[data-cat-id]').length === 0) {
            $tbody.append('<tr class="empty-target-row"><td colspan="2" class="text-center text-muted small py-2">Abhi koi category add nahi hai. Upar se select karein.</td></tr>');
        }
        updateTargetRuleCounts();
    });

    function updateTargetRuleCounts() {
        const scope = $('input[name="scope"]:checked').val() || 'bill';
        if (scope === 'bill') {
            $('#coupon-included-count-badge').text('Sabhi Items Par');
        } else if (scope === 'item') {
            $('#coupon-included-count-badge').text($('#coupon-included-items-tbody tr[data-item-id]').length + ' item(s)');
        } else if (scope === 'brand') {
            $('#coupon-included-count-badge').text($('#coupon-included-brands-tbody tr[data-brand-id]').length + ' brand(s)');
        } else if (scope === 'category') {
            $('#coupon-included-count-badge').text($('#coupon-included-categories-tbody tr[data-cat-id]').length + ' category(s)');
        }
        const exTotal = $('#coupon-excluded-items-tbody tr[data-item-id]').length + $('#coupon-excluded-brands-tbody tr[data-brand-id]').length;
        $('#coupon-excluded-count-badge').text(exTotal + ' skipped');
    }

    function syncCouponScopeVisibility() {
        const scope = $('input[name="scope"]:checked').val() || 'bill';
        $('.coupon-mode-card[data-scope]').removeClass('active');
        $(`.coupon-mode-card[data-scope="${scope}"]`).addClass('active');
        $('#coupon-bill-scope-banner').toggleClass('d-none', scope !== 'bill');
        $('#coupon-include-items-wrap').toggleClass('d-none', scope !== 'item');
        $('#coupon-include-brands-wrap').toggleClass('d-none', scope !== 'brand');
        $('#coupon-include-categories-wrap').toggleClass('d-none', scope !== 'category');
        updateTargetRuleCounts();
    }
    $(document).on('change', '.coupon-scope-radio', syncCouponScopeVisibility);
    syncCouponScopeVisibility();

    // Card 4: Inline Customer Picker & Shopping Category Filter
    let initialCustIds = [];
    try {
        initialCustIds = JSON.parse($('#coupon-selected-customer-inputs').attr('data-initial-customers') || '[]');
    } catch (e) {
        initialCustIds = [];
    }
    const selectedCustomerIds = new Set(Array.isArray(initialCustIds) ? initialCustIds.map(Number) : []);
    let loadedCustomersOnce = false;

    function renderSelectedInputs() {
        const $container = $('#coupon-selected-customer-inputs');
        $container.empty();
        selectedCustomerIds.forEach(id => {
            $container.append(`<input type="hidden" name="issue_customer_ids[]" value="${id}">`);
        });
        $('#coupon-cust-selected-badge').text(`${selectedCustomerIds.size} selected`);
    }

    function syncIssueModeUI() {
        const mode = $('input[name="issue_mode"]:checked').val() || 'none';
        $('.coupon-mode-card[data-mode]').removeClass('active');
        $(`.coupon-mode-card[data-mode="${mode}"]`).addClass('active');

        $('#coupon-issue-selected-wrap').toggleClass('d-none', mode !== 'selected');
        $('#coupon-issue-shopcat-wrap').toggleClass('d-none', mode !== 'shopping_category');
        $('#coupon-issue-custcat-wrap').toggleClass('d-none', mode !== 'customer_category');
        $('#coupon-issue-wa-option').toggleClass('d-none', mode === 'none');

        const $btn = $('#coupon-submit-btn');
        if (mode === 'none') {
            $btn.html('<i class="fas fa-save mr-1"></i> Save Coupon').removeClass('btn-success').addClass('btn-primary');
        } else {
            $btn.html('<i class="fab fa-whatsapp mr-1"></i> Save &amp; Issue Coupons').removeClass('btn-primary').addClass('btn-success');
        }

        if (mode === 'selected' && !loadedCustomersOnce) {
            loadFilteredCustomers();
        }
    }

    function loadFilteredCustomers(refreshBands = false) {
        loadedCustomersOnce = true;
        const $tbody = $('#coupon-cust-results-tbody');
        $tbody.html('<tr><td colspan="6" class="text-center text-muted py-3"><i class="fas fa-spinner fa-spin mr-1"></i> Loading customers...</td></tr>');

        const shopCat = $('#coupon-cust-filter-shopcat').val();
        $.get('{{ route("master.coupons.search-customers") }}', {
            q: $('#coupon-cust-filter-q').val() || '',
            branch_id: $('#coupon-branch-id').val() || '',
            customer_category_id: $('#coupon-cust-filter-custcat').val() || '',
            shopping_categories: shopCat ? [shopCat] : [],
            refresh: refreshBands ? 1 : 0
        }).done(function (res) {
            const list = res.customers || [];
            $('#coupon-cust-result-summary').text(`Showing ${res.showing || list.length} of ${res.total || list.length} eligible customers`);
            $tbody.empty();
            if (!list.length) {
                $tbody.html('<tr><td colspan="6" class="text-center text-muted py-3">No matching eligible customers found.</td></tr>');
                return;
            }
            list.forEach(c => {
                const checked = selectedCustomerIds.has(Number(c.id)) ? 'checked' : '';
                const daysBadge = c.days_since !== null && c.days_since !== undefined ? `<small class="text-muted">(${c.days_since}d ago)</small>` : '';
                $tbody.append(`
                    <tr>
                        <td class="text-center">
                            <input type="checkbox" class="coupon-cust-row-cb" value="${c.id}" ${checked}>
                        </td>
                        <td class="font-weight-bold">${escapeCouponHtml(c.name)}</td>
                        <td>${escapeCouponHtml(c.phone)}</td>
                        <td>${escapeCouponHtml(c.customer_category)}</td>
                        <td>${escapeCouponHtml(c.last_purchase_date)} ${daysBadge}</td>
                        <td><span class="badge ${escapeCouponHtml(c.color)}">${escapeCouponHtml(c.shopping_category)}</span></td>
                    </tr>
                `);
            });
            renderSelectedInputs();
        }).fail(function () {
            $tbody.html('<tr><td colspan="6" class="text-center text-danger py-3">Failed to load customers.</td></tr>');
        });
    }

    $(document).on('change', '.coupon-issue-mode-radio', syncIssueModeUI);
    $('#coupon-cust-load-btn').on('click', () => loadFilteredCustomers(false));
    $('#coupon-cust-filter-shopcat, #coupon-cust-filter-custcat').on('change', () => loadFilteredCustomers(false));
    $('#coupon-cust-filter-q').on('keydown', function (e) {
        if (e.key === 'Enter') {
            e.preventDefault();
            loadFilteredCustomers(false);
        }
    });
    $('#coupon-refresh-bands-btn').on('click', function () {
        loadFilteredCustomers(true);
    });

    $(document).on('change', '.coupon-cust-row-cb', function () {
        const id = Number($(this).val());
        if ($(this).is(':checked')) selectedCustomerIds.add(id);
        else selectedCustomerIds.delete(id);
        renderSelectedInputs();
    });

    $('#coupon-cust-select-all').on('change', function () {
        const checked = $(this).is(':checked');
        $('.coupon-cust-row-cb').each(function () {
            $(this).prop('checked', checked);
            const id = Number($(this).val());
            if (checked) selectedCustomerIds.add(id);
            else selectedCustomerIds.delete(id);
        });
        renderSelectedInputs();
    });

    syncIssueModeUI();
    renderSelectedInputs();

    let metaTemplatesMap = {};
    try {
        metaTemplatesMap = JSON.parse($('#coupon-meta-template-select').attr('data-templates') || '{}');
    } catch (e) {
        metaTemplatesMap = {};
    }

    function syncMetaTemplatePreview() {
        const val = $('#coupon-meta-template-select').val() || '';
        $('#coupon-meta-custom-wrap').toggleClass('d-none', val !== '__custom__');
        const info = metaTemplatesMap[val] || null;
        if (info) {
            $('#coupon-meta-preview-body').text(info.body || '');
            const varsTxt = (info.vars || []).map((v, i) => '{' + '{' + (i + 1) + '}' + '} = ' + v).join(' | ');
            $('#coupon-meta-preview-vars').text('Variables: ' + varsTxt);
            $('#coupon-meta-preview-box').removeClass('d-none');
        } else {
            $('#coupon-meta-preview-box').addClass('d-none');
        }
    }
    $('#coupon-meta-template-select').on('change', syncMetaTemplatePreview);
    syncMetaTemplatePreview();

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
