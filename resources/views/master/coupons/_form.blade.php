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
        <input type="date" name="starts_at" value="{{ old('starts_at', isset($coupon) && $coupon->starts_at ? $coupon->starts_at->format('Y-m-d') : '') }}" class="form-control">
    </div>
    <div class="col-md-2 form-group">
        <label class="font-weight-bold">Ends At</label>
        <input type="date" name="ends_at" value="{{ old('ends_at', isset($coupon) && $coupon->ends_at ? $coupon->ends_at->format('Y-m-d') : '') }}" class="form-control">
    </div>
</div>

<div class="row">
    <div class="col-md-4 form-group">
        <label class="font-weight-bold">Include Items (if Item-wise)</label>
        <select name="included_item_ids[]" class="form-control select2" multiple>
            @foreach($items as $id => $name)
                <option value="{{ $id }}" @selected(in_array($id, old('included_item_ids', $selectedIncludedItems)))>{{ $name }}</option>
            @endforeach
        </select>
    </div>
    <div class="col-md-4 form-group">
        <label class="font-weight-bold">Include Brands (if Brand-wise)</label>
        <select name="included_brand_ids[]" class="form-control select2" multiple>
            @foreach($brands as $id => $name)
                <option value="{{ $id }}" @selected(in_array($id, old('included_brand_ids', $selectedIncludedBrands)))>{{ $name }}</option>
            @endforeach
        </select>
    </div>
    <div class="col-md-4 form-group">
        <label class="font-weight-bold">Include Categories (if Category-wise)</label>
        <select name="included_category_ids[]" class="form-control select2" multiple>
            @foreach($categories as $id => $name)
                <option value="{{ $id }}" @selected(in_array($id, old('included_category_ids', $selectedIncludedCategories)))>{{ $name }}</option>
            @endforeach
        </select>
    </div>
</div>

<div class="row">
    <div class="col-md-6 form-group">
        <label class="font-weight-bold text-danger">Excluded Items (Coupon Will Skip These)</label>
        <select name="excluded_item_ids[]" class="form-control select2" multiple>
            @foreach($items as $id => $name)
                <option value="{{ $id }}" @selected(in_array($id, old('excluded_item_ids', $selectedExcludedItems)))>{{ $name }}</option>
            @endforeach
        </select>
    </div>
    <div class="col-md-6 form-group">
        <label class="font-weight-bold text-danger">Excluded Brands</label>
        <select name="excluded_brand_ids[]" class="form-control select2" multiple>
            @foreach($brands as $id => $name)
                <option value="{{ $id }}" @selected(in_array($id, old('excluded_brand_ids', $selectedExcludedBrands)))>{{ $name }}</option>
            @endforeach
        </select>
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
