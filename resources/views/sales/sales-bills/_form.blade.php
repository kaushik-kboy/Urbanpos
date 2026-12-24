@php
    $bill = $salesBill ?? null;
    $oldItems = old('items');
    $existingItems = !empty($oldItems) ? collect($oldItems) : ($bill?->items ?? ($convertedItems ?? collect()));
    $selectedCust = old('customer_id', old('header.customer_id', $bill->customer_id ?? ($sourceQuotation->customer_id ?? ($sourceOrder->customer_id ?? ($sourceDeliveryNote->customer_id ?? '')))));
    $selectedBranch = old('branch_id', old('header.branch_id', $bill->branch_id ?? ($sourceQuotation->branch_id ?? ($sourceOrder->branch_id ?? ($sourceDeliveryNote->branch_id ?? (session('active_branch_id') ?: (auth()->user()?->branch_id ?: (\App\Models\Branch::value('id') ?? 1))))))));
    $selectedSalesType = old('sales_type', old('header.sales_type', $bill->sales_type ?? ($sourceQuotation->sales_type ?? ($sourceOrder->sales_type ?? 'Local'))));
    $billNumberVal = old('bill_number', $bill->bill_number ?? ($nextBillNumber ?? ''));
@endphp

@push('css')
<style>
.batch-row-selected {
    background-color: #d1ecf1 !important;
    outline: 2px solid #17a2b8 !important;
    box-shadow: inset 0 0 0 2px #17a2b8;
}
.batch-row-selected td {
    font-weight: 700 !important;
}
.batch-nav-row {
    cursor: pointer;
}
.sb-exp-date[readonly] {
    pointer-events: none !important;
    user-select: none !important;
}
.sb-exp-date[readonly]::-webkit-calendar-picker-indicator {
    display: none !important;
}

/* =========================================================================
   DESKTOP & LANDSCAPE DISPLAYS (min-width: 992px and min-height: 550px)
   Single-screen fixed layout: NO page-level vertical scroller
   ========================================================================= */
@media (min-width: 992px) and (min-height: 550px) {
    html, body {
        overflow: hidden !important;
        height: 100vh !important;
        max-height: 100vh !important;
    }
    body {
        padding-bottom: 38px !important;
    }
    .wrapper {
        overflow: hidden !important;
        height: 100vh !important;
        max-height: 100vh !important;
    }
    .content-wrapper {
        min-height: auto !important;
        overflow: hidden !important;
        max-height: calc(100vh - 38px) !important;
    }
    .content-header {
        padding: 3px 0.5rem !important;
    }
    .content-wrapper > .content {
        padding: 0 0.5rem 0 0.5rem !important;
        overflow: hidden !important;
    }
    .sb-items-scroll-container {
        height: calc(100vh - 360px);
        max-height: calc(100vh - 360px);
        min-height: 200px;
    }
}

/* =========================================================================
   TABLETS, SMALL SCREENS & SHORT VIEWPORTS (< 992px or height < 550px)
   Smooth page scroll enabled so all fields and tables remain 100% accessible
   ========================================================================= */
@media (max-width: 991.98px), (max-height: 549.98px) {
    html, body {
        overflow-y: auto !important;
        height: auto !important;
        max-height: none !important;
        padding-bottom: 44px !important;
    }
    .wrapper {
        overflow: visible !important;
        height: auto !important;
        max-height: none !important;
    }
    .content-wrapper {
        overflow: visible !important;
        max-height: none !important;
    }
    .content-wrapper > .content {
        overflow: visible !important;
        padding: 0 0.5rem 0.5rem 0.5rem !important;
    }
    .sb-items-scroll-container {
        min-height: 220px;
        max-height: 50vh;
    }
    .sb-rich-footer {
        position: sticky;
        bottom: 38px;
        z-index: 1020;
    }
}

/* =========================================================================
   MOBILE SCREENS (< 576px)
   Stack footer actions and optimize touch inputs
   ========================================================================= */
@media (max-width: 575.98px) {
    .sb-rich-footer {
        flex-direction: column !important;
        align-items: stretch !important;
        gap: 6px;
        padding: 0.4rem 0.5rem !important;
    }
    .sb-rich-footer .d-flex {
        justify-content: space-between;
    }
    .content-header h1 {
        font-size: 1rem !important;
    }
    #sb-header-fields-grid label,
    #sb-additional-fields-grid label {
        font-size: 0.75rem !important;
    }
}

.main-footer, footer.main-footer {
    display: none !important;
    height: 0 !important;
    min-height: 0 !important;
    padding: 0 !important;
    margin: 0 !important;
    border: none !important;
    visibility: hidden !important;
    overflow: hidden !important;
}
.card-body {
    padding: 0.25rem 0.65rem 0.15rem 0.65rem !important;
}
.sb-compact-section-header {
    margin-bottom: 0.1rem !important;
}
.sb-compact-section-header h5, 
.sb-compact-section-header h6 {
    font-size: 0.85rem !important;
    font-weight: 700;
    margin-bottom: 0 !important;
}
.sb-divider-compact {
    margin-top: 0.15rem !important;
    margin-bottom: 0.15rem !important;
    border-color: #e9ecef;
}
#sb-header-fields-grid .form-group,
#sb-additional-fields-grid .form-group {
    margin-bottom: 0.12rem !important;
}
#sb-header-fields-grid .form-group > label,
#sb-additional-fields-grid .form-group > label {
    height: 18px !important;
    min-height: 18px !important;
    max-height: 18px !important;
    line-height: 18px !important;
    margin-bottom: 2px !important;
    display: flex !important;
    align-items: center !important;
    justify-content: flex-start !important;
    gap: 3px !important;
}
#sb-header-fields-grid .form-group > .d-flex,
#sb-additional-fields-grid .form-group > .d-flex {
    height: 18px !important;
    min-height: 18px !important;
    max-height: 18px !important;
    line-height: 18px !important;
    margin-bottom: 2px !important;
    display: flex !important;
    align-items: center !important;
    justify-content: space-between !important;
}
#sb-header-fields-grid .form-group > .d-flex label,
#sb-additional-fields-grid .form-group > .d-flex label {
    height: 18px !important;
    min-height: 18px !important;
    max-height: 18px !important;
    line-height: 18px !important;
    margin-bottom: 0 !important;
    display: inline-flex !important;
    align-items: center !important;
    justify-content: flex-start !important;
    gap: 3px !important;
}
#sb-header-fields-grid label,
#sb-additional-fields-grid label {
    font-size: 0.73rem !important;
    margin-bottom: 0 !important;
    font-weight: 600 !important;
    color: #495057 !important;
    white-space: nowrap !important;
    overflow: hidden !important;
    text-overflow: ellipsis !important;
    line-height: 18px !important;
}
#sb-header-fields-grid label i,
#sb-additional-fields-grid label i {
    margin-right: 3px !important;
}
#sb-header-fields-grid label .text-danger,
#sb-additional-fields-grid label .text-danger {
    margin-left: 2px !important;
}
/* Customer Invoices Modal styles */
#cim-table-wrap {
    max-height: 380px;
    overflow-y: auto;
}
.cim-row {
    cursor: pointer;
    user-select: none;
    transition: background-color 0.12s ease-in-out;
}
.cim-row:hover {
    background-color: #f1f8ff !important;
}
.cim-row.cim-row-selected,
.cim-row.table-primary {
    background-color: #d1ecf1 !important;
    color: #0c5460 !important;
    outline: 2px solid #17a2b8;
    position: relative;
    z-index: 1;
}
.cim-row.cim-row-selected td,
.cim-row.table-primary td {
    background-color: #d1ecf1 !important;
    font-weight: 600;
}
#btn-quick-add-customer {
    height: 16px !important;
    line-height: 14px !important;
    padding: 0 4px !important;
    font-size: 9.5px !important;
    border-radius: 2px !important;
    margin: 0 !important;
}
#sb-header-fields-grid .form-control,
#sb-additional-fields-grid .form-control,
#sb-header-fields-grid .select2-container .select2-selection--single,
#sb-additional-fields-grid .select2-container .select2-selection--single {
    height: 26px !important;
    min-height: 26px !important;
    max-height: 26px !important;
    font-size: 0.80rem !important;
    line-height: 24px !important;
    padding: 0 0.4rem !important;
    box-sizing: border-box !important;
    border-radius: 3px !important;
}
#sb-header-fields-grid .select2-container--default .select2-selection--single .select2-selection__rendered,
#sb-additional-fields-grid .select2-container--default .select2-selection--single .select2-selection__rendered {
    line-height: 24px !important;
    padding-left: 0.35rem !important;
    padding-right: 18px !important;
    font-size: 0.80rem !important;
}
#sb-header-fields-grid .select2-container--default .select2-selection--single .select2-selection__arrow,
#sb-additional-fields-grid .select2-container--default .select2-selection--single .select2-selection__arrow {
    height: 24px !important;
    top: 1px !important;
    right: 2px !important;
}
#sb-header-fields-grid input[type="datetime-local"],
#sb-header-fields-grid input[type="time"] {
    height: 26px !important;
    min-height: 26px !important;
    max-height: 26px !important;
    line-height: 24px !important;
    padding: 0 0.35rem !important;
    font-size: 0.80rem !important;
    box-sizing: border-box !important;
}
#sb-header-fields-grid input[type="datetime-local"]::-webkit-calendar-picker-indicator,
#sb-header-fields-grid input[type="time"]::-webkit-calendar-picker-indicator {
    padding: 0 !important;
    margin: 0 !important;
    cursor: pointer;
}
#sb-header-fields-grid input[type="datetime-local"]::-webkit-datetime-edit,
#sb-header-fields-grid input[type="time"]::-webkit-datetime-edit {
    padding: 0 !important;
    line-height: 24px !important;
}
#sb-additional-fields-grid textarea.form-control {
    height: 26px !important;
    min-height: 26px !important;
    padding: 0.1rem 0.4rem;
    font-size: 0.80rem;
    resize: none;
}

/* Scrollable Items Container & Sticky Header - only table scrolls internally */
.sb-items-scroll-container {
    overflow-y: auto !important;
    overflow-x: auto !important;
    position: relative;
    border: 1px solid #ced4da;
    border-radius: 4px;
    background-color: #fff;
}
.sb-items-scroll-container #sb-items-table thead th {
    position: sticky;
    top: 0;
    background-color: #f4f6f9 !important;
    z-index: 5;
    box-shadow: inset 0 -1px 0 #dee2e6, 0 1px 2px rgba(0, 0, 0, 0.06);
    padding-top: 0.2rem;
    padding-bottom: 0.2rem;
    font-size: 0.78rem;
}
.sb-items-scroll-container #sb-items-table tfoot td {
    position: sticky;
    bottom: 0;
    background-color: #f8f9fa !important;
    z-index: 4;
    box-shadow: inset 0 1px 0 #dee2e6;
    padding-top: 0.2rem;
    padding-bottom: 0.2rem;
    font-size: 0.80rem;
}

/* Ensure Item Description stays wide and legible */
#sb-items-table [data-col-key="item"] {
    min-width: 250px !important;
}
#sb-items-table .sb-item-desc {
    min-width: 240px !important;
    font-size: 0.82rem;
}

/* Dense table row padding */
.table-items-dense td {
    padding: 0.12rem 0.25rem !important;
    vertical-align: middle !important;
}
.table-items-dense .form-control-sm {
    height: 24px !important;
    padding: 0.05rem 0.3rem;
    font-size: 0.80rem;
}

/* Rich Pinned POS Footer */
.sb-rich-footer {
    position: sticky;
    bottom: 0;
    z-index: 10;
    background-color: #f8f9fa !important;
    border-top: 2px solid #dee2e6 !important;
    box-shadow: 0 -2px 6px rgba(0, 0, 0, 0.04);
    padding: 0.25rem 0.65rem !important;
}

/* F2 Item Search Modal — larger row padding & font */
#isl-items-table tbody td {
    padding: 0.45rem 0.65rem !important;
    font-size: 0.97rem !important;
    vertical-align: middle !important;
}
#isl-items-table tbody tr:hover td {
    background-color: #f1f8ff !important;
}
</style>
@endpush

@if(isset($sourceQuotation))
    <div class="alert alert-info py-2 mb-3 shadow-sm border-0">
        <i class="fas fa-info-circle mr-1"></i> Converting from <strong>Sales Quotation #{{ $sourceQuotation->quotation_number }}</strong> (Customer: {{ $sourceQuotation->customer?->name }}).
        <input type="hidden" name="from_quotation_id" value="{{ $sourceQuotation->id }}">
    </div>
@elseif(isset($sourceOrder))
    <div class="alert alert-info py-2 mb-3 shadow-sm border-0">
        <i class="fas fa-info-circle mr-1"></i> Converting from <strong>Sales Order #{{ $sourceOrder->order_number }}</strong> (Customer: {{ $sourceOrder->customer?->name }}).
        <input type="hidden" name="from_order_id" value="{{ $sourceOrder->id }}">
    </div>
@elseif(isset($sourceDeliveryNote))
    <div class="alert alert-info py-2 mb-3 shadow-sm border-0">
        <i class="fas fa-truck mr-1"></i> Converting from <strong>Delivery Note #{{ $sourceDeliveryNote->delivery_number }}</strong> (Customer: {{ $sourceDeliveryNote->customer?->name }}). <em>Stock was already deducted upon dispatch.</em>
        <input type="hidden" name="sales_delivery_note_id" value="{{ $sourceDeliveryNote->id }}">
    </div>
@endif

<div class="d-flex justify-content-between align-items-center mb-1 sb-compact-section-header">
    <h5 class="mb-0"><i class="fas fa-file-invoice mr-1 text-primary"></i> Bill Header</h5>
    <div class="d-flex align-items-center">
        <x-form-layout-customizer 
            form-key="sales_bills.header" 
            container-id="sb-header-fields-grid" 
            button-text="Customize Layout" 
            button-class="btn btn-outline-primary btn-xs font-weight-bold mr-2 shadow-sm" />
        @if(empty($bill?->id))
        <button type="button" id="btn-customer-invoices" class="btn btn-outline-info btn-sm font-weight-bold" disabled title="Select a customer first to view their invoice history">
            <i class="fas fa-file-invoice mr-1"></i> Invoices <span id="badge-cust-invoices-count" class="badge badge-info ml-1 d-none">0</span>
        </button>
        @endif
    </div>
</div>
<input type="hidden" name="posting_key" id="sb-posting-key" value="{{ old('posting_key', (string) \Illuminate\Support\Str::uuid()) }}">

<div class="row g-2 form-fields-grid" id="sb-header-fields-grid">
    {{-- Bill Number --}}
    <div class="field-wrapper col-lg-2 col-md-3 col-sm-4" data-field="bill_number" data-default-order="1">
        @if(!empty($bill?->id))
            <div class="form-group mb-1">
                <label class="font-weight-bold mb-1">Bill No</label>
                <input type="text" name="bill_number" class="form-control font-weight-bold bg-light" value="{{ $bill->bill_number }}" readonly>
            </div>
        @else
            <div class="form-group mb-1">
                <label class="font-weight-bold">Bill No</label>
                <div class="input-group">
                    <input type="text" name="bill_number" class="form-control font-weight-bold bg-light" value="{{ old('bill_number', '') }}" placeholder="Auto" readonly>
                    <div class="input-group-append">
                        <span class="input-group-text bg-white text-muted px-1 small" title="Auto-Generated on Save">
                            <i class="fas fa-lock text-secondary"></i>
                        </span>
                    </div>
                </div>
            </div>
        @endif
    </div>

    {{-- Customer --}}
    <div class="field-wrapper col-lg-3 col-md-3 col-sm-6" data-field="customer_id" data-default-order="2" data-core="1">
        <div class="form-group mb-1">
            <div class="d-flex justify-content-between align-items-center mb-1">
                <label for="customer_id" class="font-weight-bold mb-0">
                    <i class="fas fa-user text-primary mr-1"></i> Customer <span class="text-danger">*</span>
                    @if(!empty($bill?->id))
                        <span class="badge badge-warning text-dark font-weight-bold ml-1" title="Customer cannot be changed when editing bill"><i class="fas fa-lock mr-1"></i>Locked</span>
                    @endif
                </label>
                @if(empty($bill?->id))
                <button type="button" id="btn-quick-add-customer" class="btn btn-outline-primary btn-xs py-0 font-weight-bold" style="font-size: 10px;">
                    <i class="fas fa-user-plus mr-1"></i> + New
                </button>
                @endif
            </div>
            {{-- Customer is strictly locked on edit --}}
            <select name="customer_id" id="customer_id" class="form-control select2" data-sequential-optional="1" @if(!empty($bill?->id)) disabled style="background-color: #e9ecef !important; pointer-events: none; cursor: not-allowed;" @endif>
                <option value="">-- Search Customer by Name or Mobile --</option>
                @foreach ($customers as $id => $name)
                    <option value="{{ $id }}" @selected($selectedCust == $id)>{{ $name }}</option>
                @endforeach
            </select>
            @if(!empty($bill?->id))
                <input type="hidden" name="customer_id" value="{{ $bill->customer_id }}">
            @endif
        </div>
        {{-- Customer Outstanding / Ledger Badge --}}
        <div id="sb-customer-outstanding-badge" class="alert alert-light border py-1 px-3 d-none mb-1 shadow-sm align-items-center justify-content-between" style="font-size: 0.85rem;" title="Customer Ledger Balance (Click to open in Indian Pet Company)">
            <div>
                <i class="fas fa-book-open text-primary mr-1"></i>
                <strong>Ledger:</strong>
            </div>
            <span id="sb-customer-outstanding-badge-inner" class="badge badge-success font-weight-bold px-2 py-1" style="font-size: 0.8rem; border-radius: 6px;">Pending: ₹ 0.00</span>
        </div>
        <div id="sb-customer-loyalty-badge" class="alert alert-light border py-1 px-3 d-none mb-1 shadow-sm align-items-center justify-content-between">
            <div>
                <i class="fas fa-coins text-warning mr-1"></i>
                <strong>Loyalty:</strong> <span id="sb-loyalty-pts" class="text-primary font-weight-bold">0.00</span> pts
                <span class="text-muted">(≈ ₹<span id="sb-loyalty-val">0.00</span>)</span>
            </div>
            <span id="sb-loyalty-notice" class="badge badge-success"></span>
        </div>
    </div>

    {{-- Automobile Workshop Details (Active ONLY when business_type == 'automobile') --}}
    @if(\App\Models\PosSetting::get('business_type') === 'automobile')
    <div class="field-wrapper col-lg-3 col-md-3 col-sm-6" data-field="vehicle_no">
        <div class="form-group mb-1">
            <label for="vehicle_no" class="font-weight-bold mb-1">
                <i class="fas fa-car text-primary mr-1"></i> Vehicle Number
            </label>
            <input type="text" name="vehicle_no" id="vehicle_no" class="form-control text-uppercase font-weight-bold" value="{{ old('vehicle_no', $bill->vehicle_no ?? '') }}" placeholder="e.g. RJ-14-CB-1234">
        </div>
    </div>
    <div class="field-wrapper col-lg-3 col-md-3 col-sm-6" data-field="odometer_km">
        <div class="form-group mb-1">
            <label for="odometer_km" class="font-weight-bold mb-1">
                <i class="fas fa-tachometer-alt text-info mr-1"></i> Odometer (KM)
            </label>
            <input type="number" name="odometer_km" id="odometer_km" class="form-control" value="{{ old('odometer_km', $bill->odometer_km ?? '') }}" placeholder="e.g. 42500">
        </div>
    </div>
    <div class="field-wrapper col-lg-3 col-md-3 col-sm-6" data-field="mechanic_name">
        <div class="form-group mb-1">
            <label for="mechanic_name" class="font-weight-bold mb-1">
                <i class="fas fa-wrench text-warning mr-1"></i> Mechanic / Technician
            </label>
            <input type="text" name="mechanic_name" id="mechanic_name" class="form-control" value="{{ old('mechanic_name', $bill->mechanic_name ?? '') }}" placeholder="Technician Name">
        </div>
    </div>
    @endif

    {{-- Branch (Hidden input, active branch controlled at top navbar) --}}
    <input type="hidden" name="branch_id" value="{{ $selectedBranch }}" id="sales_bill_branch_id">

    {{-- Staff / Biller (Branch-wise) --}}
    <div class="field-wrapper col-lg-3 col-md-3 col-sm-6" data-field="user_id" data-default-order="3">
        <div class="form-group mb-1">
            <label class="font-weight-bold mb-1" for="sales_biller_user_id"><i class="fas fa-user-check text-primary mr-1"></i> Biller / Staff</label>
            <select name="user_id" id="sales_biller_user_id" class="form-control select2" required>
                @foreach ($branchStaff as $stId => $stName)
                    <option value="{{ $stId }}" @selected(($selectedStaffId ?? auth()->id()) == $stId)>{{ $stName }}</option>
                @endforeach
            </select>
        </div>
    </div>

    {{-- Bill Date & Time --}}
    @php
        $isBillDateReadonly = app(\App\Services\DynamicValidationService::class)->isFieldReadonly('sales_bills', 'bill_date');
    @endphp
    <div class="field-wrapper col-lg-3 col-md-3 col-sm-6" data-field="bill_date" data-default-order="4" data-core="1">
        <div class="form-group mb-1">
            <div class="d-flex justify-content-between align-items-center mb-1">
                <label class="font-weight-bold mb-0" for="bill_date">
                    <i class="far fa-calendar-alt text-primary mr-1"></i> Bill Date & Time <span class="text-danger">*</span>
                </label>
                @if($isBillDateReadonly)
                    <span class="badge badge-secondary small" title="Read-only mode enabled in Form Validations"><i class="fas fa-lock mr-1"></i>Read-Only</span>
                @endif
            </div>
            @php
                $billDateVal = now()->setTimezone('Asia/Kolkata');
                if (isset($bill) && $bill->bill_date) {
                    $billDateVal = $bill->bill_date->copy()->setTimezone('Asia/Kolkata');
                    if ($billDateVal->format('H:i:s') === '00:00:00' && $bill->created_at) {
                        $billDateVal = $billDateVal->setTimeFrom($bill->created_at->copy()->setTimezone('Asia/Kolkata'));
                    }
                }
            @endphp
            <div class="input-group">
                <input type="datetime-local" name="bill_date" id="bill_date" 
                       class="form-control @error('bill_date') is-invalid @enderror" 
                       value="{{ old('bill_date', $billDateVal->format('Y-m-d\TH:i')) }}" 
                       min="2020-01-01T00:00" max="{{ now()->setTimezone('Asia/Kolkata')->addMinutes(5)->format('Y-m-d\TH:i') }}" 
                       @if($isBillDateReadonly) readonly tabindex="-1" style="background-color: #e9ecef !important; pointer-events: none; cursor: not-allowed;" onkeydown="return false;" @endif
                       required>
                @if($isBillDateReadonly)
                    <div class="input-group-append">
                        <span class="input-group-text bg-light text-muted" title="Locked by Form Validations"><i class="fas fa-lock text-secondary"></i></span>
                    </div>
                @endif
            </div>
            @error('bill_date')
                <div class="invalid-feedback d-block">{{ $message }}</div>
            @enderror
        </div>
    </div>

    {{-- Invoice Type --}}
    <div class="field-wrapper col-lg-3 col-md-3 col-sm-6" data-field="invoice_type" data-default-order="5">
        <div class="form-group mb-1">
            <div class="d-flex justify-content-between align-items-center mb-1">
                <label class="font-weight-bold mb-0" for="invoice_type">
                    <i class="fas fa-file-invoice text-primary mr-1"></i> Invoice Type <span class="text-danger">*</span>
                </label>
                <span class="text-warning small d-none" id="invoice-type-lock-indicator" title="Locked from Customer Master"><i class="fas fa-lock" title="Customer Locked"></i></span>
            </div>
            <select name="invoice_type" id="invoice_type" class="form-control select2" required>
                @foreach (($customerTypes ?? ['Retail Invoice' => 'Retail Invoice', 'Tax Invoice' => 'Tax Invoice', 'Exempted' => 'Exempted']) as $val => $txt)
                    <option value="{{ $val }}" @selected(old('invoice_type', $bill->invoice_type ?? 'Retail Invoice') == $val)>{{ $txt }}</option>
                @endforeach
            </select>
        </div>
    </div>

    {{-- Delivery Type (Hidden for shop-only counter billing) --}}
    <div class="field-wrapper col-lg-3 col-md-3 col-sm-6 d-none" data-field="delivery_type" data-default-order="6">
        <div class="form-group mb-1">
            <label class="font-weight-bold mb-1" for="delivery_type">
                <i class="fas fa-truck text-primary mr-1"></i> Delivery Type <span class="text-danger">*</span>
            </label>
            <select name="delivery_type" id="delivery_type" class="form-control select2">
                @foreach (['Pickup' => 'Pickup', 'Delivered' => 'Delivered', 'Home Delivery' => 'Home Delivery'] as $val => $txt)
                    <option value="{{ $val }}" @selected(old('delivery_type', $bill->delivery_type ?? 'Pickup') == $val)>{{ $txt }}</option>
                @endforeach
            </select>
        </div>
    </div>

    {{-- Delivery Time (Hidden for shop-only counter billing) --}}
    <div class="field-wrapper col-lg-3 col-md-3 col-sm-6 d-none" data-field="delivery_time" data-default-order="7">
        <div class="form-group mb-1">
            <label class="font-weight-bold mb-1" for="delivery_time">
                <i class="far fa-clock text-primary mr-1"></i> Delivery Time
            </label>
            <input type="time" name="delivery_time" id="delivery_time" 
                   class="form-control @error('delivery_time') is-invalid @enderror" 
                   value="{{ old('delivery_time', $bill->delivery_time ?? '') }}">
        </div>
    </div>

    {{-- Sales Bill Type (Hidden - not required on Ramdev Sales Bill form) --}}
    <input type="hidden" name="sales_type" id="sales_type" value="{{ old('sales_type', $selectedSalesType ?? 'Retail') ?: 'Retail' }}">

    {{-- Purchase Type (Local / Interstate - Locked to Customer Master) --}}
    <div class="field-wrapper col-lg-3 col-md-3 col-sm-6" data-field="purchase_type" data-default-order="8.5">
        <div class="form-group mb-1">
            <div class="d-flex justify-content-between align-items-center mb-1">
                <label class="font-weight-bold mb-0" for="purchase_type">
                    <i class="fas fa-map-marker-alt text-primary mr-1"></i> Purchase Type <span class="text-danger">*</span>
                </label>
                <span class="badge badge-light border text-secondary font-weight-normal py-0 px-1" title="Determined from Customer Master and cannot be changed" style="font-size: 0.72rem;">
                    <i class="fas fa-lock mr-1"></i>Locked
                </span>
            </div>
            <select id="purchase_type" class="form-control select2" disabled style="background-color: #e9ecef !important; pointer-events: none; cursor: not-allowed;" title="Purchase Type comes from Customer Master and cannot be changed">
                <option value="Local" @selected(old('purchase_type', $bill->purchase_type ?? 'Local') === 'Local')>Local</option>
                <option value="Interstate" @selected(old('purchase_type', $bill->purchase_type ?? '') === 'Interstate')>Interstate</option>
            </select>
            <input type="hidden" name="purchase_type" id="hidden-purchase-type" value="{{ old('purchase_type', $bill->purchase_type ?? 'Local') }}">
        </div>
    </div>

    {{-- Payment Type --}}
    <div class="field-wrapper col-lg-3 col-md-3 col-sm-6" data-field="payment_type" data-default-order="9">
        <div class="form-group mb-1">
            <label class="font-weight-bold mb-1" for="payment_type">
                <i class="fas fa-money-bill-wave text-primary mr-1"></i> Payment Mode
            </label>
            <select name="payment_type" id="payment_type" class="form-control select2">
                @foreach (['Cash' => 'Cash', 'UPI' => 'UPI', 'Card' => 'Card', 'Credit' => 'Credit', 'Bank Transfer' => 'Bank Transfer', 'Cheque' => 'Cheque'] as $val => $txt)
                    <option value="{{ $val }}" @selected(old('payment_type', ($bill && $bill->payment_type && strtolower($bill->payment_type) !== 'none') ? $bill->payment_type : 'Cash') == $val)>{{ $txt }}</option>
                @endforeach
            </select>
        </div>
    </div>
</div>

{{-- Unsaved Bill Draft Recovery Alert Banner --}}
@if(empty($bill?->id))
<div id="sb-draft-recovery-alert" class="alert alert-warning py-1 px-3 mb-1 shadow-sm d-none align-items-center justify-content-between" style="font-size: 0.85rem;">
    <div>
        <i class="fas fa-history mr-2 text-dark"></i>
        <strong>Draft Found!</strong> Saved from <span id="sb-draft-saved-time" class="font-weight-bold text-dark"></span> (<span id="sb-draft-item-count" class="badge badge-dark">0</span> items).
    </div>
    <div>
        <button type="button" class="btn btn-success btn-xs font-weight-bold px-2 py-0 shadow-sm mr-1" id="btn-restore-bill-draft">
            <i class="fas fa-undo mr-1"></i> Restore
        </button>
        <button type="button" class="btn btn-outline-secondary btn-xs py-0 px-2" id="btn-discard-bill-draft">
            <i class="fas fa-trash-alt mr-1"></i> Discard
        </button>
    </div>
</div>
@endif

@php
    $rawSbBranch = $selectedBranch ?? session('active_branch_id');
    $resolvedSbBranchId = is_numeric($rawSbBranch) ? (int) $rawSbBranch : (auth()->user()?->branch_id ?: 1);
    $formBranchGst = \App\Models\Branch::find($resolvedSbBranchId)?->isGstBillingEnabled() ?? true;
    $sbItemColumns = [
        'seq'          => ['label' => '#', 'default' => true],
        'code'         => ['label' => 'Code / Barcode', 'default' => true],
        'item'         => ['label' => 'Item Description', 'default' => true],
        'expiry'       => ['label' => 'Exp Date', 'default' => false],
        'qty'          => ['label' => 'Qty', 'default' => true],
        'sell_price'   => ['label' => 'Sell Price', 'default' => true],
        'mrp'          => ['label' => 'MRP', 'default' => true],
        'disc_percent' => ['label' => 'Disc %', 'default' => true],
        'disc_amt'     => ['label' => 'Disc Amt', 'default' => true],
        'gst_percent'  => ['label' => 'GST %', 'default' => $formBranchGst],
        'gst_amt'      => ['label' => 'GST Amt', 'default' => $formBranchGst],
        'net_amt'      => ['label' => 'Net Amount', 'default' => true],
        'actions'      => ['label' => 'Actions', 'default' => true],
    ];
@endphp

<hr class="sb-divider-compact">
<div class="d-flex justify-content-between align-items-center mb-1 sb-compact-section-header">
    <h6 class="mb-0 font-weight-bold text-dark"><i class="fas fa-boxes mr-1 text-primary"></i> Bill Items</h6>
    <div class="d-flex align-items-center">
        <button type="button" id="sb-add-row" class="btn btn-primary btn-xs font-weight-bold mr-2" title="Add new row (F3)"><i class="fas fa-plus"></i> Add Row</button>
        <button type="button" id="sb-btn-quick-item" class="btn btn-success btn-xs font-weight-bold mr-2" data-toggle="modal" data-target="#sbQuickItemModal" title="Quick Create New Item & Add to Bill"><i class="fas fa-plus-circle"></i> Quick Item</button>
        <button type="button" class="btn btn-outline-danger btn-xs mr-2 btn-reset-table" id="sb-btn-reset-table" title="Clear all table items and reset to 1 empty row"><i class="fas fa-trash-alt mr-1"></i> Reset Table</button>
        <x-table-column-customizer
            table-key="{{ ($formBranchGst ?? true) ? 'sales.sales-bills.items.gst' : 'sales.sales-bills.items.nongst' }}"
            table-id="sb-items-table"
            :columns="$sbItemColumns"
        />
    </div>
</div>

<div class="table-responsive sb-items-scroll-container">
    <table class="table table-sm table-bordered table-items-dense mb-0" id="sb-items-table">
        <thead class="bg-light">
            <tr>
                <th style="width: 35px;" class="text-center" data-col-key="seq">#</th>
                <th style="width: 120px;" data-col-key="code">Code / Barcode</th>
                <th style="min-width: 250px;" data-col-key="item">Item Description</th>
                <th style="width: 140px;" class="d-none" data-col-key="expiry">Exp Date</th>
                <th style="width: 85px;" class="text-right" data-col-key="qty">Qty</th>
                <th style="width: 100px;" class="text-right" data-col-key="sell_price">Sell Price</th>
                <th style="width: 100px;" class="text-right" data-col-key="mrp">MRP</th>
                <th style="width: 48px;" class="text-right" data-col-key="disc_percent">Disc %</th>
                <th style="width: 80px;" class="text-right" data-col-key="disc_amt">Disc Amt</th>
                <th style="width: 45px;" class="text-right {{ !($formBranchGst ?? true) ? 'd-none' : '' }}" data-col-key="gst_percent">GST %</th>
                <th style="width: 80px;" class="text-right {{ !($formBranchGst ?? true) ? 'd-none' : '' }}" title="Included GST Amount" data-col-key="gst_amt">GST Amt</th>
                <th style="width: 95px;" class="text-right" data-col-key="net_amt">Net Amount</th>
                <th style="width: 65px;" class="text-center" data-col-key="actions"></th>
            </tr>
        </thead>
        <tbody id="sb-items-body">
            @forelse ($existingItems as $index => $line)
                @include('sales.sales-bills._item-row', ['items' => $items, 'index' => $index, 'line' => $line])
            @empty
                @include('sales.sales-bills._item-row', ['items' => $items, 'index' => 0, 'line' => null])
            @endforelse
        </tbody>
        <tfoot class="bg-light font-weight-bold">
            <tr>
                <td colspan="3" class="text-right align-middle">Totals:</td>
                <td class="align-middle d-none" data-col-key="expiry"></td>
                <td class="text-right align-middle text-primary font-weight-bold" id="footer-sb-qty"></td>
                <td colspan="2" class="align-middle"></td>
                <td colspan="2" class="text-right align-middle text-danger font-weight-bold" id="footer-sb-disc"></td>
                <td class="align-middle {{ !($formBranchGst ?? true) ? 'd-none' : '' }}" data-col-key="gst_percent"></td>
                <td class="text-right align-middle text-info font-weight-bold {{ !($formBranchGst ?? true) ? 'd-none' : '' }}" id="footer-sb-tax" data-col-key="gst_amt"></td>
                <td class="text-right align-middle text-success font-weight-bold" id="footer-sb-net"></td>
                <td></td>
            </tr>
        </tfoot>
    </table>
</div>

<hr class="sb-divider-compact">
<div class="d-flex justify-content-between align-items-center mb-1 sb-compact-section-header">
    <h6 class="mb-0 font-weight-bold text-dark"><i class="fas fa-calculator mr-1 text-primary"></i> Totals & Notes</h6>
    <x-form-layout-customizer 
        form-key="sales_bills.additional" 
        container-id="sb-additional-fields-grid" 
        button-text="Customize Layout" 
        button-class="btn btn-outline-primary btn-xs font-weight-bold shadow-sm" />
</div>


<div class="row g-2 form-fields-grid" id="sb-additional-fields-grid">
    <div class="field-wrapper col-lg-2 col-md-4 col-sm-6 col-6" data-field="round_off" data-label="Round off Amount" data-default-order="1">
        <div class="form-group mb-1">
            <label class="font-weight-bold mb-1" for="round_off">Round off</label>
            <input type="number" step="0.01" name="round_off" id="round_off" class="form-control" value="{{ old('round_off', $bill->round_off ?? 0) }}">
        </div>
    </div>
    <div class="field-wrapper col-lg-2 col-md-4 col-sm-6 col-6" data-field="bill_discount" data-label="Bill Discount" data-default-order="2">
        <div class="form-group mb-1">
            <label class="font-weight-bold mb-1 text-danger" for="bill_discount"><i class="fas fa-tag mr-1"></i>Bill Discount</label>
            <input type="number" step="0.01" min="0" name="bill_discount" id="bill_discount" class="form-control text-danger font-weight-bold" value="{{ old('bill_discount', $bill->bill_discount ?? 0) }}" placeholder="0.00">
        </div>
    </div>
    <div class="field-wrapper col-lg-2 col-md-4 col-sm-6 col-6" data-field="total_extra_cess" data-label="Total Extra Cess" data-default-order="3">
        <div class="form-group mb-1">
            <label class="font-weight-bold mb-1" for="total_extra_cess">Extra Cess</label>
            <input type="number" step="0.01" name="total_extra_cess" id="total_extra_cess" class="form-control" value="{{ old('total_extra_cess', $bill->total_extra_cess ?? 0) }}">
        </div>
    </div>
    <div class="field-wrapper col-lg-2 col-md-4 col-sm-6 col-6" data-field="gst_calamity_cess" data-label="GST Calamity Cess" data-default-order="4">
        <div class="form-group mb-1">
            <label class="font-weight-bold mb-1" for="gst_calamity_cess">Calamity Cess</label>
            <input type="number" step="0.01" name="gst_calamity_cess" id="gst_calamity_cess" class="form-control" value="{{ old('gst_calamity_cess', $bill->gst_calamity_cess ?? 0) }}">
        </div>
    </div>
    <div class="field-wrapper col-lg-2 col-md-4 col-sm-6 col-6" data-field="total_weight" data-label="Total Weight" data-default-order="5">
        <div class="form-group mb-1">
            <label class="font-weight-bold mb-1" for="total_weight">Total Weight</label>
            <input type="number" step="0.01" name="total_weight" id="total_weight" class="form-control" value="{{ old('total_weight', $bill->total_weight ?? 0) }}">
        </div>
    </div>
    <div class="field-wrapper col-lg-2 col-md-4 col-sm-6 col-6" data-field="remarks" data-label="Remarks" data-default-order="6">
        <div class="form-group mb-1">
            <label class="font-weight-bold mb-1" for="remarks">Remarks</label>
            <input type="text" name="remarks" id="remarks" class="form-control" placeholder="Remarks..." value="{{ old('remarks', $bill->remarks ?? '') }}">
        </div>
    </div>
    <div class="field-wrapper col-lg-2 col-md-4 col-sm-6 col-6" data-field="message" data-label="Message" data-default-order="7">
        <div class="form-group mb-1">
            <label class="font-weight-bold mb-1" for="message">Footer Message</label>
            <input type="text" name="message" id="message" class="form-control" placeholder="Footer msg..." value="{{ old('message', $bill->message ?? '') }}">
        </div>
    </div>
</div>

<x-custom-fields-renderer :module="'SalesBill'" :model="$bill ?? null" :cardStyle="true" />

<template id="sb-row-template">
    @include('sales.sales-bills._item-row', ['items' => $items, 'index' => '__INDEX__', 'line' => null])
</template>

<!-- ============================================================
     ITEM SEARCH MODAL — opens on Code/Barcode field focus
     ============================================================ -->
<div class="modal fade" id="sb-item-search-modal" tabindex="-1" role="dialog" aria-labelledby="sbItemSearchLabel" aria-hidden="true">
    <div class="modal-dialog" role="document" style="max-width: 98vw; width: 98vw; margin: 0.5rem auto;">
        <div class="modal-content">
            <div class="modal-header bg-dark text-white py-2">
                <h4 class="modal-title font-weight-bold" id="sbItemSearchLabel" style="font-size: 1.15rem; letter-spacing: 0.3px;">
                    <i class="fas fa-search mr-2"></i>Select Item
                </h4>
                <button type="button" class="close text-white" data-dismiss="modal" aria-label="Close">
                    <span aria-hidden="true">&times;</span>
                </button>
            </div>
            <div class="modal-body p-3">
                <!-- Filters -->
                <div class="row mb-3 align-items-center">
                    <div class="col-md-4">
                        <div class="input-group">
                            <div class="input-group-prepend">
                                <span class="input-group-text"><i class="fas fa-search"></i></span>
                            </div>
                            <input type="text" id="isl-filter-name" class="form-control" placeholder="Search product name, code or barcode…" autocomplete="off" style="font-size: 0.95rem; height: 36px;">
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="input-group">
                            <div class="input-group-prepend">
                                <span class="input-group-text"><i class="fas fa-barcode"></i></span>
                            </div>
                            <input type="text" id="isl-filter-code" class="form-control" placeholder="Filter by code…" autocomplete="off" style="font-size: 0.95rem; height: 36px;">
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="custom-control custom-checkbox ml-1">
                            <input type="checkbox" class="custom-control-input" id="isl-filter-show-all">
                            <label class="custom-control-label font-weight-bold text-dark" for="isl-filter-show-all" style="cursor: pointer; font-size: 0.92rem;">
                                <i class="fas fa-boxes text-primary mr-1"></i> Show All (Stock + Non-Stock)
                            </label>
                        </div>
                    </div>
                    <div class="col-md-2 text-right d-flex justify-content-end align-items-center">
                        <x-table-column-customizer table-key="modal.sales-bills.item-search" table-id="isl-items-table" button-class="btn btn-outline-secondary mr-2" button-text="Columns" title="Customize Columns & Order" />
                        <button type="button" id="isl-btn-clear" class="btn btn-outline-secondary" style="font-size: 0.92rem; height: 36px;">
                            <i class="fas fa-times mr-1"></i>Clear
                        </button>
                    </div>
                </div>

                <!-- Loading / No-results states -->
                <div id="isl-loading" class="text-center py-4 d-none">
                    <i class="fas fa-circle-notch fa-spin fa-2x text-primary"></i>
                    <p class="mt-2 text-muted">Loading items…</p>
                </div>
                <div id="isl-no-results" class="text-center py-4 d-none">
                    <i class="fas fa-inbox fa-2x text-muted"></i>
                    <p class="mt-2 text-muted">No items found.</p>
                </div>

                <!-- Items Table -->
                <div class="table-responsive" id="isl-table-wrap" style="max-height: 60vh; overflow-y: auto;">
                    <table class="table table-bordered table-hover mb-0" id="isl-items-table" style="font-size: 0.97rem;">
                        <thead class="bg-dark text-white">
                            <tr>
                                <th class="text-center" style="width: 44px; font-size: 0.9rem; padding: 0.5rem;" data-col-key="seq">#</th>
                                <th style="font-size: 0.9rem; padding: 0.5rem;" data-col-key="name">Product Name</th>
                                <th class="text-center" style="width: 150px; font-size: 0.9rem; padding: 0.5rem;" data-col-key="code">Code</th>
                                <th class="text-right" style="width: 110px; font-size: 0.9rem; padding: 0.5rem;" data-col-key="qty">Qty (Stock)</th>
                                <th class="text-right" style="width: 115px; font-size: 0.9rem; padding: 0.5rem;" data-col-key="sell_price">Sell Price</th>
                                <th class="text-right" style="width: 115px; font-size: 0.9rem; padding: 0.5rem;" data-col-key="mrp">MRP</th>
                                <th class="text-center" style="width: 90px; font-size: 0.9rem; padding: 0.5rem;" data-col-key="action">Select</th>
                            </tr>
                        </thead>
                        <tbody id="isl-items-body">
                            <!-- Populated dynamically -->
                        </tbody>
                    </table>
                </div>
                <div class="mt-2" id="isl-count-label" style="font-size: 0.92rem; color: #6c757d;"></div>
            </div>
            <div class="modal-footer py-2">
                <button type="button" class="btn btn-secondary" data-dismiss="modal" style="font-size: 0.95rem;">Close</button>
            </div>
        </div>
    </div>
</div>

<!-- Multiple Batches Selection Modal -->
<div class="modal fade" id="sb-batch-modal" tabindex="-1" role="dialog" aria-labelledby="sbBatchModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg" role="document">
        <div class="modal-content">
            <div class="modal-header bg-primary text-white py-2">
                <h5 class="modal-title" id="sbBatchModalLabel">
                    <i class="fas fa-layer-group mr-1"></i> Multiple Batches Available — Select Batch
                </h5>
                <button type="button" class="close text-white" data-dismiss="modal" aria-label="Close">
                    <span aria-hidden="true">&times;</span>
                </button>
            </div>
            <div class="modal-body p-3">
                <div class="alert alert-info py-2 mb-3 small font-weight-bold">
                    Item: <span id="modal-item-title" class="text-dark font-weight-bold"></span> | 
                    Code: <span id="modal-item-code" class="text-dark font-weight-bold"></span>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm table-bordered table-hover mb-0" id="modal-batches-table">
                        <thead class="bg-dark text-white">
                            <tr>
                                <th class="text-center" style="width: 40px;">#</th>
                                <th>Product Name</th>
                                <th class="text-center" style="width: 90px;">Code</th>
                                <th class="text-center d-none" style="width: 125px;">Expiry (Purchase Se)</th>
                                <th class="text-right" style="width: 85px;">Qty</th>
                                <th class="text-right" style="width: 95px;">Sell Price</th>
                                <th class="text-right" style="width: 95px;">MRP</th>
                                <th class="text-center" style="width: 85px;">Select</th>
                            </tr>
                        </thead>
                        <tbody id="modal-batches-body">
                            <!-- Populated dynamically via JS -->
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer py-2">
                <button type="button" class="btn btn-secondary btn-sm" data-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<!-- ============================================================
     QUICK CUSTOMER MASTER MODAL — Popup to Add Customer
     ============================================================ -->
<div class="modal fade" id="sb-quick-customer-modal" tabindex="-1" role="dialog" aria-labelledby="sbQuickCustLabel" aria-hidden="true">
    <div class="modal-dialog modal-md" role="document">
        <div class="modal-content shadow-lg border-primary">
            <div class="modal-header bg-primary text-white py-2">
                <h5 class="modal-title font-weight-bold" id="sbQuickCustLabel">
                    <i class="fas fa-user-plus mr-2"></i> Add New Customer
                </h5>
                <button type="button" class="close text-white" data-dismiss="modal" aria-label="Close">
                    <span aria-hidden="true">&times;</span>
                </button>
            </div>
            <div class="modal-body p-3">
                <div id="qc-alert" class="alert alert-danger py-2 d-none font-weight-bold small"></div>
                <div class="form-group mb-2">
                    <label class="small font-weight-bold mb-1">Mobile Number <span class="text-danger">*</span></label>
                    <div class="input-group input-group-sm">
                        <div class="input-group-prepend">
                            <span class="input-group-text"><i class="fas fa-phone-alt"></i></span>
                        </div>
                        <input type="text" id="qc-mobile" class="form-control font-weight-bold" maxlength="10" placeholder="10 Digits Mobile No">
                    </div>
                </div>
                <div class="form-group mb-2">
                    <label class="small font-weight-bold mb-1">Customer Name <span class="text-danger">*</span></label>
                    <div class="input-group input-group-sm">
                        <div class="input-group-prepend">
                            <span class="input-group-text"><i class="fas fa-user"></i></span>
                        </div>
                        <input type="text" id="qc-name" class="form-control font-weight-bold" placeholder="Enter Full Name" autocomplete="off">
                    </div>
                </div>
                <div class="row">
                    <div class="col-6 mb-2">
                        <label class="small font-weight-bold mb-1">Customer Type</label>
                        <select id="qc-customer-type" class="form-control form-control-sm">
                            @php
                                $qcCustTypes = \App\Models\CustomerType::where('status', true)->orderBy('name')->pluck('name', 'name');
                                if ($qcCustTypes->isEmpty()) {
                                    $qcCustTypes = collect(['RETAIL INVOICE' => 'Retail Invoice', 'TAX INVOICE' => 'Tax Invoice', 'EXEMPTED' => 'Exempted', 'E-COMMERCE' => 'E-Commerce']);
                                }
                            @endphp
                            @foreach($qcCustTypes as $qcCtVal => $qcCtLabel)
                                <option value="{{ $qcCtVal }}" @selected(strtoupper($qcCtVal) === 'RETAIL INVOICE')>{{ $qcCtLabel }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-6 mb-2">
                        <label class="small font-weight-bold mb-1">Sales Type</label>
                        <select id="qc-sales-type" class="form-control form-control-sm">
                            <option value="Local" selected>Local (Within State)</option>
                            <option value="Interstate">Interstate (Outside State)</option>
                        </select>
                    </div>
                </div>
                <div class="row">
                    <div class="col-6 mb-2">
                        <label class="small font-weight-bold mb-1">GST Type</label>
                        <select id="qc-gst-type" class="form-control form-control-sm">
                            <option value="Un Register" selected>Un Register</option>
                            <option value="Regular">Regular</option>
                            <option value="Composite">Composite</option>
                        </select>
                    </div>
                    <div class="col-6 mb-2">
                        <label class="small font-weight-bold mb-1">GST No</label>
                        <input type="text" id="qc-gst-no" class="form-control form-control-sm" placeholder="GSTIN (Optional)">
                    </div>
                </div>
                <div class="form-group mb-2">
                    <label class="small font-weight-bold mb-1">Email</label>
                    <input type="email" id="qc-email" class="form-control form-control-sm" placeholder="Email Address (Optional)">
                </div>
                <div class="form-group mb-2">
                    <label class="small font-weight-bold mb-1">Address / City</label>
                    <input type="text" id="qc-address" class="form-control form-control-sm" placeholder="Address (Optional)">
                </div>
                <div class="form-group mb-2">
                    <label class="small font-weight-bold mb-1 text-danger">
                        <i class="fas fa-map-marked-alt mr-1"></i> Google Map Link (Delivery Location)
                    </label>
                    <input type="url" id="qc-google-map-link" class="form-control form-control-sm" placeholder="https://maps.app.goo.gl/... (Optional)">
                </div>
                @can('customers.create')
                <div class="d-flex justify-content-between align-items-center mt-3 pt-2 border-top">
                    <a href="{{ route('master.customers.create') }}" target="_blank" class="small text-primary font-weight-bold">
                        <i class="fas fa-external-link-alt mr-1"></i> Open Full Customer Master
                    </a>
                </div>
                @endcan
            </div>
            <div class="modal-footer py-2 bg-light">
                <button type="button" class="btn btn-secondary btn-sm" data-dismiss="modal">Cancel</button>
                <button type="button" id="btn-save-quick-customer" class="btn btn-primary btn-sm font-weight-bold px-3">
                    <i class="fas fa-save mr-1"></i> Save & Select
                </button>
            </div>
        </div>
    </div>
</div>

{{-- ============================================================
     TENDER / PAYMENT MODAL — Redesigned to match POS UI Screenshot
     ============================================================ --}}
<div class="modal fade" id="sb-tender-modal" tabindex="-1" role="dialog" aria-labelledby="sbTenderModalLabel" aria-hidden="true" data-backdrop="static" data-keyboard="false">
    <div class="modal-dialog modal-lg" role="document" style="max-width: 820px;">
        <div class="modal-content rounded-0 border-primary shadow-lg">
            <div class="modal-header text-white py-1 px-3 rounded-0" style="background-color: #0078d7 !important;">
                <h5 class="modal-title font-weight-bold" id="sbTenderModalLabel" style="font-size: 1.15rem; letter-spacing: 0.5px;">Tender</h5>
                <button type="button" class="close text-white" data-dismiss="modal" aria-label="Close" style="opacity: 0.9;">
                    <span aria-hidden="true">&times;</span>
                </button>
            </div>
            <div class="modal-body p-0" style="background-color: #f8f9fa;">
                <style>
                    .tender-table { width: 100%; border-collapse: collapse; margin-bottom: 0; }
                    .tender-table td { padding: 4px 8px; border: 1px solid #ced4da; vertical-align: middle; font-size: 0.92rem; }
                    .tender-label { background-color: #e9ecef; font-weight: 600; color: #212529; width: 38%; }
                    .tender-table input.form-control, .tender-table select.form-control {
                        border: 1px solid #adb5bd;
                        height: 28px;
                        padding: 2px 8px;
                        font-weight: 600;
                        border-radius: 2px;
                        font-size: 0.92rem;
                        background-color: #fff;
                    }
                    .tender-table input.form-control:focus, .tender-table select.form-control:focus {
                        border-color: #0078d7;
                        box-shadow: 0 0 0 2px rgba(0, 120, 215, 0.25);
                        background-color: #ffffea;
                    }
                    .tender-summary-label { background-color: #e9ecef; font-weight: 600; color: #212529; width: 40%; }
                    .tender-summary-val { font-weight: 700; font-size: 0.95rem; background-color: #fff; padding: 4px 10px; }
                    .tender-btn {
                        border: 1px solid #7092be;
                        background: linear-gradient(180deg, #fbfdff 0%, #e8f0f8 100%);
                        color: #111;
                        font-weight: 600;
                        padding: 3px 25px;
                        border-radius: 3px;
                        min-width: 85px;
                        font-size: 0.9rem;
                        cursor: pointer;
                        box-shadow: 0 1px 2px rgba(0,0,0,0.08);
                    }
                    .tender-btn:hover {
                        background: linear-gradient(180deg, #eaf2fc 0%, #d5e5f7 100%);
                        border-color: #3b6ea5;
                    }
                    .tender-hotkey-bar {
                        border-top: 1px solid #e05b5b;
                        color: #c92a2a;
                        font-size: 0.85rem;
                        padding: 4px 10px;
                        background-color: #fff5f5;
                        font-weight: 600;
                        letter-spacing: 0.2px;
                    }
                </style>
                <!-- Payment Mode Choice Bar -->
                <div class="p-2 bg-light border-bottom d-flex align-items-center justify-content-between flex-wrap">
                    <span class="font-weight-bold text-dark small text-uppercase mr-2">
                        <i class="fas fa-money-check-alt mr-1 text-primary"></i> Payment Mode:
                    </span>
                    <div class="btn-group btn-group-sm" role="group" id="tender-mode-selector">
                        <button type="button" class="btn btn-outline-primary font-weight-bold tender-mode-pill" data-mode="cash">
                            <i class="fas fa-money-bill-wave mr-1"></i> Cash (Alt+C)
                        </button>
                        <button type="button" class="btn btn-outline-primary font-weight-bold tender-mode-pill" data-mode="card">
                            <i class="fas fa-credit-card mr-1"></i> Card (Alt+D)
                        </button>
                        <button type="button" class="btn btn-outline-primary font-weight-bold tender-mode-pill" data-mode="credit">
                            <i class="fas fa-user-clock mr-1"></i> Credit (Alt+E)
                        </button>
                        <button type="button" class="btn btn-outline-primary font-weight-bold tender-mode-pill" data-mode="upi">
                            <i class="fas fa-mobile-alt mr-1"></i> UPI (Alt+U)
                        </button>
                        <button type="button" class="btn btn-outline-primary font-weight-bold tender-mode-pill" data-mode="rrn">
                            <i class="fas fa-receipt mr-1"></i> RRN
                        </button>
                    </div>
                </div>

                <!-- Upper Section: 2 Column Inputs -->
                <div class="row no-gutters">
                    <!-- Left Column: Payment Modes -->
                    <div class="col-md-6" style="border-right: 1px solid #ced4da;">
                        <table class="tender-table">
                            <tbody>
                                <tr>
                                    <td class="tender-label">A). Cash (Alt+C)</td>
                                    <td>
                                        <input type="number" step="any" id="tender-cash" class="form-control text-left font-weight-bold" placeholder="0.00" autocomplete="off">
                                    </td>
                                </tr>
                                <tr>
                                    <td class="tender-label">B). Credit (Alt+E)</td>
                                    <td>
                                        <input type="number" step="any" id="tender-credit" class="form-control text-left font-weight-bold" placeholder="" autocomplete="off">
                                    </td>
                                </tr>
                                <tr>
                                    <td class="tender-label">C). Card (Alt+D)</td>
                                    <td>
                                        <input type="number" step="any" id="tender-card" class="form-control text-left font-weight-bold" placeholder="0.00" autocomplete="off">
                                    </td>
                                </tr>
                                <tr>
                                    <td class="tender-label">W). Wallet / UPI (Alt+U)</td>
                                    <td>
                                        <input type="number" step="any" id="tender-wallet" class="form-control text-left font-weight-bold" placeholder="" autocomplete="off">
                                    </td>
                                </tr>
                                <tr>
                                    <td class="tender-label">N). RRN</td>
                                    <td>
                                        <input type="text" id="tender-rrn" class="form-control text-left font-weight-bold" placeholder="" autocomplete="off">
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <!-- Right Column: Wallet & Card Details -->
                    <div class="col-md-6">
                        <table class="tender-table">
                            <tbody>
                                <tr>
                                    <td class="tender-label">Wallet</td>
                                    <td>
                                        <input type="number" step="any" id="tender-wallet-side" class="form-control text-left font-weight-bold" placeholder="" autocomplete="off">
                                    </td>
                                </tr>
                                <tr>
                                    <td class="tender-label">Wallet Type</td>
                                    <td>
                                        <select id="tender-wallet-type" class="form-control font-weight-bold">
                                            <option value="PINELAB" selected>PINELAB</option>
                                            <option value="PAYTM">PAYTM</option>
                                            <option value="PHONEPE">PHONEPE</option>
                                            <option value="GPAY">GPAY</option>
                                            <option value="BHARATPE">BHARATPE</option>
                                            <option value="OTHER">OTHER</option>
                                        </select>
                                    </td>
                                </tr>
                                <tr>
                                    <td class="tender-label">Card No</td>
                                    <td>
                                        <input type="text" id="tender-card-no" class="form-control text-left font-weight-bold" placeholder="" autocomplete="off">
                                    </td>
                                </tr>
                                <tr>
                                    <td class="tender-label">Wallet RefNo</td>
                                    <td>
                                        <input type="text" id="tender-wallet-refno" class="form-control text-left font-weight-bold" placeholder="" autocomplete="off">
                                    </td>
                                </tr>
                                <tr>
                                    <td class="tender-label" style="height: 38px;">&nbsp;</td>
                                    <td>&nbsp;</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <div style="border-top: 2px solid #555;"></div>

                <!-- Lower Section: Summary Grid -->
                <div class="row no-gutters">
                    <div class="col-md-12">
                        <table class="tender-table">
                            <tbody>
                                <tr>
                                    <td class="tender-summary-label">Total</td>
                                    <td class="tender-summary-val text-left" id="tender-total-display">0.00</td>
                                </tr>
                                <tr>
                                    <td class="tender-summary-label">Outstanding</td>
                                    <td class="tender-summary-val text-left text-danger" id="tender-outstanding-display">0.00</td>
                                </tr>
                                <tr>
                                    <td class="tender-summary-label">Advance</td>
                                    <td class="tender-summary-val text-left text-muted" id="tender-advance-display">0.00</td>
                                </tr>
                                <tr>
                                    <td class="tender-summary-label">Tender Amount</td>
                                    <td class="tender-summary-val text-left text-primary" id="tender-tendered-display">0.00</td>
                                </tr>
                                <tr>
                                    <td class="tender-summary-label">Balance</td>
                                    <td class="tender-summary-val text-left text-success" id="tender-balance-display">0.00</td>
                                </tr>
                                <tr>
                                    <td class="tender-summary-label">Loyalty Limit</td>
                                    <td class="tender-summary-val text-left text-muted" id="tender-loyalty-display">0.00</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- Action Buttons: Save, Save & WhatsApp, Save & Print, Cancel (Task 5) -->
                <div class="p-2 d-flex align-items-center bg-white justify-content-between" style="border-top: 1px solid #ced4da;">
                    <div class="d-flex align-items-center">
                        <button type="button" id="tender-save-btn" data-action="save" class="btn btn-success font-weight-bold px-3 mr-2" title="Save (F6 or Enter)">
                            <i class="fas fa-save mr-1"></i> Save (F6)
                        </button>
                        <button type="button" id="tender-whatsapp-btn" data-action="whatsapp" class="btn text-white font-weight-bold px-3 mr-2" style="background-color: #25D366; border-color: #25D366;">
                            <i class="fab fa-whatsapp mr-1"></i> Save & WhatsApp
                        </button>
                        <button type="button" id="tender-print-btn" data-action="print" class="btn btn-primary font-weight-bold px-3 mr-2">
                            <i class="fas fa-print mr-1"></i> Save & Print
                        </button>
                        <button type="button" id="tender-cancel-btn" class="btn btn-secondary font-weight-bold px-3" data-dismiss="modal">
                            <i class="fas fa-times mr-1"></i> Cancel
                        </button>
                    </div>
                    <div id="tender-error" class="ml-3 text-danger font-weight-bold small d-none"></div>
                </div>

                <!-- Bottom Hotkey Bar -->
                <div class="tender-hotkey-bar font-weight-bold text-center">
                    Cash (Alt+C) &nbsp;|&nbsp; UPI (Alt+U) &nbsp;|&nbsp; Card (Alt+D) &nbsp;|&nbsp; Credit (Alt+E) &nbsp;|&nbsp; <span class="text-success font-weight-bold">Save (F6 / Enter)</span>
                </div>
            </div>
        </div>
    </div>
</div>
<!-- ============================================================
     CUSTOMER INVOICES HISTORY MODAL — Opens on Invoices button click
     ============================================================ -->
<div class="modal fade" id="customer-invoices-modal" tabindex="-1" role="dialog" aria-labelledby="custInvoicesModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg" role="document">
        <div class="modal-content shadow-lg border-0">
            <div class="modal-header bg-info text-white py-2">
                <h5 class="modal-title font-weight-bold" id="custInvoicesModalLabel">
                    <i class="fas fa-history mr-2"></i><span id="cim-cust-title">Customer Invoice History</span>
                </h5>
                <button type="button" class="close text-white" data-dismiss="modal" aria-label="Close">
                    <span aria-hidden="true">&times;</span>
                </button>
            </div>
            <div class="modal-body p-3">
                <div class="row mb-2">
                    <div class="col-md-7">
                        <div class="input-group input-group-sm">
                            <div class="input-group-prepend">
                                <span class="input-group-text bg-white"><i class="fas fa-search text-muted"></i></span>
                            </div>
                            <input type="text" id="cim-filter-input" class="form-control" placeholder="Search by invoice #, date, amount..." autocomplete="off">
                        </div>
                    </div>
                    <div class="col-md-5 text-right d-flex align-items-center justify-content-end">
                        <span id="cim-summary-count" class="badge badge-light border text-muted px-2 py-1 mr-2">0 Invoices</span>
                        <button type="button" id="cim-btn-refresh" class="btn btn-xs btn-outline-info"><i class="fas fa-sync-alt mr-1"></i> Refresh</button>
                    </div>
                </div>

                <div id="cim-loading" class="text-center py-4 d-none">
                    <i class="fas fa-circle-notch fa-spin fa-2x text-info"></i>
                    <p class="mt-2 text-muted">Loading customer invoices...</p>
                </div>

                <div id="cim-empty" class="text-center py-4 d-none">
                    <i class="fas fa-receipt fa-2x text-muted"></i>
                    <p class="mt-2 text-muted" id="cim-empty-msg">No invoices found for this customer.</p>
                </div>

                <div class="table-responsive" id="cim-table-wrap">
                    <table class="table table-sm table-bordered table-hover mb-0" id="cim-table">
                        <thead class="bg-light sticky-top">
                            <tr>
                                <th style="width: 45px;" class="text-center">#</th>
                                <th style="width: 170px;">Date</th>
                                <th>Invoice #</th>
                                <th class="text-right" style="width: 120px;">Amount</th>
                                <th class="text-center" style="width: 170px;">Actions</th>
                            </tr>
                        </thead>
                        <tbody id="cim-tbody"></tbody>
                    </table>
                </div>

                <div class="d-flex justify-content-between align-items-center mt-2 pt-2 border-top">
                    <small class="text-muted" id="cim-page-info">Showing 0 to 0</small>
                    <ul class="pagination pagination-sm mb-0" id="cim-pagination"></ul>
                </div>
            </div>
            <div class="modal-footer py-2 bg-light d-flex justify-content-between align-items-center">
                <span class="text-muted small">
                    <kbd class="bg-white text-dark border px-1">&uarr;</kbd> <kbd class="bg-white text-dark border px-1">&darr;</kbd> Navigate &bull; 
                    <kbd class="bg-white text-dark border px-1">Enter</kbd> View &bull; 
                    <kbd class="bg-white text-dark border px-1">E</kbd> Edit &bull; 
                    <kbd class="bg-white text-dark border px-1">P</kbd> Print
                </span>
                <button type="button" class="btn btn-secondary btn-sm" data-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

{{-- Hidden: JSON-encoded TenderTypes for JS --}}
<script id="tender-types-data" type="application/json">
    {!! json_encode($tenderTypes->map(function($t) {
        return [
            'id' => $t->id,
            'name' => $t->name,
            'type' => $t->type,
            'mandate_refno' => (bool)$t->mandate_refno,
            'values' => $t->values->map(fn($v) => ['id' => $v->id, 'name' => $v->name])->values()
        ];
    })->values()) !!}
</script>

@push('js')
<script src="{{ asset('js/pos-scan-guard.js') }}?v={{ time() }}"></script>
<script>
    $(document).ready(function () {
        function formatDigits(num) {
            if (num === '' || num === null || num === undefined || isNaN(num)) return '';
            let n = parseFloat(num);
            return (n % 1 === 0) ? n.toFixed(0) : n.toString();
        }

        let rowIndex = {{ $existingItems->count() ?: 1 }};
        let activeModalRow = null;
        let activeSearchRow = null;   // which row triggered the item search modal
        let islDebounce = null;
        const ISL_URL = '{{ route("sales.sales-bills.item-list") }}';

        // Customer Select2 with remote AJAX search by name or mobile
        let $custSelect = $('#customer_id');
        if ($custSelect.hasClass('select2-hidden-accessible')) {
            $custSelect.select2('destroy');
        }

        let lastCustSearchTerm = '';
        $custSelect.select2({
            theme: 'bootstrap4',
            width: '100%',
            placeholder: '-- Search Customer by Name or Mobile --',
            allowClear: true,
            ajax: {
                url: '{{ route("sales.sales-bills.customer-search") }}',
                dataType: 'json',
                delay: 250,
                data: function (params) {
                    lastCustSearchTerm = $.trim(params.term || '');
                    return { q: lastCustSearchTerm };
                },
                processResults: function (data) {
                    let results = data.results || [];
                    let cleanMob = lastCustSearchTerm.replace(/[^0-9]/g, '');
                    if (cleanMob.length === 10 && results.length === 0) {
                        setTimeout(function () {
                            $custSelect.select2('close');
                            openQuickCustomerModal(cleanMob);
                        }, 200);
                    }
                    return { results: results };
                },
                cache: true
            }
        });

        // If user hits Enter in Select2 search field on a 10-digit number with no results
        $(document).on('keydown', '.select2-search__field', function (e) {
            if (e.key === 'Enter') {
                let term = $.trim($(this).val());
                let cleanMob = term.replace(/[^0-9]/g, '');
                if (cleanMob.length === 10) {
                    let hasResults = $('.select2-results__option:not(.select2-results__message)').length > 0;
                    if (!hasResults) {
                        e.preventDefault();
                        $custSelect.select2('close');
                        openQuickCustomerModal(cleanMob);
                    }
                }
            }
        });

        // Customer selected -> fetch loyalty points and customer invoice history
        $custSelect.on('change select2:select', function (e) {
            let custId = $(this).val();
            let selectData = (e && e.params) ? e.params.data : null;
            if (selectData && (selectData.customer_type || selectData.sales_type)) {
                syncAndLockCustomerTypes(selectData.customer_type, selectData.sales_type);
            }
            if (custId) {
                fetchCustomerLoyalty(custId);
                fetchCustomerInvoices(custId);
            } else {
                unlockCustomerTypes();
                fetchCustomerLoyalty(null);
                resetCustomerInvoices();
            }
        });
        $custSelect.on('select2:clear', function () {
            unlockCustomerTypes();
            fetchCustomerLoyalty(null);
            resetCustomerInvoices();
        });

        // Quick Customer Modal
        function openQuickCustomerModal(prefillMobile = '') {
            $('#qc-alert').addClass('d-none').text('');
            $('#qc-mobile').val(prefillMobile);
            $('#qc-name').val('');
            $('#qc-email').val('');
            $('#qc-address').val('');
            $('#qc-google-map-link').val('');
            $('#qc-gst-no').val('');
            $('#sb-quick-customer-modal').modal('show');
            setTimeout(function () {
                if ($('#qc-mobile').val().length === 10) {
                    $('#qc-name').focus();
                } else {
                    $('#qc-mobile').focus();
                }
            }, 400);
        }

        $('#btn-quick-add-customer').on('click', function () {
            openQuickCustomerModal();
        });

        $('#btn-save-quick-customer').on('click', function () {
            let name = $.trim($('#qc-name').val());
            let mobile = $.trim($('#qc-mobile').val()).replace(/[^0-9]/g, '');

            if (!name) {
                $('#qc-alert').removeClass('d-none').text('Please enter customer name.');
                $('#qc-name').focus();
                return;
            }
            if (!mobile || mobile.length !== 10) {
                $('#qc-alert').removeClass('d-none').text('Please enter a valid 10-digit mobile number.');
                $('#qc-mobile').focus();
                return;
            }

            let $btn = $(this);
            $btn.prop('disabled', true).html('<i class="fas fa-spinner fa-spin mr-1"></i> Saving...');
            $('#qc-alert').addClass('d-none');

            $.ajax({
                url: '{{ route("sales.sales-bills.quick-customer") }}',
                method: 'POST',
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    'Accept': 'application/json'
                },
                data: {
                    _token: '{{ csrf_token() }}',
                    name: name,
                    mobile: mobile,
                    customer_type: $('#qc-customer-type').val() || 'RETAIL INVOICE',
                    sales_type: $('#qc-sales-type').val() || 'Local',
                    gst_type: $('#qc-gst-type').val() || 'Un Register',
                    gst_no: $('#qc-gst-no').val() || '',
                    payment_mode: 'Cash Only',
                    credit_limit: 0,
                    credit_balance: 0,
                    monthly_credit_balance: 0,
                    credit_days: 0,
                    status: 1,
                    sms_consent: 1,
                    email: $('#qc-email').val() || '',
                    address1: $('#qc-address').val() || '',
                    google_map_link: $('#qc-google-map-link').val() || '',
                    branch_id: $('[name="branch_id"]').val() || null
                },
                success: function (res) {
                    if (res && res.customer) {
                        let c = res.customer;
                        let opt = new Option(c.text || `${c.name} (${c.mobile})`, c.id, true, true);
                        $(opt).data('customer-type', c.customer_type || '');
                        $(opt).data('sales-type', c.sales_type || '');
                        $custSelect.append(opt).trigger('change');
                        syncAndLockCustomerTypes(c.customer_type, c.sales_type);
                        $('#sb-quick-customer-modal').modal('hide');
                        fetchCustomerLoyalty(c.id);
                        fetchCustomerInvoices(c.id);
                    }
                },
                error: function (xhr) {
                    let err = 'Failed to save customer.';
                    if (xhr.responseJSON && xhr.responseJSON.errors) {
                        err = Object.values(xhr.responseJSON.errors).flat().join('<br>');
                    } else if (xhr.responseJSON && xhr.responseJSON.message) {
                        err = xhr.responseJSON.message;
                    }
                    $('#qc-alert').removeClass('d-none').html(err);
                },
                complete: function () {
                    $btn.prop('disabled', false).html('<i class="fas fa-save mr-1"></i> Save & Select');
                }
            });
        });

        $('#sb-quick-customer-modal input').on('keydown', function (e) {
            if (e.key === 'Enter') {
                e.preventDefault();
                $('#btn-save-quick-customer').trigger('click');
            }
        });

        /* ================================================================
           CUSTOMER INVOICES HISTORY & TYPE LOCKING
           ================================================================ */
        let customerInvoicesData = [];
        let filteredInvoices = [];
        let cimCurrentPage = 1;
        const CIM_PAGE_SIZE = 10;

        function syncAndLockCustomerTypes(cType, sType) {
            // Note: Sales Bill Type is branch-specific (e.g. Retail, Home, Spa for Motera / B2B, IPC for Satellite).
            // Customer selection does NOT lock or overwrite sales_type.

            // Invoice / Customer Type (Locked from Customer Master, read-only)
            if (cType) {
                let invType = 'Retail Invoice';
                let cUpper = String(cType).toUpperCase();
                if (cUpper.includes('TAX')) {
                    invType = 'Tax Invoice';
                } else if (cUpper.includes('EXEMPT')) {
                    invType = 'Exempted';
                } else {
                    invType = 'Retail Invoice';
                }

                let $it = $('select[name="invoice_type"]');
                if ($it.length) {
                    $it.val(invType).trigger('change');
                    $it.prop('disabled', true);
                    if (!$('#hidden-invoice-type').length) {
                        $it.after('<input type="hidden" name="invoice_type" id="hidden-invoice-type" value="' + invType + '">');
                    } else {
                        $('#hidden-invoice-type').val(invType);
                    }
                    $('#invoice-type-lock-indicator').removeClass('d-none');
                }
            }

            // Purchase Type (Tax territory: Local vs Interstate strictly from Customer Master)
            let pTypeVal = (sType && String(sType).toLowerCase().includes('interstate')) ? 'Interstate' : 'Local';
            let $pt = $('#purchase_type');
            if ($pt.length) {
                $pt.val(pTypeVal).trigger('change');
            }
            if (!$('#hidden-purchase-type').length) {
                $pt.after('<input type="hidden" name="purchase_type" id="hidden-purchase-type" value="' + pTypeVal + '">');
            } else {
                $('#hidden-purchase-type').val(pTypeVal);
            }
        }

        function unlockCustomerTypes() {
            let $it = $('select[name="invoice_type"]');
            $it.prop('disabled', false);
            $('#hidden-invoice-type').remove();
            $('#invoice-type-lock-indicator').addClass('d-none');

            let $pt = $('#purchase_type');
            if ($pt.length) {
                $pt.val('Local').trigger('change');
            }
            $('#hidden-purchase-type').val('Local');
        }

        function resetCustomerInvoices() {
            customerInvoicesData = [];
            filteredInvoices = [];
            $('#badge-cust-invoices-count').addClass('d-none').text('0');
            $('#btn-customer-invoices').prop('disabled', true).attr('title', 'Select a customer first to view their invoice history');
            $('#sb-customer-outstanding-badge').addClass('d-none').removeClass('d-flex');
        }

        function fetchCustomerInvoices(customerId) {
            if (!customerId) {
                resetCustomerInvoices();
                return;
            }
            const brId = $('#branch_id').val() || '';
            $.getJSON(`/sales/sales-bills/customer-invoices/${customerId}${brId ? `?branch_id=${brId}` : ''}`, function (res) {
                if (res) {
                    if (res.customer_type || res.sales_type) {
                        syncAndLockCustomerTypes(res.customer_type, res.sales_type);
                    }
                    if (res.payment_mode) {
                        window.SELECTED_CUSTOMER_PAYMENT_MODE = res.payment_mode;
                        window.SELECTED_CUSTOMER_IS_CREDIT_ALLOWED = (res.is_credit_allowed !== false);
                    }
                    if (res.outstanding || typeof res.outstanding_amount !== 'undefined') {
                        const status = res.ledger_status || res.outstanding?.status || 'cleared';
                        const amt = typeof res.outstanding?.amount === 'number' ? res.outstanding.amount : (parseFloat(res.outstanding_amount) || 0);
                        const formatted = res.outstanding_formatted || res.outstanding?.formatted || ('₹ ' + amt.toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 }));
                        const $badge = $('#sb-customer-outstanding-badge-inner');
                        
                        if (status === 'pending') {
                            $badge.removeClass('badge-success badge-info').addClass('badge-danger')
                                .html(`<i class="fas fa-exclamation-circle mr-1"></i> Pending: ${formatted}`);
                        } else if (status === 'advance') {
                            $badge.removeClass('badge-success badge-danger').addClass('badge-info')
                                .html(`<i class="fas fa-info-circle mr-1"></i> Advance: ${formatted}`);
                        } else {
                            $badge.removeClass('badge-danger badge-info').addClass('badge-success')
                                .html(`<i class="fas fa-check-circle mr-1"></i> Pending: ₹ 0.00`);
                        }
                        
                        if (res.ledger_url) {
                            $('#sb-customer-outstanding-badge').attr('data-ledger-url', res.ledger_url).css('cursor', 'pointer');
                        } else {
                            $('#sb-customer-outstanding-badge').removeAttr('data-ledger-url').css('cursor', 'default');
                        }
                        $('#sb-customer-outstanding-badge').removeClass('d-none').addClass('d-flex');
                    }
                    if (res.invoices) {
                        customerInvoicesData = res.invoices;
                        filteredInvoices = [...customerInvoicesData];
                        let count = customerInvoicesData.length;
                        $('#badge-cust-invoices-count').removeClass('d-none').text(count);
                        $('#btn-customer-invoices').prop('disabled', false).attr('title', `Click to view ${count} past invoice(s) for ${res.customer_name}`);
                        $('#cim-cust-title').text(`Invoices: ${res.customer_name} ${res.customer_mobile ? '(' + res.customer_mobile + ')' : ''}`);
                    }
                }
            }).fail(function () {
                resetCustomerInvoices();
            });
        }

        $(document).on('click', '#sb-customer-outstanding-badge', function () {
            const ledgerUrl = $(this).attr('data-ledger-url');
            if (ledgerUrl) {
                window.open(ledgerUrl, '_blank');
            } else if (!$('#btn-customer-invoices').prop('disabled')) {
                $('#btn-customer-invoices').click();
            }
        });

        // Check on initial page load if customer is preselected
        @if(!empty($selectedCustomer))
            syncAndLockCustomerTypes('{{ $selectedCustomer->customer_type }}', '{{ $selectedCustomer->sales_type }}');
        @elseif(!empty($bill?->customer))
            syncAndLockCustomerTypes('{{ $bill->customer->customer_type }}', '{{ $bill->customer->sales_type }}');
            fetchCustomerInvoices('{{ $bill->customer_id }}');
        @elseif(!empty($bill?->customer_id))
            fetchCustomerInvoices('{{ $bill->customer_id }}');
        @endif

        $('#btn-customer-invoices').on('click', function () {
            let custId = $custSelect.val();
            if (!custId) return;
            $('#cim-filter-input').val('');
            filteredInvoices = [...customerInvoicesData];
            cimCurrentPage = 1;
            renderCustomerInvoicesPage();
            $('#customer-invoices-modal').modal('show');
        });

        $('#cim-btn-refresh').on('click', function () {
            let custId = $custSelect.val();
            if (custId) {
                $('#cim-loading').removeClass('d-none');
                $('#cim-table-wrap').addClass('d-none');
                fetchCustomerInvoices(custId);
                setTimeout(function () {
                    $('#cim-loading').addClass('d-none');
                    $('#cim-table-wrap').removeClass('d-none');
                    filteredInvoices = [...customerInvoicesData];
                    renderCustomerInvoicesPage();
                }, 400);
            }
        });

        $('#cim-filter-input').on('input', function () {
            let q = $.trim($(this).val()).toLowerCase();
            if (!q) {
                filteredInvoices = [...customerInvoicesData];
            } else {
                filteredInvoices = customerInvoicesData.filter(function (inv) {
                    return (inv.bill_number && inv.bill_number.toLowerCase().includes(q)) ||
                           (inv.bill_date && inv.bill_date.toLowerCase().includes(q)) ||
                           (inv.total && inv.total.toString().includes(q)) ||
                           (inv.invoice_type && inv.invoice_type.toLowerCase().includes(q));
                });
            }
            cimCurrentPage = 1;
            renderCustomerInvoicesPage();
        });

        function renderCustomerInvoicesPage() {
            let total = filteredInvoices.length;
            $('#cim-summary-count').text(`${total} Invoice${total === 1 ? '' : 's'}`);

            if (total === 0) {
                $('#cim-empty').removeClass('d-none');
                $('#cim-table-wrap').addClass('d-none');
                $('#cim-page-info').text('Showing 0 of 0');
                $('#cim-pagination').empty();
                return;
            }

            $('#cim-empty').addClass('d-none');
            $('#cim-table-wrap').removeClass('d-none');

            let totalPages = Math.ceil(total / CIM_PAGE_SIZE) || 1;
            if (cimCurrentPage > totalPages) cimCurrentPage = totalPages;
            if (cimCurrentPage < 1) cimCurrentPage = 1;

            let start = (cimCurrentPage - 1) * CIM_PAGE_SIZE;
            let end = Math.min(start + CIM_PAGE_SIZE, total);
            let pageItems = filteredInvoices.slice(start, end);

            let html = '';
            pageItems.forEach(function (inv, idx) {
                let statusBadge = inv.status === 'Cancelled'
                    ? `<span class="badge badge-danger ml-1">${inv.status}</span>`
                    : '';
                html += `
                    <tr class="cim-row" data-index="${idx}" data-view-url="${inv.view_url || ''}" data-edit-url="${inv.edit_url || ''}" data-print-url="${inv.print_url || ''}">
                        <td class="text-center font-weight-bold text-muted">${start + idx + 1}</td>
                        <td><i class="far fa-calendar-alt mr-1 text-muted"></i>${inv.bill_date}</td>
                        <td class="font-weight-bold text-primary">${inv.bill_number} ${statusBadge}</td>
                        <td class="text-right font-weight-bold text-success">₹${parseFloat(inv.total).toFixed(2)}</td>
                        <td class="text-center text-nowrap">
                            <a href="${inv.view_url}" target="_blank" class="btn btn-xs btn-outline-info mr-1 cim-btn-view" title="View Bill">
                                <i class="fas fa-eye mr-1"></i>View
                            </a>
                            <a href="${inv.edit_url}" target="_blank" class="btn btn-xs btn-outline-primary mr-1 cim-btn-edit" title="Edit Bill">
                                <i class="fas fa-edit mr-1"></i>Edit
                            </a>
                            <a href="${inv.print_url}" target="_blank" class="btn btn-xs btn-outline-secondary cim-btn-print" title="Print Bill Receipt">
                                <i class="fas fa-print mr-1"></i>Print
                            </a>
                        </td>
                    </tr>
                `;
            });
            $('#cim-tbody').html(html);
            $('#cim-page-info').text(`Showing ${start + 1} to ${end} of ${total} entries`);

            // Highlight first row by default
            $('#cim-tbody tr.cim-row').first().addClass('table-primary cim-row-selected');

            // Build pagination
            let pagHtml = '';
            if (totalPages > 1) {
                pagHtml += `<li class="page-item ${cimCurrentPage === 1 ? 'disabled' : ''}"><a class="page-link cim-page-btn" href="#" data-page="${cimCurrentPage - 1}">Prev</a></li>`;
                for (let p = 1; p <= totalPages; p++) {
                    if (p === 1 || p === totalPages || (p >= cimCurrentPage - 1 && p <= cimCurrentPage + 1)) {
                        pagHtml += `<li class="page-item ${p === cimCurrentPage ? 'active' : ''}"><a class="page-link cim-page-btn" href="#" data-page="${p}">${p}</a></li>`;
                    } else if (p === cimCurrentPage - 2 || p === cimCurrentPage + 2) {
                        pagHtml += `<li class="page-item disabled"><span class="page-link">…</span></li>`;
                    }
                }
                pagHtml += `<li class="page-item ${cimCurrentPage === totalPages ? 'disabled' : ''}"><a class="page-link cim-page-btn" href="#" data-page="${cimCurrentPage + 1}">Next</a></li>`;
            }
            $('#cim-pagination').html(pagHtml);
        }

        $(document).on('click', '.cim-page-btn', function (e) {
            e.preventDefault();
            let p = parseInt($(this).data('page'));
            if (p) {
                cimCurrentPage = p;
                renderCustomerInvoicesPage();
            }
        });

        // Auto focus search input when Customer Invoices modal is shown
        $('#customer-invoices-modal').on('shown.bs.modal show.bs.modal', function () {
            setTimeout(function () {
                $('#cim-filter-input').focus().select();
                let $rows = $('#cim-tbody tr.cim-row');
                if ($rows.length && !$('#cim-tbody tr.cim-row.cim-row-selected').length) {
                    $rows.first().addClass('table-primary cim-row-selected');
                }
            }, 60);
        });

        // Hover selects row
        $(document).on('mouseenter', '#cim-tbody tr.cim-row', function () {
            $('#cim-tbody tr.cim-row').removeClass('table-primary cim-row-selected');
            $(this).addClass('table-primary cim-row-selected');
        });

        // Click row to select
        $(document).on('click', '#cim-tbody tr.cim-row', function (e) {
            if ($(e.target).closest('a, button').length) return;
            $('#cim-tbody tr.cim-row').removeClass('table-primary cim-row-selected');
            $(this).addClass('table-primary cim-row-selected');
        });

        // Double-click row to open View Bill
        $(document).on('dblclick', '#cim-tbody tr.cim-row', function (e) {
            if ($(e.target).closest('a, button').length) return;
            let $viewBtn = $(this).find('.cim-btn-view');
            if ($viewBtn.length) {
                window.open($viewBtn.attr('href'), '_blank');
            } else {
                let viewUrl = $(this).data('view-url');
                if (viewUrl) window.open(viewUrl, '_blank');
            }
        });

        // Keyboard navigation inside Customer Invoices Modal (ArrowUp, ArrowDown, Enter, Esc, E, P, PageUp, PageDown)
        $(document).on('keydown', function (e) {
            let $modal = $('#customer-invoices-modal');
            if (!$modal.is(':visible') && !$modal.hasClass('show')) return;

            let $rows = $('#cim-tbody tr.cim-row');
            if (!$rows.length) return;

            let $current = $('#cim-tbody tr.cim-row.cim-row-selected');
            let idx = $rows.index($current);
            if (idx === -1) idx = 0;

            if (e.key === 'ArrowDown') {
                e.preventDefault();
                e.stopPropagation();
                idx = (idx + 1) >= $rows.length ? 0 : idx + 1;
                $rows.removeClass('table-primary cim-row-selected');
                let $target = $rows.eq(idx).addClass('table-primary cim-row-selected');
                if ($target[0]) {
                    $target[0].scrollIntoView({ block: 'nearest' });
                }
                return false;
            } else if (e.key === 'ArrowUp') {
                e.preventDefault();
                e.stopPropagation();
                idx = (idx - 1) < 0 ? $rows.length - 1 : idx - 1;
                $rows.removeClass('table-primary cim-row-selected');
                let $target = $rows.eq(idx).addClass('table-primary cim-row-selected');
                if ($target[0]) {
                    $target[0].scrollIntoView({ block: 'nearest' });
                }
                return false;
            } else if (e.key === 'Enter') {
                e.preventDefault();
                e.stopPropagation();
                let $target = $current.length ? $current : $rows.first();
                if ($target.length) {
                    let $viewBtn = $target.find('.cim-btn-view');
                    if ($viewBtn.length) {
                        window.open($viewBtn.attr('href'), '_blank');
                    } else {
                        let viewUrl = $target.data('view-url');
                        if (viewUrl) window.open(viewUrl, '_blank');
                    }
                }
                return false;
            } else if (e.key === 'PageDown') {
                e.preventDefault();
                idx = Math.min($rows.length - 1, idx + 5);
                $rows.removeClass('table-primary cim-row-selected');
                let $target = $rows.eq(idx).addClass('table-primary cim-row-selected');
                if ($target[0]) $target[0].scrollIntoView({ block: 'nearest' });
                return false;
            } else if (e.key === 'PageUp') {
                e.preventDefault();
                idx = Math.max(0, idx - 5);
                $rows.removeClass('table-primary cim-row-selected');
                let $target = $rows.eq(idx).addClass('table-primary cim-row-selected');
                if ($target[0]) $target[0].scrollIntoView({ block: 'nearest' });
                return false;
            } else if ((e.key === 'e' || e.key === 'E') && !$(e.target).is('input, textarea')) {
                let $target = $current.length ? $current : $rows.first();
                let $editBtn = $target.find('.cim-btn-edit');
                if ($editBtn.length) {
                    e.preventDefault();
                    window.open($editBtn.attr('href'), '_blank');
                }
            } else if ((e.key === 'p' || e.key === 'P') && !$(e.target).is('input, textarea')) {
                let $target = $current.length ? $current : $rows.first();
                let $printBtn = $target.find('.cim-btn-print');
                if ($printBtn.length) {
                    e.preventDefault();
                    window.open($printBtn.attr('href'), '_blank');
                }
            }
        });

        // Initialize customer invoices if customer is already selected (e.g. edit mode)
        if ($custSelect.val()) {
            fetchCustomerInvoices($custSelect.val());
        }

        /* ================================================================
           ITEM SEARCH MODAL — open on Focus or Click of Code/Barcode (Task 2)
           ================================================================ */
        let islModalOpen = false;
        let islModalClosing = false;

        function openItemSearchModal($input) {
            if (islModalOpen || isSyncing) return;
            islModalClosing = false;
            islLastKey = null;
            activeSearchRow = $input.closest('tr');
            let prefill = $.trim($input.val());
            $('#isl-filter-name').val(prefill);
            $('#isl-filter-code').val('');
            $('#isl-filter-expiry').val('');
            fetchItemList();
            islModalOpen = true;
            $('#sb-item-search-modal').modal('show');
            $('#sb-item-search-modal').one('shown.bs.modal', function () {
                $('#isl-filter-name').focus().select();
            });
        }

        let sbMouseDown = false;
        $(document).on('mousedown', '.sb-item-code', function () {
            sbMouseDown = true;
        });

        function checkAndOpenSbModal($input) {
            if (islModalOpen || islModalClosing || isSyncing) return false;
            let $row = $input.closest('tr');
            if ($row.find('.sb-item-select').val()) return false;
            openItemSearchModal($input);
            return true;
        }

        // Tab or Enter/F2 on empty field opens modal.
        // If valid Item Code / Barcode entered -> Direct product lookup (NO popup, Focus Qty).
        $(document).off('click focus keydown', '.sb-item-code')
            .on('keydown', '.sb-item-code', function (e) {
                if (isSyncing) return;

                if (e.key === 'Enter') {
                    e.preventDefault();
                    let val = $.trim($(this).val());
                    let $row = $(this).closest('tr');
                    if (val) {
                        // Case 2: User entered Item Code / Barcode (or scanner sent Code + Enter)
                        // Do NOT open Item Popup! Direct exact lookup -> Qty focus
                        processItemLookup(val, $row, null, false, true);
                    } else {
                        // Case 1: Empty field -> Open Item Popup
                        openItemSearchModal($(this));
                    }
                } else if (e.key === 'Tab' && !e.shiftKey) {
                    let val = $.trim($(this).val());
                    let $row = $(this).closest('tr');
                    if (val) {
                        // Case 2: User entered Item Code / Barcode and pressed Tab
                        e.preventDefault();
                        processItemLookup(val, $row, null, false, true);
                    } else {
                        // Case 1: Empty field -> Open Item Popup
                        e.preventDefault();
                        openItemSearchModal($(this));
                    }
                } else if (e.key === 'F2') {
                    e.preventDefault();
                    openItemSearchModal($(this));
                } else if (e.key === 'Escape' || (e.key === 'Backspace' && !$(this).val())) {
                    let $row = $(this).closest('tr');
                    let itemId = $row.find('.sb-item-select').val();
                    if (!itemId && $('#sb-items-body tr').length > 1) {
                        e.preventDefault();
                        let $prevRow = $row.prev('tr');
                        $row.remove();
                        updateRowNumbers();
                        calculateTotals();
                        if ($prevRow.length) {
                            $prevRow.find('.sb-qty').focus().select();
                        }
                        return false;
                    }
                }
            });

        // Note: empty rows are kept on blur so clicking Add Row and moving to Description/other fields
        // never deletes the row; empty rows are pruned on submit/tender via pruneEmptyRows().

        // Clicking on description also opens item search modal
        $(document).on('click', '.sb-item-desc', function () {
            let $code = $(this).closest('tr').find('.sb-item-code');
            openItemSearchModal($code);
        });

        // Tab starts from first field (customer_id on create, first item on edit)
        setTimeout(function () {
            let isEditMode = Boolean('{{ $bill->id ?? "" }}');
            let $cust = $('#customer_id');
            if (isEditMode) {
                $('#sb-items-body tr:first .sb-item-code').focus();
            } else {
                if ($cust.length && $cust.data('select2')) {
                    $cust.data('select2').$container.find('.select2-selection').focus();
                    if ($cust.data('select2').isOpen()) {
                        $cust.select2('close');
                    }
                } else if ($cust.length) {
                    $cust.focus();
                }
            }
        }, 150);

        // Keyboard navigation in Item Search Modal (ArrowUp, ArrowDown, Enter)
        $('#sb-item-search-modal').on('keydown', function (e) {
            let $rows = $('#isl-items-body tr.isl-item-row:not(.isl-item-disabled)');
            if (!$rows.length) return;

            let $current = $rows.filter('.table-primary');
            let idx = $rows.index($current);

            if (e.key === 'ArrowDown') {
                e.preventDefault();
                idx = (idx + 1) >= $rows.length ? 0 : idx + 1;
                $rows.removeClass('table-primary');
                let $target = $rows.eq(idx).addClass('table-primary');
                if ($target[0]) {
                    $target[0].scrollIntoView({ block: 'nearest' });
                }
            } else if (e.key === 'ArrowUp') {
                e.preventDefault();
                idx = (idx - 1) < 0 ? $rows.length - 1 : idx - 1;
                $rows.removeClass('table-primary');
                let $target = $rows.eq(idx).addClass('table-primary');
                if ($target[0]) {
                    $target[0].scrollIntoView({ block: 'nearest' });
                }
            } else if (e.key === 'Enter') {
                e.preventDefault();
                let $target = $current.length ? $current : $rows.first();
                if ($target.length) {
                    $target.trigger('click');
                }
            }
        });



        // Debounced filter inputs — 300ms to avoid firing on every keystroke
        $('#isl-filter-name, #isl-filter-code').on('input', function () {
            clearTimeout(islDebounce);
            islDebounce = setTimeout(fetchItemList, 300);
        });

        // Pressing Enter inside filter immediately triggers search or selects highlighted row
        $('#isl-filter-name, #isl-filter-code').on('keydown', function (e) {
            if (e.key === 'Enter') {
                e.preventDefault();
                clearTimeout(islDebounce);
                let $rows = $('#isl-items-body tr.isl-item-row:not(.isl-item-disabled)');
                if ($rows.length) {
                    let $current = $rows.filter('.table-primary');
                    let $target = $current.length ? $current : $rows.first();
                    $target.trigger('click');
                } else {
                    fetchItemList();
                }
            }
        });

        $('#isl-filter-show-all').on('change', function () {
            fetchItemList();
        });

        $('#isl-btn-clear').on('click', function () {
            $('#isl-filter-name, #isl-filter-code').val('');
            $('#isl-filter-show-all').prop('checked', false);
            fetchItemList();
        });

        // Client-side response cache to avoid redundant API calls
        let islCache = {};
        let islLastKey = null;

        function showHintState(msg) {
            $('#isl-loading').addClass('d-none');
            $('#isl-table-wrap').addClass('d-none');
            $('#isl-items-body').empty();
            let $nr = $('#isl-no-results');
            $nr.removeClass('d-none').html(
                '<i class="fas fa-keyboard fa-2x text-muted"></i>' +
                '<p class="mt-2 text-muted">' + msg + '</p>'
            );
            $('#isl-count-label').text('');
        }

        function fetchItemList() {
            let branchId = $('[name="branch_id"]').val() || localStorage.getItem('urbanpos_active_branch_id') || 1;
            let srch    = $('#isl-filter-name').val().trim();
            let code    = $('#isl-filter-code').val().trim();
            let showAll = $('#isl-filter-show-all').is(':checked') ? 1 : 0;

            let cacheKey = branchId + '|' + srch + '|' + code + '|' + showAll;

            // Return cached result if available (always re-render into table)
            if (islCache[cacheKey]) {
                islLastKey = cacheKey;
                renderItems(islCache[cacheKey]);
                return;
            }

            islLastKey = cacheKey;
            let params = { branch_id: branchId, search: srch, code: code, show_all: showAll };

            $('#isl-loading').removeClass('d-none');
            $('#isl-no-results').addClass('d-none');
            $('#isl-table-wrap').addClass('d-none');

            $.getJSON(ISL_URL, params, function (res) {
                $('#isl-loading').addClass('d-none');
                // Cache for 60s
                islCache[cacheKey] = res.items || [];
                setTimeout(function() { delete islCache[cacheKey]; }, 60000);
                renderItems(res.items || []);
            }).fail(function () {
                $('#isl-loading').addClass('d-none');
                showHintState('Error loading items. Please try again.');
            });
        }

        function renderItems(items) {
            let $tbody = $('#isl-items-body');
            $tbody.empty();

            if (items.length === 0) {
                $('#isl-no-results').removeClass('d-none').html(
                    '<i class="fas fa-inbox fa-2x text-muted"></i>' +
                    '<p class="mt-2 text-muted">No items found.</p>'
                );
                $('#isl-count-label').text('');
                return;
            }

            // Build rows in one string for faster DOM insertion
            let html = '';
            let todayStr = new Date().toISOString().substring(0, 10);
            items.forEach(function (it, idx) {
                let itExpStr = it.exp_date ? it.exp_date.toString().substring(0, 10) : '';
                let isExpired = itExpStr && (itExpStr < todayStr);

                let codeBadge = it.code
                    ? `<span class="badge badge-secondary px-2 py-1">${it.code}</span>`
                    : `<span class="text-muted">—</span>`;
                let isAllowNeg = !!(it.allow_negative_stock);
                let isOutOfStock = parseFloat(it.qty) <= 0 && !isAllowNeg;
                let isBlocked = isOutOfStock || isExpired;
                let qtyClass = isOutOfStock ? 'text-danger font-weight-bold' : (parseFloat(it.qty) <= 0 ? 'text-warning font-weight-bold' : 'text-success font-weight-bold');

                let otherStocksBadges = '';
                let availableInOtherBranches = [];
                if (Array.isArray(it.other_stocks) && it.other_stocks.length > 0) {
                    it.other_stocks.forEach(function (ost) {
                        let ostQty = parseFloat(ost.stock || 0);
                        let ostBadgeClass = ostQty > 0 ? 'badge-info text-white' : 'badge-light text-muted border';
                        otherStocksBadges += `<div class="mt-1" style="font-size: 0.72rem; line-height: 1.2;">
                            <span class="badge ${ostBadgeClass} px-1 py-0 shadow-xs" title="Stock at ${ost.branch_name}">
                                <i class="fas fa-store mr-1"></i>${ost.branch_name}: <strong>${ostQty}</strong>
                            </span>
                        </div>`;
                        if (ostQty > 0) {
                            availableInOtherBranches.push(`${ost.branch_name} (${ostQty})`);
                        }
                    });
                }

                let rowClass = isBlocked ? 'isl-item-row isl-item-disabled text-muted bg-light' : 'isl-item-row';
                let rowStyle = isBlocked ? 'cursor: not-allowed; opacity: 0.6;' : 'cursor: pointer;';
                let actionBtn = isExpired
                    ? `<button type="button" class="btn btn-danger btn-xs px-2" disabled title="Expired Item - Cannot sell">
                        <i class="fas fa-ban mr-1"></i>Expired
                       </button>`
                    : (isOutOfStock
                        ? `<button type="button" class="btn btn-secondary btn-xs px-2" disabled title="Out of Stock - Cannot select">
                            <i class="fas fa-ban mr-1"></i>Out of Stock
                           </button>`
                        : `<button type="button" class="btn btn-success btn-xs px-2 isl-btn-select"
                            data-id="${it.id}" data-code="${it.code}">
                            <i class="fas fa-check mr-1"></i>Select
                           </button>`);

                let otherAvailNotice = (isOutOfStock && availableInOtherBranches.length > 0)
                    ? `<div class="small text-info font-weight-bold mt-1"><i class="fas fa-truck mr-1"></i>Available in other branch: ${availableInOtherBranches.join(', ')}</div>`
                    : '';

                html += `
                    <tr class="${rowClass}" style="${rowStyle}"
                        data-id="${it.id}"
                        data-code="${it.code}"
                        data-sell="${it.sell_price}"
                        data-mrp="${it.mrp}"
                        data-gst="${it.gst_percent}"
                        data-qty="${it.qty}"
                        data-allow-negative="${isAllowNeg ? '1' : '0'}"
                        data-exp="${it.exp_date || ''}"
                        data-other-hint="${availableInOtherBranches.length > 0 ? 'Available in other branch: ' + availableInOtherBranches.join(', ') : ''}">
                        <td data-col-key="seq" class="align-middle text-center font-weight-bold text-muted">${idx+1}</td>
                        <td data-col-key="name" class="align-middle font-weight-bold text-dark">
                            ${it.name}
                            ${it.part_number ? `<span class="badge badge-warning text-dark ml-1 font-weight-normal"><i class="fas fa-cog mr-1"></i>${it.part_number}</span>` : ''}
                            ${it.car_compatibility ? `<span class="badge badge-secondary ml-1 font-weight-normal"><i class="fas fa-car mr-1"></i>${it.car_compatibility}</span>` : ''}
                            ${it.warranty_months ? `<span class="badge badge-info ml-1 font-weight-normal"><i class="fas fa-shield-alt mr-1"></i>${it.warranty_months}M</span>` : ''}
                            ${isExpired ? '<span class="badge badge-danger ml-1 small">EXPIRED</span>' : (isOutOfStock ? '<span class="badge badge-secondary ml-1 small">Out of Stock</span>' : (parseFloat(it.qty) <= 0 && isAllowNeg ? '<span class="badge badge-warning ml-1 small">Allow Neg Stock</span>' : ''))}
                            ${otherAvailNotice}
                        </td>
                        <td data-col-key="code" class="align-middle text-center">${codeBadge}</td>
                        <td data-col-key="qty" class="align-middle text-right ${qtyClass}">${formatDigits(it.qty)}${otherStocksBadges}</td>
                        <td data-col-key="sell_price" class="align-middle text-right font-weight-bold text-success">${it.sell_price > 0 ? '\u20b9' + parseFloat(it.sell_price).toFixed(2) : '\u2014'}</td>
                        <td data-col-key="mrp" class="align-middle text-right text-muted">${it.mrp > 0 ? '\u20b9' + parseFloat(it.mrp).toFixed(2) : '\u2014'}</td>
                        <td data-col-key="action" class="align-middle text-center">
                            ${actionBtn}
                        </td>
                    </tr>`;
            });
            $tbody.html(html);
            if (window.applyTablePreferences) {
                window.applyTablePreferences('isl-items-table');
            }
            $('#isl-table-wrap').removeClass('d-none');
            $('#isl-count-label').text(items.length + (items.length === 100 ? '+ (showing top 100)' : '') + ' item(s) found');
            // Auto-highlight top selectable row
            $tbody.find('tr.isl-item-row:not(.isl-item-disabled)').first().addClass('table-primary');
        }

        $(document).on('mouseenter', '#isl-items-body tr.isl-item-row', function () {
            if (!$(this).hasClass('isl-item-disabled')) {
                $('#isl-items-body tr.isl-item-row').removeClass('table-primary');
                $(this).addClass('table-primary');
            }
        });

        // Clicking a row or its Select button picks the item
        $(document).on('click', '.isl-item-row, .isl-btn-select', function (e) {
            e.stopPropagation();
            let $row = $(this).hasClass('isl-item-row') ? $(this) : $(this).closest('tr');
            let allowNeg = $row.data('allow-negative') == 1 || $row.data('allow-negative-stock') == 1;
            if ($row.hasClass('isl-item-disabled') || (parseFloat($row.data('qty')) <= 0 && !allowNeg)) {
                let otherHint = $row.data('other-hint') || '';
                toastr.warning('This item is out of stock in this branch (0 quantity).' + (otherHint ? ' ' + otherHint : ''));
                return false;
            }
            let itemId   = $row.data('id');
            let itemCode = $row.data('code');

            if (! activeSearchRow || ! itemId) return;

            sbItemSelectedInModal = true;
            sbCancellingRow = null;

            // Fill code field with Item ID (Task 4) and trigger the existing lookup (which handles expiry / batch)
            activeSearchRow.find('.sb-item-code').val(itemId);
            activeSearchRow.find('.sb-item-select').val(itemId);
            let itemExp = $row.data('exp');
            if (itemExp) {
                let cleanExp = itemExp.toString().substring(0, 10);
                activeSearchRow.find('.sb-exp-date').val(cleanExp).attr('data-original-exp', cleanExp).data('original-exp', cleanExp);
            }
            processItemLookup(null, activeSearchRow, itemId);
            $('#sb-item-search-modal').modal('hide');
        });

        let sbCancellingRow = null;
        let sbItemSelectedInModal = false;

        // When modal closes, cleanly dismiss and prevent auto-reopen
        $('#sb-item-search-modal').on('show.bs.modal', function () {
            islModalOpen = true;
            islModalClosing = false;
            islLastKey = null;
            sbItemSelectedInModal = false;
            sbCancellingRow = null;
        });

        $('#sb-item-search-modal').on('hide.bs.modal', function () {
            islModalOpen = false;
            islModalClosing = false;
            if (!sbItemSelectedInModal && activeSearchRow && activeSearchRow.length) {
                let selectedId = activeSearchRow.find('.sb-item-select').val();
                if (!selectedId) {
                    sbCancellingRow = activeSearchRow;
                }
            }
        });

        $('#sb-item-search-modal').on('hidden.bs.modal', function () {
            islModalOpen = false;
            islModalClosing = false;
            islLastKey = null;

            if (!sbItemSelectedInModal) {
                if (sbCancellingRow && sbCancellingRow.length) {
                    let hasItemId = sbCancellingRow.find('.sb-item-select').val();
                    let codeVal = $.trim(sbCancellingRow.find('.sb-item-code').val());
                    let totalRows = $('#sb-items-body tr').length;
                    if (!hasItemId && !codeVal && totalRows > 1) {
                        sbCancellingRow.remove();
                        updateRowNumbers();
                        calculateTotals();
                    } else if (!hasItemId) {
                        setTimeout(function () {
                            sbCancellingRow.find('.sb-item-code').focus().select();
                        }, 50);
                    }
                }
                sbCancellingRow = null;
                activeSearchRow = null;
                return;
            }

            sbItemSelectedInModal = false;
            sbCancellingRow = null;
            activeSearchRow = null;
        });


        function updateBranchBadge() {
            let branchName = $('input[name="branch_id"]').prev().val() || 'Active Branch';
            $('#sb-branch-badge').html('<i class="fas fa-store mr-1"></i> Active Branch: <strong>' + branchName + '</strong>');
        }
        updateBranchBadge();

        function pruneEmptyRows() {
            let removed = false;
            $('#sb-items-body tr').each(function () {
                let $r = $(this);
                let itemId = $r.find('.sb-item-select').val();
                let code = $.trim($r.find('.sb-item-code').val());
                if (!itemId && !code && $('#sb-items-body tr').length > 1) {
                    $r.remove();
                    removed = true;
                }
            });
            if (removed) {
                updateRowNumbers();
                calculateTotals();
            }
            return removed;
        }

        function updateRowNumbers() {
            $('#sb-items-body tr').each(function (idx) {
                $(this).find('.sb-sr-no').text(idx + 1);
            });
        }

        function formatDigits(num) {
            if (num === '' || num === null || num === undefined || isNaN(num)) return '';
            let n = parseFloat(num);
            return (n % 1 === 0) ? n.toFixed(0) : n.toString();
        }

        function getRowBatchKey($row) {
            let itemId = $row.find('.sb-item-select').val();
            if (!itemId) return null;
            let batchNo = ($row.find('.sb-item-batch-no').val() || '').trim();
            let exp = ($row.find('.sb-exp-date').val() || '').trim();
            if (exp) exp = exp.substring(0, 10);
            if (!batchNo && !exp) {
                return itemId + '___DEFAULT';
            }
            return itemId + '___' + (batchNo ? ('B:' + batchNo) : '') + (exp ? ('_E:' + exp) : '');
        }

        function getRowBatchLabel($row) {
            let batchNo = ($row.find('.sb-item-batch-no').val() || '').trim();
            let exp = ($row.find('.sb-exp-date').val() || '').trim();
            if (exp) exp = exp.substring(0, 10);
            if (batchNo && exp) return 'Batch ' + batchNo + ' (Exp: ' + exp + ')';
            if (batchNo) return 'Batch ' + batchNo;
            if (exp) return 'Batch (Exp: ' + exp + ')';
            return 'Stock';
        }

        function getRowBatchStock($row) {
            let bVal = $row.find('.sb-item-batch-stock').val();
            if (bVal === undefined || bVal === '') bVal = $row.data('batch-stock');
            if (bVal !== undefined && bVal !== '' && bVal !== null && !isNaN(parseFloat(bVal))) {
                return parseFloat(bVal);
            }
            let batches = $row.data('batches') || [];
            let bNo = ($row.find('.sb-item-batch-no').val() || '').trim();
            let exp = ($row.find('.sb-exp-date').val() || '').trim();
            if (exp) exp = exp.substring(0, 10);
            let rowMrp = parseFloat($row.find('.sb-mrp').val() || $row.find('.sb-item-mrp').val() || 0);
            let rowSell = parseFloat($row.find('.sb-sell-price').val() || 0);
            let matched = batches.find(b => {
                let bExp = b.exp_date ? b.exp_date.toString().substring(0, 10) : '';
                let bNum = (b.batch_no || '').trim();
                let bMrp = parseFloat(b.mrp || 0);
                let bSell = parseFloat(b.sell_price || 0);
                if (bNo && bNum) return bNo.toLowerCase() === bNum.toLowerCase();
                if (exp && bExp) {
                    if (rowMrp > 0 && bMrp > 0 && Math.abs(rowMrp - bMrp) > 0.01) return false;
                    if (rowSell > 0 && bSell > 0 && Math.abs(rowSell - bSell) > 0.01) return false;
                    return exp === bExp;
                }
                if (!bNo && !exp && !bNum && !bExp) return true;
                return false;
            });
            if (matched && matched.qty !== undefined && matched.qty !== null) {
                let q = parseFloat(matched.qty);
                if (!isNaN(q)) {
                    $row.find('.sb-item-batch-stock').val(q);
                    $row.data('batch-stock', q).attr('data-batch-stock', q);
                    return q;
                }
            }
            // Fallback to row stock
            let stockVal = $row.find('.sb-item-stock-val').val();
            if (stockVal === undefined || stockVal === '') stockVal = $row.data('stock');
            if (stockVal !== undefined && stockVal !== '' && stockVal !== null && !isNaN(parseFloat(stockVal))) {
                return parseFloat(stockVal);
            }
            return null;
        }

        function calculateRow($row, source) {
            let qty = parseFloat($row.find('.sb-qty').val()) || 0;
            let sellPrice = parseFloat($row.find('.sb-sell-price').val()) || 0;
            let mrp = parseFloat($row.find('.sb-mrp').val()) || 0;
            let stockVal = $row.find('.sb-item-stock-val').val();
            if (stockVal === undefined || stockVal === '') stockVal = $row.data('stock');
            let stock = parseFloat(stockVal) || 0;

            let base = qty * sellPrice;
            let $discPct = $row.find('.sb-disc-percent');
            let $discAmt = $row.find('.sb-disc-amount');
            let gst = parseFloat($row.find('.sb-gst-percent').val()) || 0;

            let discPct = parseFloat($discPct.val()) || 0;
            let discAmt = parseFloat($discAmt.val()) || 0;

            if (source === 'percent') {
                if (base > 0 && discPct > 0) {
                    discAmt = Math.round((base * discPct / 100) * 100) / 100;
                    $discAmt.val(discAmt > 0 ? discAmt.toFixed(2) : '');
                } else if (discPct === 0) {
                    discAmt = 0;
                    $discAmt.val('');
                }
            } else if (source === 'amount') {
                if (base > 0 && discAmt > 0) {
                    discPct = Math.round(((discAmt / base) * 100) * 100) / 100;
                    $discPct.val(discPct > 0 ? formatDigits(discPct) : '');
                } else if (discAmt === 0) {
                    discPct = 0;
                    $discPct.val('');
                }
            } else {
                if (discPct > 0 && base > 0) {
                    discAmt = Math.round((base * discPct / 100) * 100) / 100;
                    $discAmt.val(discAmt > 0 ? discAmt.toFixed(2) : '');
                } else if (discAmt > 0 && base > 0) {
                    discPct = Math.round(((discAmt / base) * 100) * 100) / 100;
                    $discPct.val(discPct > 0 ? formatDigits(discPct) : '');
                }
            }

            // Tax-Inclusive GST calculation
            // Selling price already includes GST. Net Amount = Base - Disc Amount!
            let net = Math.max(0, base - discAmt);
            let gstTaxAmt = 0;
            if (net > 0 && gst > 0) {
                let preTax = net / (1 + (gst / 100));
                gstTaxAmt = Math.round((net - preTax) * 100) / 100;
            }

            $row.find('.sb-gst-tax-amount').val(gstTaxAmt > 0 ? gstTaxAmt.toFixed(2) : '0.00');

            if (base > 0) {
                $row.find('.sb-row-net').text(net > 0 ? net.toFixed(2) : '');
            } else {
                $row.find('.sb-row-net').text('');
            }

            // Strict stock validation: check TOTAL qty across ALL rows for the same item and batch
            let $qtyInput = $row.find('.sb-qty');
            let itemId = $row.find('.sb-item-select').val();
            let isAllowNegative = $row.data('allow-negative-stock') == 1 ||
                                  ($row.data('item-data') && $row.data('item-data').allow_negative_stock);

            let rowHasBatchError = false;
            let rowHasStockError = false;

            if (!isAllowNegative && itemId && qty > 0) {
                let bKey = getRowBatchKey($row);
                let bStock = getRowBatchStock($row);
                let bLabel = getRowBatchLabel($row);

                // 1. Strict Batch Stock Check across ALL rows
                let origRowQty = parseFloat($row.data('original-qty') || $row.find('.sb-item-original-qty').val()) || 0;
                let effectiveBStock = bStock !== null ? Math.max(bStock, origRowQty) : null;

                if (bKey && effectiveBStock !== null && !isNaN(effectiveBStock) && effectiveBStock >= 0) {
                    let totalForBatch = 0;
                    $('#sb-items-body tr').each(function () {
                        if (getRowBatchKey($(this)) === bKey) {
                            totalForBatch += parseFloat($(this).find('.sb-qty').val()) || 0;
                        }
                    });

                    $('#sb-items-body tr').each(function () {
                        if (getRowBatchKey($(this)) === bKey) {
                            let $q = $(this).find('.sb-qty');
                            let $r = $(this);
                            let rOrig = parseFloat($r.data('original-qty') || $r.find('.sb-item-original-qty').val()) || 0;
                            let rEffectiveBStock = Math.max(effectiveBStock, rOrig);
                            if (totalForBatch > rEffectiveBStock + 0.0001) {
                                let errMsg = bLabel + ' has only ' + formatDigits(rEffectiveBStock) + ' available (entered ' + formatDigits(totalForBatch) + ' across rows)!';
                                $q.addClass('border-danger text-danger is-invalid').attr('title', errMsg);
                                $r.find('.sb-qty-error-msg').text(errMsg).show();
                                if ($(this)[0] === $row[0]) rowHasBatchError = true;
                            } else {
                                $q.removeClass('border-danger text-danger is-invalid').attr('title', '');
                                $r.find('.sb-qty-error-msg').text('').hide();
                            }
                        }
                    });
                }

                // 2. Strict Product Stock Check across ALL rows
                let effectiveProductStock = stock >= 0 ? Math.max(stock, origRowQty) : stock;
                if (effectiveProductStock >= 0) {
                    let totalForItem = 0;
                    $('#sb-items-body tr').each(function () {
                        if ($(this).find('.sb-item-select').val() === itemId) {
                            totalForItem += parseFloat($(this).find('.sb-qty').val()) || 0;
                        }
                    });

                    $('#sb-items-body tr').each(function () {
                        if ($(this).find('.sb-item-select').val() === itemId) {
                            let $q = $(this).find('.sb-qty');
                            let $r = $(this);
                            let rOrig = parseFloat($r.data('original-qty') || $r.find('.sb-item-original-qty').val()) || 0;
                            let rEffectiveStock = Math.max(effectiveProductStock, rOrig);
                            if (totalForItem > rEffectiveStock + 0.0001) {
                                let errMsg = 'Maximum available quantity is ' + formatDigits(rEffectiveStock) + '.';
                                $q.addClass('border-danger text-danger is-invalid').attr('title', errMsg);
                                $r.find('.sb-qty-error-msg').text(errMsg).show();
                                if ($(this)[0] === $row[0]) rowHasStockError = true;
                            } else if (!rowHasBatchError) {
                                $q.removeClass('border-danger text-danger is-invalid').attr('title', '');
                                $r.find('.sb-qty-error-msg').text('').hide();
                            }
                        }
                    });
                }
            } else if (itemId && qty > 0) {
                $qtyInput.removeClass('border-danger text-danger is-invalid').attr('title', '');
                $row.find('.sb-qty-error-msg').text('').hide();
            }

            // Real-time inline field validation (Task 11)
            if (itemId) {
                if (qty <= 0) {
                    if ($qtyInput.val() !== '' || document.activeElement !== $qtyInput[0]) {
                        $qtyInput.addClass('border-danger text-danger is-invalid')
                                 .attr('title', 'Quantity must be greater than 0');
                        $row.find('.sb-qty-error-msg').text('Qty > 0').show();
                    } else {
                        $qtyInput.removeClass('border-danger text-danger is-invalid').attr('title', '');
                        $row.find('.sb-qty-error-msg').text('').hide();
                    }
                } else if (!isAllowNegative && (rowHasBatchError || rowHasStockError)) {
                    // Handled above in strict batch/item stock check
                } else {
                    $qtyInput.removeClass('border-danger text-danger is-invalid').attr('title', '');
                    $row.find('.sb-qty-error-msg').text('').hide();
                }

                let $sell = $row.find('.sb-sell-price');
                $sell.removeClass('border-danger text-danger is-invalid').attr('title', '');

                let $discPctInput = $row.find('.sb-disc-percent');
                let $discAmtInput = $row.find('.sb-disc-amount');
                let isDiscPctInvalid = discPct < 0 || discPct > 100;
                let isDiscAmtInvalid = discAmt < 0 || (base > 0 && discAmt > base);

                if (isDiscPctInvalid) {
                    $discPctInput.addClass('border-danger text-danger is-invalid')
                                 .attr('title', 'Discount % cannot exceed 100%');
                } else {
                    $discPctInput.removeClass('border-danger text-danger is-invalid').attr('title', '');
                }

                if (isDiscAmtInvalid) {
                    $discAmtInput.addClass('border-danger text-danger is-invalid')
                                 .attr('title', 'Discount amount cannot exceed item gross total (₹' + base.toFixed(2) + ')');
                } else {
                    $discAmtInput.removeClass('border-danger text-danger is-invalid').attr('title', '');
                }

                let $exp = $row.find('.sb-exp-date');
                let expVal = $exp.val();
                let todayStr = new Date().toISOString().substring(0, 10);
                if (expVal && expVal.substring(0, 10) < todayStr) {
                    $exp.addClass('border-danger bg-danger text-white is-invalid')
                        .attr('title', 'Product is expired!');
                } else {
                    $exp.removeClass('border-danger bg-danger text-white is-invalid').attr('title', '');
                }
            }

            calculateTotals();
        }

        // Header Validation (Task 11)
        function validateSbHeader(showAlert = false, markFields = true) {
            let isValid = true;
            let $cust = $('#customer_id');
            let custVal = $cust.val();
            let $custSelect2 = $cust.next('.select2-container').find('.select2-selection');

            if (!custVal) {
                if (markFields) {
                    $cust.addClass('is-invalid');
                    $custSelect2.addClass('border-danger');
                }
                if (showAlert) {
                    let msg = 'Please select a Customer first before entering items.';
                    if (window.toastr) toastr.warning(msg, 'Customer Required');
                    else alert(msg);
                    $cust.select2('open');
                }
                isValid = false;
            } else {
                $cust.removeClass('is-invalid');
                $custSelect2.removeClass('border-danger');
            }

            let $branch = $('[name="branch_id"]');
            if (!$branch.val()) {
                if (showAlert && isValid) {
                    let msg = 'Please select an active Branch.';
                    if (window.toastr) toastr.warning(msg, 'Branch Required');
                    else alert(msg);
                }
                isValid = false;
            }

            function getIndianDateTimeIso(bufferMinutes = 0) {
                try {
                    const d = new Date(Date.now() + (bufferMinutes * 60000));
                    return d.toLocaleString('sv-SE', { timeZone: 'Asia/Kolkata' }).replace(' ', 'T').slice(0, 16);
                } catch(e) {
                    const d = new Date(Date.now() + (bufferMinutes * 60000));
                    return new Date(d.getTime() - d.getTimezoneOffset() * 60000).toISOString().slice(0, 16);
                }
            }

            let $date = $('input[name="bill_date"]');
            const dateVal = $date.val();
            const localIso = getIndianDateTimeIso(0);
            const maxAllowedIso = getIndianDateTimeIso(10);
            const yearMatch = dateVal ? dateVal.match(/^(\d{4})/) : null;
            const parsedYear = yearMatch ? parseInt(yearMatch[1], 10) : 0;

            if (!dateVal || parsedYear < 2020 || parsedYear > 2035 || dateVal > maxAllowedIso) {
                if (markFields) $date.addClass('is-invalid border-danger');
                if (showAlert && isValid) {
                    let msg = !dateVal ? 'Please select a Bill Date.' : (dateVal > maxAllowedIso ? 'Future Bill Date & Time is not allowed.' : 'Please enter a valid Bill Date (Year between 2020 and 2035).');
                    if (window.toastr) toastr.warning(msg, 'Invalid Date');
                    else alert(msg);
                    $date.focus();
                }
                isValid = false;
            } else {
                $date.removeClass('is-invalid border-danger');
            }

            return isValid;
        }

        // Validate stock, quantities, pricing, and expiry across all rows (Task 11)
        function validateStockErrors() {
            let itemTotals = {};
            let itemStocks = {};
            let batchTotals = {};
            let batchStocks = {};
            let todayStr = new Date().toISOString().substring(0, 10);

            $('#sb-items-body tr').each(function () {
                let itemId = $(this).find('.sb-item-select').val();
                let qty = parseFloat($(this).find('.sb-qty').val()) || 0;
                let stockVal = $(this).find('.sb-item-stock-val').val();
                if (stockVal === undefined || stockVal === '') stockVal = $(this).data('stock');
                let stock = parseFloat(stockVal);

                let bKey = getRowBatchKey($(this));
                let bStock = getRowBatchStock($(this));

                if (itemId) {
                    itemTotals[itemId] = (itemTotals[itemId] || 0) + qty;
                    if (!isNaN(stock)) {
                        itemStocks[itemId] = stock;
                    }

                    if (bKey) {
                        batchTotals[bKey] = (batchTotals[bKey] || 0) + qty;
                        if (bStock !== null && !isNaN(bStock)) {
                            batchStocks[bKey] = bStock;
                        }
                    }
                }
            });

            let hasError = false;
            let firstErrorMsg = '';
            let firstErrorEl = null;
            let validItemCount = 0;

            $('#sb-items-body tr').each(function (idx) {
                let $row = $(this);
                let itemId = $row.find('.sb-item-select').val();
                let $qtyInput = $row.find('.sb-qty');
                let qty = parseFloat($qtyInput.val()) || 0;
                let sellPrice = parseFloat($row.find('.sb-sell-price').val()) || 0;
                let mrp = parseFloat($row.find('.sb-mrp').val()) || 0;
                let exp = $row.find('.sb-exp-date').val();

                if (itemId) {
                    let totalQty = itemTotals[itemId] || 0;
                    let stock = itemStocks[itemId] !== undefined ? itemStocks[itemId] : null;
                    let isAllowNegative = $row.data('allow-negative-stock') == 1 ||
                                          ($row.data('item-data') && $row.data('item-data').allow_negative_stock);

                    let bKey = getRowBatchKey($row);
                    let bTotal = bKey ? (batchTotals[bKey] || 0) : 0;
                    let bStock = (bKey && batchStocks[bKey] !== undefined) ? batchStocks[bKey] : getRowBatchStock($row);
                    let bLabel = getRowBatchLabel($row);

                    let origRowQty = parseFloat($row.data('original-qty') || $row.find('.sb-item-original-qty').val()) || 0;
                    let effectiveBStock = bStock !== null ? Math.max(bStock, origRowQty) : null;
                    let effectiveStock = stock !== null ? Math.max(stock, origRowQty) : null;

                    if (qty <= 0) {
                        $qtyInput.addClass('border-danger text-danger is-invalid')
                                 .attr('title', 'Quantity must be greater than 0.');
                        hasError = true;
                        if (!firstErrorMsg) {
                            firstErrorMsg = `Row #${idx + 1}: Quantity must be greater than 0.`;
                            firstErrorEl = $qtyInput;
                        }
                    } else if (!isAllowNegative && effectiveBStock !== null && effectiveBStock >= 0 && (bTotal > effectiveBStock + 0.0001)) {
                        let errMsg = bLabel + ' has only ' + formatDigits(effectiveBStock) + ' available (entered ' + formatDigits(bTotal) + ' across rows)!';
                        $qtyInput.addClass('border-danger text-danger is-invalid').attr('title', errMsg);
                        $row.find('.sb-qty-error-msg').text(errMsg).show();
                        hasError = true;
                        if (!firstErrorMsg) {
                            let itemName = $row.find('.sb-item-desc').val() || `Row #${idx + 1}`;
                            firstErrorMsg = `${itemName} [${bLabel}]: Quantity (${formatDigits(bTotal)}) exceeds available batch stock (${formatDigits(effectiveBStock)}).`;
                            firstErrorEl = $qtyInput;
                        }
                    } else if (!isAllowNegative && effectiveStock !== null && effectiveStock >= 0 && totalQty > effectiveStock + 0.0001) {
                        $qtyInput.addClass('border-danger text-danger is-invalid')
                                 .attr('title', 'Total qty (' + formatDigits(totalQty) + ') across all rows exceeds stock (' + formatDigits(effectiveStock) + ')!');
                        $row.find('.sb-qty-error-msg').text('Maximum available quantity is ' + formatDigits(effectiveStock) + '.').show();
                        hasError = true;
                        if (!firstErrorMsg) {
                            let itemName = $row.find('.sb-item-desc').val() || `Row #${idx + 1}`;
                            firstErrorMsg = `${itemName}: Quantity (${formatDigits(totalQty)}) exceeds available stock (${formatDigits(effectiveStock)}).`;
                            firstErrorEl = $qtyInput;
                        }
                    } else {
                        $qtyInput.removeClass('border-danger text-danger is-invalid').attr('title', '');
                        $row.find('.sb-qty-error-msg').text('').hide();
                        validItemCount++;
                    }

                    // Manual Sell Price allowed regardless of placeholder MRP

                    if (exp && exp.substring(0, 10) < todayStr) {
                        $row.find('.sb-exp-date').addClass('border-danger bg-danger text-white is-invalid');
                        hasError = true;
                        if (!firstErrorMsg) {
                            firstErrorMsg = `Row #${idx + 1}: Product has expired (${exp}) and cannot be sold.`;
                            firstErrorEl = $row.find('.sb-exp-date');
                        }
                    }

                    let lineDiscPct = parseFloat($row.find('.sb-disc-percent').val()) || 0;
                    let lineDiscAmt = parseFloat($row.find('.sb-disc-amount').val()) || 0;
                    let lineBase = qty * sellPrice;

                    if (lineDiscPct < 0 || lineDiscPct > 100) {
                        $row.find('.sb-disc-percent').addClass('border-danger text-danger is-invalid');
                        hasError = true;
                        if (!firstErrorMsg) {
                            firstErrorMsg = `Row #${idx + 1}: Discount % (${lineDiscPct}%) cannot exceed 100%.`;
                            firstErrorEl = $row.find('.sb-disc-percent');
                        }
                    }

                    if (lineDiscAmt < 0 || (lineBase > 0 && lineDiscAmt > lineBase)) {
                        $row.find('.sb-disc-amount').addClass('border-danger text-danger is-invalid');
                        hasError = true;
                        if (!firstErrorMsg) {
                            firstErrorMsg = `Row #${idx + 1}: Discount amount (₹${lineDiscAmt}) cannot exceed item gross total (₹${lineBase.toFixed(2)}).`;
                            firstErrorEl = $row.find('.sb-disc-amount');
                        }
                    }
                } else {
                    $qtyInput.removeClass('border-danger text-danger is-invalid').attr('title', '');
                    $row.find('.sb-qty-error-msg').text('').hide();
                }
            });

            return {
                hasStockError: hasError,
                hasError: hasError,
                errorMsg: firstErrorMsg,
                errorEl: firstErrorEl,
                validItemCount: validItemCount
            };
        }

        function calculateTotals(isManualRoundOff) {
            let totalQty = 0;
            let totalDisc = 0;
            let totalGst = 0;
            let totalNet = 0;
            let itemCount = 0;

            $('#sb-items-body tr').each(function () {
                let $r = $(this);
                let qty = parseFloat($r.find('.sb-qty').val()) || 0;
                let sellPrice = parseFloat($r.find('.sb-sell-price').val()) || 0;
                let discAmt = parseFloat($r.find('.sb-disc-amount').val()) || 0;
                let gst = parseFloat($r.find('.sb-gst-percent').val()) || 0;

                if (qty > 0 || sellPrice > 0) {
                    itemCount++;
                    let base = qty * sellPrice;
                    let net = Math.max(0, base - discAmt);
                    let gstAmt = 0;
                    if (net > 0 && gst > 0) {
                        let preTax = net / (1 + (gst / 100));
                        gstAmt = Math.round((net - preTax) * 100) / 100;
                    }

                    totalQty += qty;
                    totalDisc += discAmt;
                    totalGst += gstAmt;
                    totalNet += net;
                }
            });

            let extraCess = parseFloat($('input[name="total_extra_cess"]').val()) || 0;
            let calCess = parseFloat($('input[name="gst_calamity_cess"]').val()) || 0;
            let billDiscount = Math.max(0, parseFloat($('input[name="bill_discount"]').val()) || 0);
            let rawTotal = Math.max(0, totalNet + extraCess + calCess - billDiscount);

            let finalTotal = 0;
            let roundOff = 0;

            if (isManualRoundOff) {
                roundOff = parseFloat($('input[name="round_off"]').val()) || 0;
                finalTotal = Math.round((rawTotal + roundOff) * 100) / 100;
            } else {
                let roundedTotal = Math.round(rawTotal);
                roundOff = Math.round((roundedTotal - rawTotal) * 100) / 100;
                $('input[name="round_off"]').val(roundOff !== 0 ? roundOff.toFixed(2) : '0.00');
                finalTotal = roundedTotal;
            }

            $('#footer-sb-qty').text(totalQty > 0 ? formatDigits(totalQty) : '');
            $('#footer-sb-disc').text(totalDisc > 0 ? totalDisc.toFixed(2) : '');
            $('#footer-sb-tax').text(totalGst > 0 ? totalGst.toFixed(2) : '');
            $('#footer-sb-net').text(totalNet > 0 ? totalNet.toFixed(2) : '');

            // Show bill discount indicator
            if (billDiscount > 0) {
                $('#display-sb-final-total').closest('span').find('.sb-bill-disc-label').remove();
                $('#display-sb-final-total').attr('title', 'Includes Bill Discount: -₹' + billDiscount.toFixed(2));
            } else {
                $('#display-sb-final-total').removeAttr('title');
            }

            $('#display-sb-final-total').text(finalTotal > 0 ? finalTotal.toFixed(2) : '0.00');
            $('#sb-total-items-badge').html('<span class="badge badge-primary px-3 py-2 font-weight-bold">' + itemCount + ' Item' + (itemCount === 1 ? '' : 's') + '</span>');

            updateSaveButtonState();
        }

        // Update Save button status title and validation indicators
        function updateSaveButtonState() {
            let res = validateStockErrors();
            let $saveBtns = $('button[type="submit"], #sb-main-save-btn');
            let isHeaderValid = validateSbHeader(false, false);

            if (res.hasStockError || res.validItemCount === 0 || !isHeaderValid) {
                let reason = !isHeaderValid
                    ? 'Please select required header fields (Customer, Branch, Bill Date).'
                    : (res.validItemCount === 0 
                        ? 'Please add at least 1 item with valid quantity.' 
                        : (res.errorMsg || 'Some item quantities exceed available stock or are invalid.'));
                $saveBtns.attr('title', reason);
                $('#sb-btn-f6-tender').attr('title', 'F6 — ' + reason);
            } else {
                $saveBtns.attr('title', 'Save Bill');
                $('#sb-btn-f6-tender').attr('title', 'F6 — Save & Tender');
            }
        }

        // Open Batch Selection Modal
        function showBatchModal($row, item, batches) {
            activeModalRow = $row;
            $('#modal-item-title').text(item.name || 'Item');
            $('#modal-item-code').text(item.item_code || item.ean_upc_code || '—');

            let $tbody = $('#modal-batches-body');
            $tbody.empty();

            let inStockBatches = (batches || []).filter(function (b) {
                return parseFloat(b.qty || 0) > 0;
            });

            if (inStockBatches.length === 0) {
                toastr.warning('No batches in stock for ' + (item.name || 'this item') + '.');
                return;
            }

            let todayBatchStr = new Date().toISOString().substring(0, 10);
            inStockBatches.forEach(function (b, idx) {
                let pName = b.productname || item.name || 'Item';
                let pCode = b.code || item.item_code || item.ean_upc_code || '—';
                let expDisplay = 'No Expiry';
                let bExpStr = '';
                if (b.exp_date) {
                    let clean = b.exp_date.toString().substring(0, 10).replace(/\//g, '-');
                    let p = clean.split('-');
                    if (p.length === 3) {
                        if (p[0].length === 4) {
                            // YYYY-MM-DD -> DD-MM-YYYY
                            expDisplay = p[2] + '-' + p[1] + '-' + p[0];
                            bExpStr = clean;
                        } else {
                            // DD-MM-YYYY
                            expDisplay = p[0] + '-' + p[1] + '-' + p[2];
                            bExpStr = p[2] + '-' + p[1] + '-' + p[0];
                        }
                    } else {
                        expDisplay = clean;
                        bExpStr = clean;
                    }
                }
                let isBatchExpired = bExpStr && (bExpStr < todayBatchStr);
                let qtyNum = parseFloat(b.qty || 0);
                let isBatchOOS = qtyNum <= 0;
                let isBlocked = isBatchExpired || isBatchOOS;
                let qtyDisplay = parseInt(qtyNum, 10) || 0;
                let sellDisplay = b.sell_price ? '₹' + parseFloat(b.sell_price).toFixed(2) : '—';
                let mrpDisplay = b.mrp ? '₹' + parseFloat(b.mrp).toFixed(2) : '—';
                let bRowClass = isBlocked ? 'batch-select-row batch-disabled text-muted bg-light' : 'batch-select-row batch-nav-row';
                let bRowStyle = isBlocked ? 'cursor: not-allowed; opacity: 0.65;' : 'cursor: pointer;';
                let bActionBtn = isBatchExpired
                    ? `<button type="button" class="btn btn-danger btn-xs px-2" disabled title="Batch Expired">
                        <i class="fas fa-ban mr-1"></i>Expired
                       </button>`
                    : (isBatchOOS
                        ? `<button type="button" class="btn btn-secondary btn-xs px-2" disabled title="Out of Stock">
                            <i class="fas fa-ban mr-1"></i>Out of Stock
                           </button>`
                        : `<button type="button" class="btn btn-success btn-xs px-2 btn-apply-batch" 
                            data-batch="${b.raw_batch_no !== undefined ? b.raw_batch_no : (b.batch_no || '')}"
                            data-exp="${b.exp_date || ''}" 
                            data-sell="${b.sell_price || ''}" 
                            data-mrp="${b.mrp || ''}"
                            data-qty="${qtyNum}">
                            <i class="fas fa-check mr-1"></i> Select
                           </button>`);

                let tr = `
                    <tr class="${bRowClass}" style="${bRowStyle}" 
                        data-batch="${b.raw_batch_no !== undefined ? b.raw_batch_no : (b.batch_no || '')}"
                        data-exp="${b.exp_date || ''}" 
                        data-sell="${b.sell_price || ''}" 
                        data-mrp="${b.mrp || ''}"
                        data-qty="${qtyNum}"
                        title="${isBatchExpired ? 'Batch expired - cannot select' : (isBatchOOS ? 'Batch out of stock' : 'Click or press Enter to select this batch')}">
                        <td class="align-middle text-center font-weight-bold">${idx + 1}</td>
                        <td class="align-middle font-weight-bold text-dark">${pName} ${isBatchExpired ? '<span class="badge badge-danger ml-1 small">EXPIRED</span>' : (isBatchOOS ? '<span class="badge badge-secondary ml-1 small">No Stock</span>' : '')}</td>
                        <td class="align-middle text-center"><span class="badge badge-secondary px-2 py-1">${pCode}</span></td>
                        <td class="align-middle text-center font-weight-bold ${isBatchExpired ? 'text-danger font-weight-bolder' : 'text-primary'}"><i class="far fa-calendar-alt mr-1"></i> ${expDisplay}</td>
                        <td class="align-middle text-right font-weight-bold ${isBatchOOS ? 'text-danger' : ''}">${qtyDisplay}</td>
                        <td class="align-middle text-right font-weight-bold text-success">${sellDisplay}</td>
                        <td class="align-middle text-right text-muted">${mrpDisplay}</td>
                        <td class="align-middle text-center">
                            ${bActionBtn}
                        </td>
                    </tr>
                `;
                $tbody.append(tr);
            });

            $('#sb-batch-modal').modal('show');
            setTimeout(function() {
                let $firstNav = $('#modal-batches-body tr.batch-nav-row:first');
                if ($firstNav.length) {
                    highlightBatchNavRow($firstNav);
                } else {
                    $('#modal-batches-body tr:not(.batch-disabled):first .btn-apply-batch').focus();
                }
            }, 300);
        }

        function highlightBatchNavRow($row) {
            if (!$row || !$row.length) return;
            $('#modal-batches-body tr.batch-nav-row').removeClass('batch-row-selected');
            $row.addClass('batch-row-selected');
            $row[0].scrollIntoView({ block: 'nearest' });
            $row.find('.btn-apply-batch').focus();
        }

        // Keyboard navigation for Batch Selection Modal (ArrowUp, ArrowDown, Enter, Esc, 1-9)
        $(document).on('keydown', function (e) {
            let $modal = $('#sb-batch-modal');
            if (!$modal.is(':visible') && !$modal.hasClass('show')) return;

            let $selectableRows = $('#modal-batches-body tr.batch-nav-row');
            if (!$selectableRows.length) return;

            let $current = $('#modal-batches-body tr.batch-row-selected');
            let idx = $selectableRows.index($current);
            if (idx === -1) idx = 0;

            if (e.key === 'ArrowDown') {
                e.preventDefault();
                e.stopPropagation();
                let nextIdx = (idx + 1) % $selectableRows.length;
                highlightBatchNavRow($selectableRows.eq(nextIdx));
            } else if (e.key === 'ArrowUp') {
                e.preventDefault();
                e.stopPropagation();
                let prevIdx = (idx - 1 + $selectableRows.length) % $selectableRows.length;
                highlightBatchNavRow($selectableRows.eq(prevIdx));
            } else if (e.key === 'Enter') {
                e.preventDefault();
                e.stopPropagation();
                let $target = $current.length ? $current : $selectableRows.first();
                if ($target.length && !$target.hasClass('batch-disabled')) {
                    let exp = $target.data('exp') || '';
                    let sell = $target.data('sell') || '';
                    let mrp = $target.data('mrp') || '';
                    let batch = $target.data('batch') || '';
                    let batchQty = $target.data('qty');
                    applyBatchToRow(exp, sell, mrp, batch, batchQty);
                }
            } else if (e.key >= '1' && e.key <= '9') {
                let numIdx = parseInt(e.key, 10) - 1;
                if (numIdx < $selectableRows.length) {
                    e.preventDefault();
                    e.stopPropagation();
                    let $target = $selectableRows.eq(numIdx);
                    if (!$target.hasClass('batch-disabled')) {
                        let exp = $target.data('exp') || '';
                        let sell = $target.data('sell') || '';
                        let mrp = $target.data('mrp') || '';
                        let batch = $target.data('batch') || '';
                        let batchQty = $target.data('qty');
                        applyBatchToRow(exp, sell, mrp, batch, batchQty);
                    }
                }
            }
        });

        $(document).on('mouseenter', '#modal-batches-body tr.batch-nav-row', function () {
            $('#modal-batches-body tr.batch-nav-row').removeClass('batch-row-selected');
            $(this).addClass('batch-row-selected');
        });

        function applyBatchToRow(exp, sell, mrp, batch, batchQty) {
            if (!activeModalRow) return;
            if (batch !== undefined) {
                activeModalRow.find('.sb-item-batch-no').val(batch || '');
            }
            if (batchQty !== undefined && batchQty !== null && batchQty !== '') {
                let bQtyNum = parseFloat(batchQty);
                if (!isNaN(bQtyNum)) {
                    activeModalRow.find('.sb-item-batch-stock').val(bQtyNum);
                    activeModalRow.data('batch-stock', bQtyNum).attr('data-batch-stock', bQtyNum);
                }
            }
            if (exp) {
                let cleanExp = exp.toString().substring(0, 10);
                let todayStr = new Date().toISOString().substring(0, 10);
                if (cleanExp < todayStr) {
                    if (window.toastr) {
                        toastr.error('Cannot select expired batch (Expired on ' + cleanExp + '). Selling expired products is prohibited.', 'Expired Batch');
                    } else {
                        console.warn('Cannot select expired batch: ' + cleanExp);
                    }
                    return;
                }
                activeModalRow.find('.sb-exp-date').val(cleanExp).attr('data-original-exp', cleanExp).data('original-exp', cleanExp);
            }
            if (sell && parseFloat(sell) > 0) activeModalRow.find('.sb-sell-price').val(parseFloat(sell).toFixed(2));
            if (mrp && parseFloat(mrp) > 0) activeModalRow.find('.sb-mrp').val(parseFloat(mrp).toFixed(2));

            $('#sb-batch-modal').modal('hide');
            calculateRow(activeModalRow, 'base');
            saveBillDraft(); // Save draft after batch is applied
            setTimeout(() => activeModalRow.find('.sb-qty').focus().select(), 100);
        }

        // When user selects a batch from modal button or row
        $(document).on('click', '.btn-apply-batch', function (e) {
            e.stopPropagation();
            let $tr = $(this).closest('tr');
            if ($tr.hasClass('batch-disabled')) return false;
            let exp = $(this).data('exp') || $tr.data('exp') || '';
            let sell = $(this).data('sell') || $tr.data('sell') || '';
            let mrp = $(this).data('mrp') || $tr.data('mrp') || '';
            let batch = $(this).data('batch') || $tr.data('batch') || '';
            let batchQty = $(this).data('qty') !== undefined ? $(this).data('qty') : $tr.data('qty');
            applyBatchToRow(exp, sell, mrp, batch, batchQty);
        });

        $(document).on('click', '.batch-select-row', function () {
            if ($(this).hasClass('batch-disabled')) return false;
            let exp = $(this).data('exp') || '';
            let sell = $(this).data('sell') || '';
            let mrp = $(this).data('mrp') || '';
            let batch = $(this).data('batch') || '';
            let batchQty = $(this).data('qty');
            applyBatchToRow(exp, sell, mrp, batch, batchQty);
        });

        // Click on batch button or expiry field in row to re-open modal
        async function openBatchModalForRow($row) {
            let batches = $row.data('batches') || [];
            let item = $row.data('item-data') || {};
            let itemId = $row.find('.sb-item-select').val();

            if ((!batches || batches.length === 0) && itemId) {
                let branchId = $('[name="branch_id"]').val() || localStorage.getItem('urbanpos_active_branch_id') || 1;
                let billId = '{{ $bill->id ?? "" }}';
                let billParam = billId ? `&sales_bill_id=${billId}` : '';
                try {
                    let resp = await fetch(`{{ route('sales.sales-bills.lookup-item') }}?item_id=${itemId}&branch_id=${branchId}${billParam}`);
                    let data = await resp.json();
                    if (data && data.found) {
                        batches = data.batches || [];
                        item = data.item || item;
                        $row.data('batches', batches);
                        $row.data('item-data', item);
                    }
                } catch (e) {
                    console.warn('Failed to fetch batches on demand:', e);
                }
            }

            if (batches && batches.length > 0) {
                showBatchModal($row, item, batches);
            } else {
                toastr.info('No alternative batches available for this item.');
            }
        }

        $(document).on('click', '.sb-btn-choose-batch, .sb-batch-btn-wrap', function (e) {
            e.preventDefault();
            e.stopPropagation();
            let $row = $(this).closest('tr');
            openBatchModalForRow($row);
        });

        $(document).on('dblclick', '.sb-exp-date', function (e) {
            let $row = $(this).closest('tr');
            openBatchModalForRow($row);
        });

        let isSyncing = false;

        // Main Item Lookup Function
        function processItemLookup(query, $row, itemId, isInitial = false, isDirectLookup = false) {
            let branchId = $('[name="branch_id"]').val() || localStorage.getItem('urbanpos_active_branch_id') || 1;
            let $select = $row.find('.sb-item-select');
            let $desc = $row.find('.sb-item-desc');
            let $code = $row.find('.sb-item-code');
            let $exp = $row.find('.sb-exp-date');
            let $sell = $row.find('.sb-sell-price');
            let $mrp = $row.find('.sb-mrp');
            let $gst = $row.find('.sb-gst-percent');
            let $batchWrap = $row.find('.sb-batch-btn-wrap');

            let billId = '{{ $bill->id ?? ($salesBill->id ?? "") }}';
            let params = { branch_id: branchId };
            if (billId) {
                params.sales_bill_id = billId;
            }
            if (itemId) {
                params.item_id = itemId;
            } else if (query) {
                if (window.PosScanGuard) {
                    let scanCheck = window.PosScanGuard.filterScan(query);
                    if (!scanCheck.allowed) {
                        return; // Ignore duplicate hardware bounce
                    }
                }
                params.query = query;
                if (isDirectLookup) {
                    params.exact_match_only = 1;
                }
            } else {
                return;
            }

            $.getJSON('{{ route("sales.sales-bills.lookup-item") }}', params, function (res) {
                if (res && res.found && res.item) {
                    let item = res.item;
                    let batches = res.batches || [];

                    $row.data('item-data', item);
                    $row.data('batches', batches);
                    $row.data('last-processed-code', query || item.item_code || item.ean_upc_code || '');

                    isSyncing = true;
                    // Sync Code: display item_code if available, otherwise ean
                    $code.val(item.item_code || item.ean_upc_code || query || '');
                    $code.removeClass('is-invalid border-danger');
                    sbClearCodeError($row);

                    // Sync description display & hidden item id
                    $desc.val(item.name + (item.item_code ? ' [' + item.item_code + ']' : ''));
                    $select.val(item.id);
                    let sbPack = Math.max(1, parseInt(item.units_per_box || 1, 10));
                    $row.find('.sb-box-btn').attr('data-pack', sbPack).html('<i class="fas fa-box"></i> Box' + (sbPack > 1 ? ' ×' + sbPack : ''));
                    isSyncing = false;

                    // Display Other Branches' Available Stock badges
                    let otherStocks = item.other_stocks || res.other_stocks || [];
                    let $otherBox = $row.find('.sb-item-other-stocks');
                    if ($otherBox.length) {
                        if (Array.isArray(otherStocks) && otherStocks.length > 0) {
                            let badgesHtml = otherStocks.map(function(st) {
                                let sQty = parseFloat(st.stock || 0);
                                let bClass = sQty > 0 ? 'badge-info text-white' : 'badge-light text-muted border';
                                return `<span class="badge ${bClass} mr-1 px-1 py-0 shadow-xs" title="Stock at ${st.branch_name}">
                                    <i class="fas fa-store mr-1"></i>${st.branch_name}: <strong>${sQty}</strong>
                                </span>`;
                            }).join('');
                            let curBranchStock = item.stock ? parseFloat(item.stock) : 0;
                            if (curBranchStock <= 0) {
                                badgesHtml = `<span class="badge badge-danger text-white mr-1 px-1 py-0 shadow-xs"><i class="fas fa-exclamation-circle mr-1"></i>0 in this branch</span> ` + badgesHtml;
                            }
                            $otherBox.html(badgesHtml).removeClass('d-none');
                        } else {
                            $otherBox.empty().addClass('d-none');
                        }
                    }

                    // Store Product Stock for validation
                    let stockNum = item.stock ? parseFloat(item.stock) : 0;
                    $row.attr('data-stock', stockNum);
                    $row.find('.sb-item-stock-val').val(stockNum);
                    if (item.allow_negative_stock !== undefined) {
                        $row.attr('data-allow-negative-stock', item.allow_negative_stock ? '1' : '0');
                        $row.data('allow-negative-stock', item.allow_negative_stock ? 1 : 0);
                    }

                    // Set Sell Price, MRP, GST %
                    if (!isInitial) {
                        let prevLoadedId = String($row.attr('data-loaded-item-id') || '');
                        let itemChanged = prevLoadedId !== String(item.id);
                        $row.attr('data-loaded-item-id', String(item.id));
                        if (item.sell_price > 0 && (itemChanged || !$sell.val() || parseFloat($sell.val()) === 0)) {
                            $sell.val(parseFloat(item.sell_price).toFixed(2));
                        }
                        if (itemChanged || !$mrp.val() || parseFloat($mrp.val()) === 0) {
                            $mrp.val(parseFloat(item.mrp || 0).toFixed(2));
                        }
                    } else {
                        $row.attr('data-loaded-item-id', String(item.id));
                    }
                    if (item.gst_percent !== undefined && item.gst_percent !== null) {
                        $gst.val(formatDigits(item.gst_percent));
                    }
                    // Do not auto-set default qty to 1; keep blank as requested so user enters exact quantity
                    if (!$row.find('.sb-qty').val()) {
                        $row.find('.sb-qty').val('');
                    }

                    // Auto-fill expiry date only for newly scanned/chosen items (not during initial edit load)
                    if (!isInitial) {
                        let bestExp = '';
                        if (batches.length > 0 && batches[0].exp_date) {
                            bestExp = batches[0].exp_date.toString().substring(0, 10);
                        } else if (item.exp_date) {
                            bestExp = item.exp_date.toString().substring(0, 10);
                        }
                        if (bestExp) {
                            $exp.val(bestExp).attr('data-original-exp', bestExp).data('original-exp', bestExp);
                        }
                    }

                    if (!isInitial || !$row.find('.sb-item-batch-no').val()) {
                        if (batches.length >= 1) {
                            let singleBatch = batches[0];
                            $row.find('.sb-item-batch-no').val(singleBatch && singleBatch.batch_no ? singleBatch.batch_no : '');
                            if (singleBatch && singleBatch.qty !== undefined && singleBatch.qty !== null) {
                                let bQty = parseFloat(singleBatch.qty) || 0;
                                $row.find('.sb-item-batch-stock').val(bQty);
                                $row.data('batch-stock', bQty).attr('data-batch-stock', bQty);
                            }
                        } else {
                            $row.find('.sb-item-batch-no').val('');
                            let bQty = parseFloat(item.stock) || 0;
                            $row.find('.sb-item-batch-stock').val(bQty);
                            $row.data('batch-stock', bQty).attr('data-batch-stock', bQty);
                        }
                    } else {
                        // For existing line on edit, preserve current batch & ensure batch_stock incorporates live stock
                        let existingBatchNo = ($row.find('.sb-item-batch-no').val() || '').trim();
                        let matched = batches.find(b => (b.raw_batch_no || b.batch_no || '').trim().toLowerCase() === existingBatchNo.toLowerCase());
                        if (matched && matched.qty !== undefined && matched.qty !== null) {
                            let mQty = parseFloat(matched.qty) || 0;
                            let curBStock = parseFloat($row.find('.sb-item-batch-stock').val()) || 0;
                            let finalStock = Math.max(curBStock, mQty);
                            $row.find('.sb-item-batch-stock').val(finalStock);
                            $row.data('batch-stock', finalStock).attr('data-batch-stock', finalStock);
                        }
                    }

                    if (batches.length === 1) {
                        let singleBatch = batches[0];
                        if (!isInitial) {
                            if (singleBatch && singleBatch.sell_price > 0) {
                                $sell.val(parseFloat(singleBatch.sell_price).toFixed(2));
                            }
                            if (singleBatch && singleBatch.mrp > 0) {
                                $mrp.val(parseFloat(singleBatch.mrp).toFixed(2));
                            }
                        }
                        $batchWrap.addClass('d-none');
                        calculateRow($row, 'base');
                        if (!isInitial) {
                            saveBillDraft();
                            setTimeout(() => $row.find('.sb-qty').focus().select(), 60);
                        }
                    } else if (batches.length > 1) {
                        // Multiple batches exist: show button so user can change if needed
                        $batchWrap.removeClass('d-none');
                        calculateRow($row, 'base');
                        if (!isInitial) {
                            saveBillDraft();
                            showBatchModal($row, item, batches);
                        }
                    } else {
                        $batchWrap.addClass('d-none');
                        calculateRow($row, 'base');
                        if (!isInitial) {
                            saveBillDraft();
                            setTimeout(() => $row.find('.sb-qty').focus().select(), 60);
                        }
                    }

                    calculateRow($row, 'base');
                } else {
                    $row.data('last-processed-code', null);
                    $code.addClass('is-invalid border-danger');
                    $select.val('');
                    $desc.val('');
                    $row.find('.sb-item-other-stocks').empty().addClass('d-none');
                    $row.find('.sb-item-stock-val').val(0);
                    $row.attr('data-stock', 0);

                    // Inline error next to the field (no toast, no blocking alert()) - keyboard flow is never interrupted.
                    sbShowCodeError($row, "Product not found for this Item Code/Barcode.");
                    setTimeout(() => {
                        $code.focus().select();
                    }, 50);
                }
            });
        }

        // Inline (next-to-field) error for the Code / Barcode input.
        function sbShowCodeError($row, msg) {
            let $code = $row.find('.sb-item-code');
            $code.addClass('is-invalid border-danger').attr('aria-invalid', 'true');
            let $err = $row.find('.sb-code-error-msg');
            if (!$err.length) {
                $err = $('<div class="sb-code-error-msg invalid-feedback d-block text-danger font-weight-bold" role="alert"></div>');
                $code.after($err);
            }
            $err.text(msg).show();
        }
        function sbClearCodeError($row) {
            $row.find('.sb-item-code').removeClass('is-invalid border-danger').removeAttr('aria-invalid');
            $row.find('.sb-code-error-msg').remove();
        }
        // Editing the code clears the previous error straight away.
        $(document).on('input', '.sb-item-code', function () {
            sbClearCodeError($(this).closest('tr'));
        });

        // 1. Enter Code / Barcode in row on change
        $(document).on('change', '.sb-item-code', function (e) {
            if (isSyncing) return;
            let $input = $(this);
            let query = $.trim($input.val());
            if (!query) return;

            let $row = $input.closest('tr');
            if ($row.data('last-processed-code') === query) return;

            // Barcode Gun Rapid Double-Scan Filter (< 400ms hardware bounce guard)
            if (window.PosScanGuard) {
                let scanCheck = window.PosScanGuard.filterScan(query);
                if (!scanCheck.allowed) {
                    return; // Ignore duplicate bounce
                }
            }

            processItemLookup(query, $row, null, false, true);
        });

        // 2. Select Item from Description Select2
        $(document).on('change', '.sb-item-select', function () {
            if (isSyncing) return;
            let $select = $(this);
            let itemId = $select.val();
            let $row = $select.closest('tr');

            if (!itemId) {
                $row.find('.sb-item-code').val('');
                $row.find('.sb-item-stock').val('');
                $row.find('.sb-exp-date').val('').removeAttr('data-original-exp').removeData('original-exp');
                $row.find('.sb-batch-btn-wrap').addClass('d-none');
                return;
            }

            processItemLookup(null, $row, itemId);
        });

        // Safeguards to prevent Expiry Date from ever disappearing or getting wiped out on click/keydown/blur
        $(document).on('focus', '.sb-exp-date[readonly]', function () {
            $(this).blur();
        });

        $(document).on('keydown', '.sb-exp-date', function (e) {
            if ($(this).prop('readonly') || $(this).attr('readonly') || e.which === 8 || e.which === 46) {
                e.preventDefault();
                return false;
            }
        });

        $(document).on('input change blur', '.sb-exp-date', function () {
            let $el = $(this);
            let orig = $el.attr('data-original-exp') || $el.data('original-exp');
            if (!$el.val() && orig) {
                $el.val(orig);
            }
        });

        // 3. Real-time Calculation Listeners
        $(document).on('input', '.sb-qty, .sb-sell-price, .sb-mrp', function () {
            calculateRow($(this).closest('tr'), 'base');
        });

        $(document).on('input', '.sb-disc-percent', function () {
            calculateRow($(this).closest('tr'), 'percent');
        });

        $(document).on('input', '.sb-disc-amount', function () {
            calculateRow($(this).closest('tr'), 'amount');
        });

        $(document).on('input change blur', '.sb-gst-percent', function () {
            calculateRow($(this).closest('tr'), 'other');
        });

        $(document).on('input change', 'input[name="round_off"], input[name="total_extra_cess"], input[name="gst_calamity_cess"]', function () {
            calculateTotals();
        });

        function canAddSbRow() {
            let $lastRow = $('#sb-items-body tr:last');
            if ($lastRow.length) {
                let itemId = $lastRow.find('.sb-item-select').val();
                let qtyVal = parseFloat($lastRow.find('.sb-qty').val()) || 0;

                if (!itemId) {
                    let msg = 'Please select an item in the current row first.';
                    if (window.toastr) toastr.warning(msg, 'Incomplete Row');
                    else alert(msg);
                    $lastRow.find('.sb-item-code').focus();
                    return false;
                }

                if (qtyVal <= 0) {
                    let msg = 'Please enter a valid quantity for the item first.';
                    if (window.toastr) toastr.warning(msg, 'Quantity Required');
                    else alert(msg);
                    $lastRow.find('.sb-qty').focus().select();
                    return false;
                }

                if (!validateSbQty($lastRow.find('.sb-qty'))) {
                    let msg = $lastRow.find('.sb-qty-error-msg').text() || 'Please resolve the quantity validation for the current row first.';
                    if (window.toastr) toastr.warning(msg, 'Stock Exceeded');
                    else alert(msg);
                    $lastRow.find('.sb-qty').focus().select();
                    return false;
                }
            }
            return true;
        }

        // 4. Add Row (also triggered by F3)
        $('#sb-add-row').on('click', function () {
            let $lastRow = $('#sb-items-body tr:last');
            if ($lastRow.length && !$lastRow.find('.sb-item-select').val()) {
                if ($lastRow.find('.sb-item-code').is(':visible')) {
                    $lastRow.find('.sb-item-code').focus();
                } else {
                    openItemSearchModal($lastRow.find('.sb-item-code'));
                }
                return false;
            }
            let html = $('#sb-row-template').html().replaceAll('__INDEX__', rowIndex);
            let $tbody = $('#sb-items-body');
            let $newRow = $(html);

            $tbody.append($newRow);
            $newRow.find('input').attr('autocomplete', 'off');
            rowIndex++;
            updateRowNumbers();
            calculateTotals();
            if ($newRow.find('.sb-item-code').is(':visible')) {
                $newRow.find('.sb-item-code').focus();
            } else {
                $newRow.find('.sb-item-desc').focus();
                openItemSearchModal($newRow.find('.sb-item-code'));
            }
        });

        // Item Search helper (F2) — focus the last empty code field or add a new row
        function triggerSalesBillItemSearch() {
            let $lastEmptyCode = null;
            $('#sb-items-body tr').each(function () {
                let $code = $(this).find('.sb-item-code');
                if (!$(this).find('.sb-item-select').val() && $code.length) {
                    $lastEmptyCode = $code;
                }
            });
            if ($lastEmptyCode && $lastEmptyCode.length) {
                $lastEmptyCode.focus();
                openItemSearchModal($lastEmptyCode);
            } else {
                if (!canAddSbRow()) return false;
                // Add a new row then open search
                $('#sb-add-row').trigger('click');
                setTimeout(function() {
                    let $code = $('#sb-items-body tr:last').find('.sb-item-code');
                    if ($code.length) openItemSearchModal($code);
                }, 80);
            }
        }
        window.triggerSalesBillItemSearch = triggerSalesBillItemSearch;

        // Item Search F2 button click
        $(document).on('click', '#sb-add-row-f2, #sb-btn-f2-search', function (e) {
            e.preventDefault();
            triggerSalesBillItemSearch();
        });

        // Add Row F3 button click
        $(document).on('click', '#sb-btn-f3-add', function (e) {
            e.preventDefault();
            $('#sb-add-row').trigger('click');
        });

        // F6 Tender button click
        $(document).on('click', '#sb-btn-f6-tender', function (e) {
            e.preventDefault();
            let tenderOpen = $('#sb-tender-modal').is(':visible') || $('#sb-tender-modal').hasClass('show');
            if (tenderOpen) {
                $('#tender-save-btn').trigger('click');
            } else {
                openSalesBillTender();
            }
        });

        // Bill Discount input — recalculate totals
        $(document).on('input change', 'input[name="bill_discount"]', function () {
            calculateTotals();
        });

        // Global F-key handler: F2 = Search Item, F3 = Add Row, F6 = Open/Save Tender
        $(document).on('keydown', function (e) {
            let tenderOpen = $('#sb-tender-modal').is(':visible') || $('#sb-tender-modal').hasClass('show');
            let anyModalOpen = $('.modal.show').length > 0 && !tenderOpen;
            if (anyModalOpen) return;
            if ($(e.target).is('input[type="text"], input[type="number"], input[type="datetime-local"], input[type="time"], textarea, select, .select2-search__field')) {
                // Allow F-keys even in inputs
                if (e.key !== 'F2' && e.key !== 'F3' && e.key !== 'F6') return;
            }

            if (e.key === 'F2') {
                e.preventDefault();
                triggerSalesBillItemSearch();
                return false;
            }

            if (e.key === 'F3') {
                e.preventDefault();
                $('#sb-add-row').trigger('click');
                return false;
            }

            if (e.key === 'F6') {
                e.preventDefault();
                if (tenderOpen) {
                    // F6 in tender modal = save
                    $('#tender-save-btn').trigger('click');
                } else {
                    // F6 outside tender = open tender
                    openSalesBillTender();
                }
                return false;
            }
        });

        // Strict stock validation for sales bill quantity
        function validateSbQty($qtyInput) {
            let $row = $qtyInput.closest('tr');
            let itemId = $row.find('.sb-item-select').val();
            if (!itemId) return true;

            // Trigger calculateRow to do the comprehensive multi-row batch & stock check
            calculateRow($row, 'base');

            let qty = parseFloat($qtyInput.val()) || 0;
            if (qty <= 0) {
                let errMsg = 'Quantity must be greater than 0.';
                $qtyInput.addClass('border-danger text-danger is-invalid').attr('title', errMsg);
                $row.find('.sb-qty-error-msg').text(errMsg).show();
                updateSaveButtonState();
                return false;
            }

            if ($qtyInput.hasClass('is-invalid') || $row.find('.sb-qty-error-msg').is(':visible')) {
                updateSaveButtonState();
                return false;
            }

            $qtyInput.removeClass('border-danger text-danger is-invalid').attr('title', '');
            $row.find('.sb-qty-error-msg').text('').hide();
            updateSaveButtonState();
            return true;
        }

        // Fast POS keyboard flow: Qty -> Disc % -> Disc Amt -> next row (if exists)
        $(document).on('keydown', '.sb-qty', function (e) {
            if (e.key === '.' || e.key === ',' || e.key === 'Decimal') {
                e.preventDefault();
                return false;
            }
            if ((e.key === 'Tab' && !e.shiftKey) || e.key === 'Enter') {
                if (!validateSbQty($(this))) {
                    e.preventDefault();
                    e.stopPropagation();
                    e.stopImmediatePropagation();
                    $(this).focus();
                    return false;
                }
                if (e.key === 'Enter') {
                    e.preventDefault();
                    $(this).closest('tr').find('.sb-disc-percent').focus().select();
                }
            }
        });

        $(document).on('input keyup change', '.sb-qty', function () {
            let val = $(this).val();
            let clean = val.replace(/[^\d]/g, '');
            if (clean !== val) {
                $(this).val(clean);
            }
            validateSbQty($(this));
        });

        $(document).off('keydown', '.sb-sell-price').on('keydown', '.sb-sell-price', function (e) {
            if ((e.key === 'Tab' && !e.shiftKey) || e.key === 'Enter') {
                e.preventDefault();
                let $nextRow = $(this).closest('tr').next('tr');
                if ($nextRow.length) {
                    $nextRow.find('.sb-item-code').focus();
                } else {
                    $('#sb-add-row').trigger('click');
                }
            }
        });

        $(document).on('keydown', '.sb-disc-percent', function (e) {
            if (e.key === 'Enter') {
                e.preventDefault();
                $(this).closest('tr').find('.sb-disc-amount').focus().select();
            }
        });

        $(document).off('keydown', '.sb-disc-amount').on('keydown', '.sb-disc-amount', function (e) {
            if ((e.key === 'Tab' && !e.shiftKey) || e.key === 'Enter') {
                let $nextRow = $(this).closest('tr').next('tr');
                if ($nextRow.length) {
                    e.preventDefault();
                    $nextRow.find('.sb-item-code').focus();
                } else {
                    e.preventDefault();
                    $('#sb-add-row').trigger('click');
                }
            }
        });

        // Auto-scroll items container when focused field moves out of visible view (keyboard navigation)
        $('#sb-items-table').on('focus', 'input, select, button', function () {
            const el = this;
            const container = el.closest('.sb-items-scroll-container');
            if (!container) return;
            const elRect = el.getBoundingClientRect();
            const containerRect = container.getBoundingClientRect();
            const thead = container.querySelector('thead');
            const headerHeight = thead ? thead.offsetHeight : 38;

            if (elRect.bottom > containerRect.bottom) {
                container.scrollTop += (elRect.bottom - containerRect.bottom) + 8;
            } else if (elRect.top < containerRect.top + headerHeight) {
                container.scrollTop -= (containerRect.top + headerHeight - elRect.top) + 6;
            }
        });

        // 4.5. Split Row (for different discount or B2G1 free line)
        $('#sb-items-body').on('click', '.sb-split-row', function () {
            let $row = $(this).closest('tr');
            let itemId = $row.find('.sb-item-select').val();
            if (!itemId) return;

            let currentQty = parseFloat($row.find('.sb-qty').val()) || 0;
            let stock = parseFloat($row.attr('data-stock') || $row.find('.sb-item-stock-val').val()) || null;
            let allowNeg = $row.attr('data-allow-negative-stock') === '1';

            let totalUsed = 0;
            $('#sb-items-body tr').each(function () {
                if ($(this).find('.sb-item-select').val() == itemId) {
                    totalUsed += parseFloat($(this).find('.sb-qty').val()) || 0;
                }
            });

            if (currentQty > 1) {
                $row.find('.sb-qty').val(currentQty - 1);
                calculateRow($row, 'base');
            } else {
                if (!allowNeg && stock !== null && (totalUsed + 1) > (stock + 0.0001)) {
                    if (typeof toastr !== 'undefined') {
                        toastr.error('Cannot add new line: Insufficient stock (' + stock + ' available).');
                    } else {
                        alert('Cannot add new line: Insufficient stock (' + stock + ' available).');
                    }
                    return;
                }
            }

            let html = $('#sb-row-template').html().replaceAll('__INDEX__', rowIndex);
            let $newRow = $(html);
            $newRow.find('input').attr('autocomplete', 'off');
            rowIndex++;

            $newRow.find('.sb-item-code').val($row.find('.sb-item-code').val());
            $newRow.find('.sb-item-desc').val($row.find('.sb-item-desc').val());
            $newRow.find('.sb-item-select').val(itemId);
            $newRow.find('.sb-item-stock-val').val($row.find('.sb-item-stock-val').val());
            $newRow.attr('data-stock', $row.attr('data-stock'));
            $newRow.attr('data-batch-stock', $row.attr('data-batch-stock'));
            $newRow.attr('data-allow-negative-stock', $row.attr('data-allow-negative-stock'));
            $newRow.find('.sb-item-batch-no').val($row.find('.sb-item-batch-no').val());
            $newRow.find('.sb-item-batch-stock').val($row.find('.sb-item-batch-stock').val());
            $newRow.find('.sb-exp-date').val($row.find('.sb-exp-date').val());
            $newRow.find('.sb-sell-price').val($row.find('.sb-sell-price').val());
            $newRow.find('.sb-mrp').val($row.find('.sb-mrp').val());
            $newRow.find('.sb-gst-percent').val($row.find('.sb-gst-percent').val());

            $newRow.find('.sb-qty').val(1);
            $newRow.find('.sb-disc-percent').val('');
            $newRow.find('.sb-disc-amount').val('');

            if ($row.data('batches')) {
                $newRow.data('batches', $row.data('batches'));
                if ($row.data('batches').length > 1) {
                    $newRow.find('.sb-batch-btn-wrap').removeClass('d-none');
                }
            }

            $row.after($newRow);
            updateRowNumbers();
            calculateRow($newRow, 'base');
            calculateTotals();

            if (typeof toastr !== 'undefined') {
                toastr.success('Item split into new row! You can now apply different discount or make it free (B2G1).');
            }
            $newRow.find('.sb-disc-percent').focus().select();
        });

        // 5. Remove Row
        $('#sb-items-body').on('click', '.sb-remove-row', function () {
            let rows = $('#sb-items-body tr');
            if (rows.length <= 1) return;
            $(this).closest('tr').remove();
            updateRowNumbers();
            $('#sb-items-body tr').each(function () {
                calculateRow($(this), 'base');
            });
            calculateTotals();
        });

        // 6. Initial Run on existing rows
        updateRowNumbers();
        $('#sb-items-body tr').each(function () {
            let $r = $(this);
            calculateRow($r, 'initial');
            let itemId = $r.find('.sb-item-select').val();
            if (itemId) {
                processItemLookup(null, $r, itemId, true);
            }
        });
        calculateTotals();

        /* ================================================================
           TENDER / PAYMENT MODAL — intercept form submit
           ================================================================ */
        const TENDER_TYPES = JSON.parse(document.getElementById('tender-types-data').textContent || '[]');
        let tenderBillTotal = 0;

        function recalcTender() {
            let cash = parseFloat($('#tender-cash').val()) || 0;
            let credit = parseFloat($('#tender-credit').val()) || 0;
            let card = parseFloat($('#tender-card').val()) || 0;
            let wallet = parseFloat($('#tender-wallet').val()) || 0;
            let rrn = parseFloat($('#tender-rrn').val()) || 0;

            let tendered = Math.round((cash + credit + card + wallet + rrn) * 100) / 100;
            let balance = Math.round((tendered - tenderBillTotal) * 100) / 100;

            $('#tender-tendered-display').text(tendered.toFixed(2));

            if (balance >= 0) {
                $('#tender-balance-display').text(balance.toFixed(2));
                $('#tender-outstanding-display').text('0.00');
            } else {
                $('#tender-balance-display').text('0.00');
                $('#tender-outstanding-display').text(Math.abs(balance).toFixed(2));
            }
            $('#tender-error').addClass('d-none').text('');
        }

        // Synchronize Wallet amounts on left and right columns
        $(document).on('input', '#tender-wallet', function () {
            $('#tender-wallet-side').val($(this).val());
            recalcTender();
        });
        $(document).on('input', '#tender-wallet-side', function () {
            $('#tender-wallet').val($(this).val());
            recalcTender();
        });

        $(document).on('input', '#tender-cash, #tender-credit, #tender-card, #tender-rrn', function () {
            recalcTender();
        });

        // Guard adding items or focusing code if header is invalid (Task 11)
        // Customer is optional during item entry - can be added before or after items
        // (No blocking gate here — customer is validated at submit time only)


        $(document).on('change', '#customer_id, [name="branch_id"]', function () {
            validateSbHeader(false, false);
            updateSaveButtonState();
        });

        $(document).on('change blur', 'input[name="bill_date"]', function () {
            validateSbHeader(false, false);
            updateSaveButtonState();
        });

        // Open Tender Modal (Validates Header & Line Items first)
        function openSalesBillTender() {
            // 1. Validate Header First (Task 11)
            if (!validateSbHeader(true, true)) {
                updateSaveButtonState();
                return false;
            }

            // Hide any item or batch modal currently open
            $('#sb-item-search-modal, #sb-batch-modal').modal('hide');

            // Prune empty rows (where no item is selected) if multiple rows exist
            pruneEmptyRows();

            // 2. Validate All Line Items (Task 11)
            let valResult = validateStockErrors();
            if (valResult.validItemCount === 0) {
                let msg = 'Please select at least one item and enter a valid quantity.';
                if (window.toastr) toastr.warning(msg, 'No Items Added');
                else alert(msg);
                updateSaveButtonState();
                return false;
            }

            if (valResult.hasError) {
                let msg = 'Cannot proceed: ' + valResult.errorMsg;
                if (window.toastr) toastr.error(msg, 'Stock / Validation Error');
                else alert(msg);
                if (valResult.errorEl && valResult.errorEl.length) {
                    valResult.errorEl.focus();
                    if (valResult.errorEl[0].select) valResult.errorEl[0].select();
                }
                updateSaveButtonState();
                return false;
            }

            // Read current bill total from display
            tenderBillTotal = parseFloat($('#display-sb-final-total').text()) || 0;
            $('#tender-total-display').text(tenderBillTotal.toFixed(2));
            $('#tender-advance-display').text('0.00');
            $('#tender-loyalty-display').text(tenderBillTotal.toFixed(2));

            @if(isset($bill) && $bill->payments && $bill->payments->count())
                let existingBillPayments = @json($bill->payments);
                let hasPreFilled = false;
                $('#tender-cash, #tender-credit, #tender-card, #tender-wallet, #tender-wallet-side, #tender-rrn, #tender-card-no, #tender-wallet-refno').val('');
                existingBillPayments.forEach(function(bp) {
                    let amt = parseFloat(bp.amount) || 0;
                    if (amt <= 0) return;
                    let typeName = (bp.tender_type ? (bp.tender_type.type || bp.tender_type.name) : '').toLowerCase();
                    if (typeName === 'cash') {
                        $('#tender-cash').val(amt.toFixed(2));
                        hasPreFilled = true;
                    } else if (typeName === 'credit') {
                        $('#tender-credit').val(amt.toFixed(2));
                        hasPreFilled = true;
                    } else if (typeName === 'card') {
                        $('#tender-card').val(amt.toFixed(2));
                        hasPreFilled = true;
                    } else if (typeName === 'wallet') {
                        $('#tender-wallet, #tender-wallet-side').val(amt.toFixed(2));
                        hasPreFilled = true;
                    } else if (typeName === 'finance' || typeName === 'rrn') {
                        $('#tender-rrn').val(amt.toFixed(2));
                        hasPreFilled = true;
                    }
                });
                if (!hasPreFilled) {
                    $('#tender-cash').val(tenderBillTotal.toFixed(2));
                }
            @else
                let curPaymentType = ($('#payment_type').val() || '').toLowerCase();
                let initialMode = 'cash';
                if (curPaymentType === 'upi' || curPaymentType === 'wallet') {
                    initialMode = 'upi';
                } else if (curPaymentType === 'card') {
                    initialMode = 'card';
                } else if (curPaymentType === 'credit') {
                    initialMode = 'credit';
                }
                selectTenderMode(initialMode);
            @endif
            $('#tender-error').addClass('d-none').text('');

            recalcTender();

            $('#sb-tender-modal').modal('show');
            $('#sb-tender-modal').one('shown.bs.modal', function () {
                let curPaymentType = ($('#payment_type').val() || '').toLowerCase();
                if (curPaymentType === 'upi' || curPaymentType === 'wallet') {
                    $('#tender-wallet').focus().select();
                } else if (curPaymentType === 'card') {
                    $('#tender-card').focus().select();
                } else if (curPaymentType === 'credit') {
                    $('#tender-credit').focus().select();
                } else {
                    $('#tender-cash').focus().select();
                }
            });
            return true;
        }
        window.openSalesBillTender = openSalesBillTender;
        window.openSalesBillTenderModal = openSalesBillTender;

        // Open tender modal when Save button or F6 clicked
        $(document).on('click', 'button[type="submit"], #sb-main-save-btn', function (e) {
            // Do not intercept buttons inside tender modal itself
            if ($(this).closest('#sb-tender-modal').length) return;
            e.preventDefault();
            openSalesBillTender();
            return false;
        });

        function selectTenderMode(mode) {
            $('.tender-mode-pill').removeClass('btn-primary text-white').addClass('btn-outline-primary');
            $(`.tender-mode-pill[data-mode="${mode}"]`).removeClass('btn-outline-primary').addClass('btn-primary text-white');

            $('#tender-cash').val('');
            $('#tender-credit').val('');
            $('#tender-card').val('');
            $('#tender-wallet').val('');
            $('#tender-rrn').val('');

            let billTotalStr = tenderBillTotal.toFixed(2);

            if (mode === 'cash') {
                $('#tender-cash').val(billTotalStr).focus().select();
            } else if (mode === 'card') {
                $('#tender-card').val(billTotalStr).focus().select();
            } else if (mode === 'credit') {
                $('#tender-credit').val(billTotalStr).focus().select();
            } else if (mode === 'upi') {
                $('#tender-wallet').val(billTotalStr).focus().select();
            } else if (mode === 'rrn') {
                $('#tender-rrn').val(billTotalStr).focus().select();
            }
            recalcTender();
        }
        window.selectTenderMode = selectTenderMode;

        $(document).on('click', '.tender-mode-pill', function () {
            selectTenderMode($(this).data('mode'));
        });

        // Tender Modal Hotkeys: Cash (Alt+C), UPI (Alt+U), Card (Alt+D), Credit (Alt+E), Save (Alt+S)
        $(document).on('keydown', function (e) {
            let $tenderModal = $('#sb-tender-modal');
            if (!$tenderModal.is(':visible') && !$tenderModal.hasClass('show')) return;

            let key = (e.key || '').toUpperCase();
            let code = (e.code || '').toUpperCase();

            if (e.altKey) {
                if (key === 'C' || code === 'KEYC') {
                    e.preventDefault();
                    e.stopPropagation();
                    e.stopImmediatePropagation();
                    selectTenderMode('cash');
                    return false;
                } else if (key === 'U' || code === 'KEYU') {
                    e.preventDefault();
                    e.stopPropagation();
                    e.stopImmediatePropagation();
                    selectTenderMode('upi');
                    return false;
                } else if (key === 'D' || code === 'KEYD') {
                    e.preventDefault();
                    e.stopPropagation();
                    e.stopImmediatePropagation();
                    selectTenderMode('card');
                    return false;
                } else if (key === 'E' || code === 'KEYE') {
                    e.preventDefault();
                    e.stopPropagation();
                    e.stopImmediatePropagation();
                    selectTenderMode('credit');
                    return false;
                } else if (key === 'S' || code === 'KEYS') {
                    e.preventDefault();
                    e.stopPropagation();
                    e.stopImmediatePropagation();
                    $('#tender-save-btn').trigger('click');
                    return false;
                }
            }

            if (e.key === 'Enter' || e.key === 'F6') {
                e.preventDefault();
                e.stopPropagation();
                $('#tender-save-btn').trigger('click');
                return false;
            }
        });

        // Save / Tender Buttons Handler (Task 5)
        $(document).on('click', '#tender-save-btn, #tender-whatsapp-btn, #tender-print-btn, #tender-ok-btn', function () {
            let actionType = $(this).data('action') || 'save';
            $('#tender-error').addClass('d-none');

            let cash = parseFloat($('#tender-cash').val()) || 0;
            let credit = parseFloat($('#tender-credit').val()) || 0;
            let card = parseFloat($('#tender-card').val()) || 0;
            let wallet = parseFloat($('#tender-wallet').val()) || 0;
            let rrn = parseFloat($('#tender-rrn').val()) || 0;

            let tendered = Math.round((cash + credit + card + wallet + rrn) * 100) / 100;
            if (tendered <= 0 && tenderBillTotal > 0) {
                $('#tender-error').removeClass('d-none').text('Please enter payment amount.');
                return;
            }

            // Match payment modes to TenderType
            let cashType = TENDER_TYPES.find(t => t.type === 'Cash' || t.name.toLowerCase() === 'cash') || TENDER_TYPES[0];
            let creditType = TENDER_TYPES.find(t => t.type === 'Credit' || t.name.toLowerCase() === 'credit') || cashType;
            let cardType = TENDER_TYPES.find(t => t.type === 'Card' || t.name.toLowerCase() === 'card') || cashType;
            let upiType = TENDER_TYPES.find(t => t.name.toLowerCase() === 'upi') || TENDER_TYPES.find(t => t.type === 'Wallet' || t.name.toLowerCase() === 'wallet') || cashType;
            let walletType = TENDER_TYPES.find(t => t.name.toLowerCase() === 'wallet') || upiType;
            let rrnType = TENDER_TYPES.find(t => t.name.toLowerCase() === 'rrn' || t.type === 'Finance') || walletType;

            let selectedWalletTypeName = $('#tender-wallet-type').val();
            let walletValueId = null;
            if (walletType && walletType.values && walletType.values.length) {
                let matchedVal = walletType.values.find(v => v.name.toUpperCase() === selectedWalletTypeName.toUpperCase());
                if (matchedVal) walletValueId = matchedVal.id;
            }

            let otherPayments = Math.round((credit + card + wallet + rrn) * 100) / 100;
            if (otherPayments > tenderBillTotal) {
                $('#tender-error').removeClass('d-none').text('Payment amount (₹' + otherPayments.toFixed(2) + ') cannot exceed bill total (₹' + tenderBillTotal.toFixed(2) + ').');
                return;
            }

            let payments = [];

            // If tendered < total (unpaid balance), assign remaining to credit
            let outstanding = Math.max(0, Math.round((tenderBillTotal - tendered) * 100) / 100);
            if (outstanding > 0) {
                credit += outstanding;
            }

            if (credit > 0) {
                let custOption = $('#customer_id').find('option:selected');
                let custPaymentMode = String(window.SELECTED_CUSTOMER_PAYMENT_MODE || custOption.data('payment-mode') || '').toLowerCase().trim();
                let isCreditAllowed = (window.SELECTED_CUSTOMER_IS_CREDIT_ALLOWED !== false) && !['no credit', 'cash only'].includes(custPaymentMode);
                if (!isCreditAllowed) {
                    let msg = `Credit sale is not allowed for this customer (Payment Mode: ${(window.SELECTED_CUSTOMER_PAYMENT_MODE || 'No Credit').toUpperCase()}).`;
                    if (typeof Swal !== 'undefined') {
                        Swal.fire({
                            icon: 'warning',
                            title: 'Credit Not Allowed',
                            text: msg,
                            confirmButtonColor: '#3085d6'
                        });
                    } else {
                        alert(msg);
                    }
                    return;
                }
            }

            // If cash tendered > bill total, cap cash payment amount at bill total (minus other modes)
            let effectiveCash = cash;
            if (cash + otherPayments > tenderBillTotal) {
                effectiveCash = Math.max(0, Math.round((tenderBillTotal - otherPayments) * 100) / 100);
            }

            if (effectiveCash > 0 && cashType) {
                payments.push({ tender_type_id: cashType.id, amount: effectiveCash });
            }
            if (credit > 0 && creditType) {
                payments.push({ tender_type_id: creditType.id, amount: credit });
            }
            if (card > 0 && cardType) {
                payments.push({ tender_type_id: cardType.id, amount: card });
            }
            if (wallet > 0) {
                let isUpiMode = $('.tender-mode-pill[data-mode="upi"]').hasClass('btn-primary') || ($('#payment_type').val() || '').toLowerCase() === 'upi';
                let chosenTender = isUpiMode ? upiType : walletType;
                payments.push({
                    tender_type_id: chosenTender ? chosenTender.id : walletType.id,
                    tender_type_value_id: walletValueId,
                    amount: wallet
                });
            }
            if (rrn > 0 && rrnType) {
                payments.push({ tender_type_id: rrnType.id, amount: rrn });
            }

            // Fallback if none entered
            if (payments.length === 0 && cashType) {
                payments.push({ tender_type_id: cashType.id, amount: tenderBillTotal });
            }

            // Balance payments sum to exactly match tenderBillTotal
            let paySum = payments.reduce((acc, p) => acc + p.amount, 0);
            paySum = Math.round(paySum * 100) / 100;
            let diff = Math.round((tenderBillTotal - paySum) * 100) / 100;
            if (Math.abs(diff) <= 0.05 && diff !== 0 && payments.length > 0) {
                payments[0].amount = Math.round((payments[0].amount + diff) * 100) / 100;
            }

            // Prune empty item rows from DOM before form submit
            $('#sb-items-body tr').each(function () {
                let $r = $(this);
                let itemId = $r.find('.sb-item-select').val();
                if (!itemId) {
                    $r.remove();
                }
            });

            // Re-index remaining rows so indices are contiguous
            $('#sb-items-body tr').each(function (idx) {
                let $r = $(this);
                $r.find('input[name], select[name]').each(function () {
                    let name = $(this).attr('name');
                    if (name && name.startsWith('items[')) {
                        $(this).attr('name', name.replace(/items\[\d+\]/, `items[${idx}]`));
                    }
                });
            });

            // Inject hidden payment and save_action inputs into form
            let $form = $('#sales-bill-form').length ? $('#sales-bill-form') : $('form[action*="sales-bills"]').first();
            $form.find('input[name^="payments"]').remove();
            $form.find('input[name="save_action"]').remove();

            // Sync final payment_type string on form
            let finalPaymentMode = 'Cash';
            if (wallet > 0 && effectiveCash <= 0 && credit <= 0 && card <= 0 && rrn <= 0) {
                finalPaymentMode = 'UPI';
            } else if (card > 0 && effectiveCash <= 0 && credit <= 0 && wallet <= 0 && rrn <= 0) {
                finalPaymentMode = 'Card';
            } else if (credit > 0 && effectiveCash <= 0 && card <= 0 && wallet <= 0 && rrn <= 0) {
                finalPaymentMode = 'Credit';
            } else if (effectiveCash > 0 && credit <= 0 && card <= 0 && wallet <= 0 && rrn <= 0) {
                finalPaymentMode = 'Cash';
            } else if (payments.length > 1) {
                finalPaymentMode = 'Split';
            }
            $('#payment_type').val(finalPaymentMode).trigger('change');
            $form.find('input[name="payment_type"]').remove();
            $form.append(`<input type="hidden" name="payment_type" value="${finalPaymentMode}">`);

            let curSalesType = $('select[name="sales_type"]').val() || $('input[name="sales_type"]').val() || $('#hidden-sales-type').val() || 'Retail';
            $form.find('input[name="sales_type"]').remove();
            $form.append(`<input type="hidden" name="sales_type" value="${curSalesType}">`);

            let curInvType = $('select[name="invoice_type"]').val() || $('#hidden-invoice-type').val() || 'Retail Invoice';
            $form.find('input[name="invoice_type"]').remove();
            $form.append(`<input type="hidden" name="invoice_type" value="${curInvType}">`);

            payments.forEach(function (p, i) {
                $form.append(`<input type="hidden" name="payments[${i}][tender_type_id]" value="${p.tender_type_id}">`);
                if (p.tender_type_value_id) {
                    $form.append(`<input type="hidden" name="payments[${i}][tender_type_value_id]" value="${p.tender_type_value_id}">`);
                }
                $form.append(`<input type="hidden" name="payments[${i}][amount]" value="${p.amount}">`);
            });

            $form.append(`<input type="hidden" name="save_action" value="${actionType}">`);
            if (actionType === 'whatsapp') {
                $form.append('<input type="hidden" name="send_whatsapp" value="1">');
            }

            // Use native form submit with double-submission lock
            if (window.PosScanGuard) {
                window.PosScanGuard.lockSubmission(this);
            }

            let submitted = false;
            function doSubmit() {
                if (!submitted) {
                    submitted = true;
                    let formEl = $form && $form.length ? $form[0] : document.getElementById('sales-bill-form');
                    if (formEl) {
                        if (typeof HTMLFormElement.prototype.submit === 'function') {
                            HTMLFormElement.prototype.submit.call(formEl);
                        } else {
                            formEl.submit();
                        }
                    }
                }
            }

            $('#sb-tender-modal').one('hidden.bs.modal', function () {
                doSubmit();
            });
            $('#sb-tender-modal').modal('hide');
            setTimeout(doSubmit, 350);
        });

        // Ensure exactly ONE empty row for new item entry (Task 4)
        function ensureSingleEmptySbRow() {
            let $tbody = $('#sb-items-body');
            let $emptyRows = $tbody.find('tr').filter(function () {
                let id = $(this).find('.sb-item-select').val();
                let code = $(this).find('.sb-item-code').val();
                return (!id || id === '') && (!code || $.trim(code) === '');
            });

            if ($emptyRows.length > 1) {
                // Keep only the last empty row, remove duplicate empty rows
                $emptyRows.slice(0, $emptyRows.length - 1).remove();
            } else if ($emptyRows.length === 0) {
                let html = $('#sb-row-template').html().replaceAll('__INDEX__', rowIndex);
                let $newRow = $(html);
                $tbody.append($newRow);
                $newRow.find('input').attr('autocomplete', 'off');
                rowIndex++;
            }
            updateRowNumbers();
            calculateTotals();
        }

        // Form Reset Button Handler: resets entire form including items (Task 3: Global Reset)
        $(document).on('click', '#btn-reset-form, .btn-reset-form', function (e) {
            e.preventDefault();
            if (confirm('Are you sure you want to reset this form? All items and unsaved data will be cleared.')) {
                if (typeof DRAFT_KEY !== 'undefined') {
                    localStorage.removeItem(DRAFT_KEY);
                }
                localStorage.removeItem('urbanpos_sales_bill_draft_v1');
                window.location.reload();
            }
        });

        // Table Reset Button Handler: clears table and keeps exactly 1 empty row (Task 4)
        $(document).on('click', '.btn-reset-table', function (e) {
            e.preventDefault();
            if (confirm('Are you sure you want to clear all items in the table?')) {
                $('#sb-items-body').empty();
                ensureSingleEmptySbRow();
                calculateTotals();
                if (window.toastr) {
                    toastr.info('Table items cleared. Exactly 1 empty row ready for new entry.', 'Table Reset');
                }
            }
        });

        // Ensure 1 empty row on initialization if table is empty
        ensureSingleEmptySbRow();

        // Prevent future dates and unrealistic years on bill_date
        @if($isBillDateReadonly)
        $('#bill_date').prop('readOnly', true).css({'pointer-events': 'none', 'background-color': '#e9ecef', 'cursor': 'not-allowed'}).on('mousedown click keydown focus', function(e) {
            e.preventDefault();
            this.blur();
            return false;
        });
        @endif

        $('#bill_date').on('change blur', function () {
            const localIso = getIndianDateTimeIso(0);
            const maxAllowedIso = getIndianDateTimeIso(10);
            let $dateFeedback = $('#bill_date_future_error');
            if (!$dateFeedback.length) {
                $dateFeedback = $('<div id="bill_date_future_error" class="invalid-feedback text-danger font-weight-bold d-block mt-1"></div>');
                $('#bill_date').parent().append($dateFeedback);
            }
            if (!this.value) {
                $dateFeedback.hide().text('');
                return;
            }
            const yearMatch = this.value.match(/^(\d{4})/);
            const parsedYear = yearMatch ? parseInt(yearMatch[1], 10) : 0;

            if (parsedYear < 2020 || parsedYear > 2035) {
                this.value = localIso;
                $dateFeedback.text('Invalid year (' + (yearMatch ? yearMatch[1] : 'invalid') + '). Date must be between 2020 and 2035. Reset to current time.').show();
                setTimeout(() => $dateFeedback.fadeOut(), 4000);
            } else if (this.value > maxAllowedIso) {
                this.value = localIso;
                $dateFeedback.text('Future date & time is not allowed. Reset to current time.').show();
                setTimeout(() => $dateFeedback.fadeOut(), 3000);
            } else {
                $dateFeedback.hide().text('');
            }
        });

        function fetchCustomerLoyalty(customerId) {
            if (!customerId) {
                $('#sb-customer-loyalty-badge').addClass('d-none').removeClass('d-flex');
                return;
            }
            $.ajax({
                url: "{{ url('sales/sales-bills/customer-loyalty') }}/" + customerId,
                type: 'GET',
                dataType: 'json',
                success: function (res) {
                    if (res && res.enable_loyalty) {
                        $('#sb-loyalty-pts').text(Number(res.balance_points).toFixed(2));
                        $('#sb-loyalty-val').text(Number(res.rupee_value).toFixed(2));
                        $('#sb-loyalty-notice').text(res.can_redeem ? 'Eligible to Redeem' : 'Min ' + res.min_points_redeem + ' pts required');
                        $('#sb-customer-loyalty-badge').removeClass('d-none').addClass('d-flex');
                    } else {
                        $('#sb-customer-loyalty-badge').addClass('d-none').removeClass('d-flex');
                    }
                }
            });
        }

        $('select[name="customer_id"]').on('change', function () {
            fetchCustomerLoyalty($(this).val());
        });

        if ($('select[name="customer_id"]').val()) {
            fetchCustomerLoyalty($('select[name="customer_id"]').val());
        }

        /* ================================================================
           AUTO-DRAFT & INSTANT BILL RECOVERY (Zero Data Loss Architecture)
           ================================================================ */
        const DRAFT_KEY = 'urbanpos_sales_bill_draft_v1';
        let draftDebounceTimer = null;

        function saveBillDraft() {
            @if(!empty($bill?->id))
                return; // Only active for new bills (not historical edits)
            @endif

            clearTimeout(draftDebounceTimer);
            draftDebounceTimer = setTimeout(function () {
                try {
                    let items = [];
                    $('#sb-items-body tr').each(function () {
                        let $r = $(this);
                        let itemId = $r.find('.sb-item-select').val();
                        let itemCode = $r.find('.sb-item-code').val();
                        let itemDesc = $r.find('.sb-item-desc').val();
                        let qty = $r.find('.sb-qty').val();
                        let sell = $r.find('.sb-sell-price').val();
                        let mrp = $r.find('.sb-mrp').val();
                        let exp = $r.find('.sb-exp-date').val();
                        let gst = $r.find('.sb-gst-percent').val();
                        let discPerc = $r.find('.sb-disc-percent').val();
                        let discAmt = $r.find('.sb-disc-amount').val();

                        if (itemId || itemCode || (parseFloat(qty) > 0)) {
                            let stockVal = $r.find('.sb-item-stock-val').val();
                            let parsedQty = parseFloat(qty) || 1;
                            if (parsedQty <= 0) parsedQty = 1; // Never save negative or zero qty in draft
                            items.push({
                                item_id: itemId,
                                item_code: itemCode,
                                item_desc: itemDesc,
                                qty: parsedQty,
                                sell_price: sell,
                                mrp: mrp,
                                exp_date: exp,
                                gst_percent: gst,
                                disc_percent: discPerc,
                                disc_amount: discAmt,
                                stock_val: stockVal || '' // Save stock so validation works on restore
                            });
                        }
                    });

                    if (items.length > 0) {
                        let draft = {
                            saved_at: new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }),
                            timestamp: Date.now(),
                            customer_id: $custSelect.val(),
                            customer_text: $custSelect.find('option:selected').text(),
                            branch_id: $('[name="branch_id"]').val(),
                            invoice_type: $('select[name="invoice_type"]').val(),
                            delivery_type: $('select[name="delivery_type"]').val(),
                            sales_type: $('select[name="sales_type"]').val(),
                            items: items
                        };
                        localStorage.setItem(DRAFT_KEY, JSON.stringify(draft));
                    }
                } catch (e) {}
            }, 400);
        }

        // On load: check if an uncommitted draft exists (slight delay to ensure DOM is ready)
        @if(empty($bill?->id))
        setTimeout(function() {
            try {
                let rawDraft = localStorage.getItem(DRAFT_KEY);
                if (rawDraft) {
                    let draft = JSON.parse(rawDraft);
                    if (draft && draft.items && draft.items.length > 0) {
                        $('#sb-draft-saved-time').text(draft.saved_at || 'earlier today');
                        $('#sb-draft-item-count').text(draft.items.length);
                        $('#sb-draft-recovery-alert').removeClass('d-none').addClass('d-flex');
                        setTimeout(fitSalesBillLayout, 60);
                    }
                }
            } catch (e) {
                console.warn('[UrbanPOS Draft] Error reading draft:', e);
            }
        }, 300);

        // Restore draft button
        $('#btn-restore-bill-draft').on('click', function () {
            try {
                let rawDraft = localStorage.getItem(DRAFT_KEY);
                if (!rawDraft) return;
                let draft = JSON.parse(rawDraft);
                if (!draft || !draft.items || !draft.items.length) return;

                if (draft.customer_id) {
                    if (!$custSelect.find(`option[value="${draft.customer_id}"]`).length) {
                        let opt = new Option(draft.customer_text || 'Customer', draft.customer_id, true, true);
                        $custSelect.append(opt);
                    }
                    $custSelect.val(draft.customer_id).trigger('change');
                }
                if (draft.branch_id) $('select[name="branch_id"]').val(draft.branch_id).trigger('change');
                if (draft.invoice_type) $('select[name="invoice_type"]').val(draft.invoice_type);
                if (draft.delivery_type) $('select[name="delivery_type"]').val(draft.delivery_type);
                if (draft.sales_type) $('select[name="sales_type"]').val(draft.sales_type);

                let $tbody = $('#sb-items-body');
                $tbody.empty();

                draft.items.forEach(function (it, idx) {
                    let html = $('#sb-row-template').html().replaceAll('__INDEX__', idx);
                    let $newRow = $(html);

                    // Restore item fields
                    $newRow.find('.sb-item-select').val(it.item_id);
                    $newRow.find('.sb-item-code').val(it.item_code || it.code || '');
                    $newRow.find('.sb-item-desc').val(it.item_desc);

                    // Ensure qty is always a positive number (never negative)
                    let restoredQty = parseFloat(it.qty) || 1;
                    if (restoredQty <= 0) restoredQty = 1;
                    $newRow.find('.sb-qty').val(restoredQty);

                    $newRow.find('.sb-sell-price').val(it.sell_price);
                    $newRow.find('.sb-mrp').val(it.mrp);
                    if (it.exp_date) {
                        let cleanExp = it.exp_date.toString().substring(0, 10);
                        $newRow.find('.sb-exp-date').val(cleanExp).attr('data-original-exp', cleanExp).data('original-exp', cleanExp);
                    } else {
                        $newRow.find('.sb-exp-date').val('');
                    }
                    $newRow.find('.sb-gst-percent').val(it.gst_percent);
                    $newRow.find('.sb-disc-percent').val(it.disc_percent);
                    $newRow.find('.sb-disc-amount').val(it.disc_amount);

                    // Restore stock_val so that stock validation doesn't flag as over-stock
                    if (it.stock_val !== undefined && it.stock_val !== '') {
                        $newRow.find('.sb-item-stock-val').val(it.stock_val);
                        $newRow.attr('data-stock', it.stock_val);
                    } else {
                        // If no saved stock, set a large safe value to avoid false invalid state
                        $newRow.find('.sb-item-stock-val').val('9999');
                        $newRow.attr('data-stock', '9999');
                    }

                    $tbody.append($newRow);
                    calculateRow($newRow, 'base');
                });

                rowIndex = draft.items.length;
                updateRowNumbers();
                calculateTotals();

                // Focus first qty field for cashier convenience
                setTimeout(function() {
                    $('#sb-items-body tr:first .sb-qty').focus().select();
                }, 200);

                $('#sb-draft-recovery-alert').addClass('d-none').removeClass('d-flex');
                setTimeout(fitSalesBillLayout, 60);

                // Trigger background stock refresh for restored items
                setTimeout(function() {
                    $('#sb-items-body tr').each(function() {
                        let $r = $(this);
                        let itemId = $r.find('.sb-item-select').val();
                        if (itemId && !$r.find('.sb-item-stock-val').val()) {
                            // Only refresh if stock wasn't in draft
                            processItemLookup(null, $r, itemId);
                        }
                    });
                }, 500);
            } catch (err) {
                alert('Could not restore draft: ' + err);
            }
        });

        // Discard draft button
        $('#btn-discard-bill-draft').on('click', function () {
            if (confirm('Discard this saved bill draft?')) {
                localStorage.removeItem(DRAFT_KEY);
                $('#sb-draft-recovery-alert').addClass('d-none').removeClass('d-flex');
                setTimeout(fitSalesBillLayout, 60);
            }
        });
        @endif

        // Trigger draft saving on any input changes (qty, discount, price, customer, etc.)
        $(document).on('input change', '#sb-items-body input, #sb-items-body select, select[name="customer_id"], select[name="branch_id"]', function () {
            saveBillDraft();
        });

        // Clear draft upon successful submit or manual reset, and prevent direct empty submits
        $(document).on('submit', '#sales-bill-form, form[action*="sales-bills"]', function (e) {
            let $btn = $('button[type="submit"]');
            if ($btn.prop('disabled') || $btn.hasClass('disabled')) {
                e.preventDefault();
                e.stopImmediatePropagation();
                return false;
            }
            if (!validateSbHeader(true, true)) {
                e.preventDefault();
                e.stopImmediatePropagation();
                updateSaveButtonState();
                return false;
            }
            let valResult = validateStockErrors();
            if (valResult.hasError || valResult.validItemCount === 0) {
                e.preventDefault();
                e.stopImmediatePropagation();
                let msg = valResult.validItemCount === 0 
                    ? 'Please add at least one item before saving.' 
                    : valResult.errorMsg;
                if (window.toastr) toastr.warning(msg, 'Cannot Save');
                else alert(msg);
                updateSaveButtonState();
                return false;
            }
            localStorage.removeItem(DRAFT_KEY);
        });
        // Dynamic single-screen layout fit: ensures ZERO window/page scrolling
        // and precisely sizes the items table to fill available viewport space
        function fitSalesBillLayout() {
            var isDesktop = window.matchMedia('(min-width: 992px) and (min-height: 550px)').matches;
            var $container = $('.sb-items-scroll-container');
            var $footer = $('.sb-rich-footer');
            var $keyboardBar = $('.pos-keyboard-bar');
            if (!$container.length || !$footer.length) return;

            if (!isDesktop) {
                // On mobile / small screens, let responsive CSS handle height naturally with page scroll
                $container.css({
                    'height': '',
                    'max-height': ''
                });
                return;
            }

            // Target bottom is the top edge of shortcut keyboard bar, or viewport height
            var targetBottom = ($keyboardBar.length && $keyboardBar.is(':visible'))
                ? $keyboardBar[0].getBoundingClientRect().top
                : window.innerHeight;

            var footerRect = $footer[0].getBoundingClientRect();
            var currentHeight = $container[0].getBoundingClientRect().height;

            // Difference between shortcut bar top and current card footer bottom
            var gap = targetBottom - footerRect.bottom;

            // Calculate exact height to dock footer right above the keyboard bar without page scroll
            var targetHeight = Math.max(160, Math.floor(currentHeight + gap - 1));

            $container.css({
                'height': targetHeight + 'px',
                'max-height': targetHeight + 'px'
            });
        }

        // Initial check for save button status
        updateSaveButtonState();
        fitSalesBillLayout();
        setTimeout(function () {
            updateSaveButtonState();
            fitSalesBillLayout();
        }, 100);
        setTimeout(function () {
            fitSalesBillLayout();
        }, 350);
        $(window).on('resize orientationchange', function () {
            fitSalesBillLayout();
        });
        $(document).on('collapsed.lte.pushmenu shown.lte.pushmenu', function () {
            setTimeout(fitSalesBillLayout, 250);
        });
        $('.main-footer, footer.main-footer').remove();

        // Box / Unit Price Converter Modal (Sales Bill)
        let activeSbBoxRow = null;
        function updateSbBoxPreview() {
            const boxes = Math.max(1, parseInt($('#sb-box-count').val() || 1, 10));
            const pack = Math.max(1, parseInt($('#sb-box-pack').val() || 1, 10));
            const mode = $('#sb-box-price-mode').val();
            const price = parseFloat($('#sb-box-price').val() || 0) || 0;
            const totalUnits = boxes * pack;
            const unitSell = (mode === 'box') ? (price / pack) : price;
            const boxSell = unitSell * pack;
            $('#sb-box-price-label').text(mode === 'box' ? '1 Box Total Price (₹)' : '1 Unit Sell Price (₹)');
            $('#sb-box-preview').html(`Total Units: <span class="text-primary">${totalUnits}</span> | 1 Unit: <span class="text-success">₹${unitSell.toFixed(2)}</span> | 1 Box: ₹${boxSell.toFixed(2)}`);
        }
        $(document).on('click', '.sb-box-btn', function () {
            activeSbBoxRow = $(this).closest('tr');
            const name = activeSbBoxRow.find('.sb-item-desc').val() || 'Selected Item';
            const pack = Math.max(1, parseInt($(this).attr('data-pack') || 1, 10));
            const curQty = parseInt(activeSbBoxRow.find('.sb-qty').val() || 0, 10);
            const curSell = parseFloat(activeSbBoxRow.find('.sb-sell-price').val() || 0) || 0;
            $('#sb-box-item-label').text(name);
            $('#sb-box-pack').val(pack);
            $('#sb-box-count').val(curQty >= pack && pack > 1 ? Math.max(1, Math.round(curQty / pack)) : 1);
            $('#sb-box-price-mode').val('unit');
            $('#sb-box-price').val(curSell > 0 ? curSell.toFixed(2) : '');
            updateSbBoxPreview();
            $('#sb-box-modal').modal('show');
            setTimeout(() => $('#sb-box-count').focus().select(), 220);
        });
        $(document).on('input change', '#sb-box-count, #sb-box-pack, #sb-box-price-mode, #sb-box-price', updateSbBoxPreview);
        $(document).on('click', '#sb-box-apply-btn', function () {
            if (!activeSbBoxRow) return;
            const boxes = Math.max(1, parseInt($('#sb-box-count').val() || 1, 10));
            const pack = Math.max(1, parseInt($('#sb-box-pack').val() || 1, 10));
            const mode = $('#sb-box-price-mode').val();
            const price = parseFloat($('#sb-box-price').val() || 0) || 0;
            const totalUnits = boxes * pack;
            const unitSell = (mode === 'box') ? (price / pack) : price;
            activeSbBoxRow.find('.sb-qty').val(totalUnits).trigger('input');
            if (price > 0) {
                activeSbBoxRow.find('.sb-sell-price').val(unitSell.toFixed(2)).trigger('input');
            }
            activeSbBoxRow.find('.sb-box-btn').attr('data-pack', pack).html(`<i class="fas fa-box"></i> ${boxes}B×${pack}`);
            $('#sb-box-modal').modal('hide');
        });

    });
</script>

{{-- Quick Item Modal (Sales Bill Create) --}}
<div class="modal fade" id="sbQuickItemModal" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered" role="document">
        <div class="modal-content border-0 shadow-lg">
            <div class="modal-header bg-success text-white py-2">
                <h6 class="modal-title font-weight-bold"><i class="fas fa-plus-circle mr-1"></i> Quick Item (Local / Urgent Purchase)</h6>
                <button type="button" class="close text-white" data-dismiss="modal">&times;</button>
            </div>
            <form id="sbQuickItemForm">
                <div class="modal-body p-3">
                    <div id="sbQuickItemErr" class="alert alert-danger py-1 px-2 small d-none"></div>
                    <div class="form-group mb-2 position-relative">
                        <label class="small font-weight-bold mb-1">Item Name <span class="text-danger">*</span></label>
                        <input type="text" id="sbQi_name" class="form-control form-control-sm" required autocomplete="off" placeholder="Type to search existing item or enter new name...">
                        <div id="sbQi_suggestions" class="position-absolute w-100 bg-white border rounded shadow d-none" style="z-index: 1060; max-height: 280px; overflow-y: auto; top: 100%; left: 0;"></div>
                    </div>
                    <div class="row">
                        <div class="col-6 form-group mb-2">
                            <label class="small font-weight-bold mb-1">Sell Price (₹) <span class="text-danger">*</span></label>
                            <input type="number" step="0.01" min="0" id="sbQi_sell" class="form-control form-control-sm" required placeholder="0.00">
                        </div>
                        <div class="col-6 form-group mb-2">
                            <label class="small font-weight-bold mb-1">MRP (₹)</label>
                            <input type="number" step="0.01" min="0" id="sbQi_mrp" class="form-control form-control-sm" placeholder="Same as Sell">
                        </div>
                    </div>
                    <div class="row">
                        <div class="col-6 form-group mb-2">
                            <label class="small font-weight-bold mb-1">Buy / Cost Price (₹)</label>
                            <input type="number" step="0.01" min="0" id="sbQi_cost" class="form-control form-control-sm" placeholder="0.00 (Optional)">
                        </div>
                        <div class="col-6 form-group mb-2">
                            <label class="small font-weight-bold mb-1">Part No</label>
                            <input type="text" id="sbQi_part" class="form-control form-control-sm" placeholder="Optional">
                        </div>
                    </div>
                    @if($formBranchGst ?? true)
                    @php
                        $sbQiGstTaxes = \App\Models\GstTax::where('status', true)->orderBy('percentage')->get(['id', 'description', 'percentage']);
                    @endphp
                    <div class="row">
                        <div class="col-6 form-group mb-2">
                            <label class="small font-weight-bold mb-1">GST %</label>
                            <select id="sbQi_gst" class="form-control form-control-sm">
                                @foreach($sbQiGstTaxes as $gt)
                                    <option value="{{ $gt->id }}" @selected((float)$gt->percentage == 0)>{{ $gt->description }} ({{ (float)$gt->percentage }}%)</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-6 form-group mb-2">
                            <label class="small font-weight-bold mb-1">HSN Code</label>
                            <input type="text" id="sbQi_hsn" class="form-control form-control-sm" placeholder="4/6/8 digits (Optional)">
                        </div>
                    </div>
                    @endif
                    <small class="text-muted"><i class="fas fa-info-circle mr-1"></i> Negative stock will be enabled automatically; you can enter the Purchase Invoice later.</small>
                </div>
                <div class="modal-footer bg-light py-2">
                    <button type="button" class="btn btn-secondary btn-sm" data-dismiss="modal">Cancel</button>
                    <button type="submit" id="sbQi_submitBtn" class="btn btn-success btn-sm font-weight-bold"><i class="fas fa-check mr-1"></i> Create & Add to Bill</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
$(function () {
    function sbApplyQuickItemToRow(item) {
        let $targetRow = $('#sb-items-body tr').filter(function () {
            return !$(this).find('.sb-item-select').val();
        }).first();
        if (!$targetRow.length) {
            $('#sb-add-row').trigger('click');
            $targetRow = $('#sb-items-body tr:last');
        }
        $targetRow.find('.sb-item-select').val(item.id);
        $targetRow.find('.sb-item-code').val(item.code || item.item_code || '');
        $targetRow.find('.sb-item-desc').val(item.name);
        $targetRow.find('.sb-sell-price').val(parseFloat(item.sell_price || 0).toFixed(2));
        $targetRow.find('.sb-mrp').val(parseFloat(item.mrp || item.sell_price || 0).toFixed(2));
        if (item.gst_percent !== undefined) {
            $targetRow.find('.sb-gst-percent').val(parseFloat(item.gst_percent || 0));
        }
        $targetRow.attr('data-stock', item.stock ?? 0).attr('data-allow-negative-stock', item.allow_negative_stock ? '1' : '0');
        $targetRow.data('allow-negative-stock', item.allow_negative_stock ? 1 : 0);
        if (!$targetRow.find('.sb-qty').val()) {
            $targetRow.find('.sb-qty').val(1);
        }
        $targetRow.find('.sb-sell-price').trigger('input');
        $('#sbQuickItemForm')[0].reset();
        $('#sbQi_suggestions').addClass('d-none').empty();
        $('#sbQuickItemModal').modal('hide');
        $targetRow.find('.sb-qty').focus().select();
    }

    $('#sbQuickItemModal').on('shown.bs.modal', function () {
        $('#sbQuickItemErr').addClass('d-none').text('');
        $('#sbQi_suggestions').addClass('d-none').empty();
        $('#sbQi_name').focus();
    });

    let sbQiTimer = null;
    $('#sbQi_name').on('input', function () {
        const q = $.trim($(this).val());
        clearTimeout(sbQiTimer);
        const $box = $('#sbQi_suggestions');
        if (q.length < 2) {
            $box.addClass('d-none').empty();
            return;
        }
        sbQiTimer = setTimeout(function () {
            $.get('{{ route("sales.sales-bills.item-list") }}', {
                search: q,
                show_all: 1,
                branch_id: $('select[name="branch_id"], input[name="branch_id"]').first().val() || ''
            }, function (res) {
                const items = res && res.items ? res.items.slice(0, 8) : [];
                $box.empty();
                if (!items.length) {
                    $box.addClass('d-none');
                    return;
                }
                items.forEach(function (it) {
                    const stk = parseFloat(it.stock || 0);
                    const stkBadge = stk > 0
                        ? '<span class="badge badge-success">Stock: ' + stk + '</span>'
                        : '<span class="badge badge-danger">Stock: 0</span>';
                    const $row = $('<div class="d-flex justify-content-between align-items-center px-3 py-2 border-bottom" style="cursor:pointer;"></div>');
                    $row.on('mouseenter', function () { $(this).css('background-color', '#F4F7FD'); })
                        .on('mouseleave', function () { $(this).css('background-color', ''); });
                    const $left = $('<div></div>');
                    $left.append($('<strong class="text-dark"></strong>').text(it.name));
                    const $meta = $('<div class="small text-muted"></div>');
                    $meta.append('Code: ').append($('<code></code>').text(it.item_code || it.code || '-')).append(' &bull; ' + stkBadge);
                    $left.append($meta);
                    const $right = $('<div class="text-right text-nowrap ml-3"></div>')
                        .append($('<strong class="text-primary" style="font-size: 1rem;"></strong>').text('₹ ' + parseFloat(it.sell_price || 0).toFixed(2)));
                    $row.append($left).append($right);
                    $row.on('click', function () {
                        sbApplyQuickItemToRow(it);
                    });
                    $box.append($row);
                });
                $box.removeClass('d-none');
            });
        }, 200);
    });

    $('#sbQuickItemForm').on('submit', function (e) {
        e.preventDefault();
        const $btn = $('#sbQi_submitBtn').prop('disabled', true);
        $('#sbQuickItemErr').addClass('d-none').text('');

        $.ajax({
            url: '{{ route("sales.sales-bills.quick-item") }}',
            method: 'POST',
            data: {
                _token: '{{ csrf_token() }}',
                branch_id: $('select[name="branch_id"], input[name="branch_id"]').first().val() || '',
                name: $('#sbQi_name').val(),
                sell_price: $('#sbQi_sell').val(),
                mrp: $('#sbQi_mrp').val(),
                cost_price: $('#sbQi_cost').val(),
                part_number: $('#sbQi_part').val(),
                gst_tax_id: $('#sbQi_gst').val() || '',
                hsn_code: $('#sbQi_hsn').val() || ''
            },
            success: function (res) {
                if (res && res.item) {
                    sbApplyQuickItemToRow(res.item);
                }
            },
            error: function (xhr) {
                let msg = xhr.responseJSON?.message || 'Unable to create item.';
                if (xhr.responseJSON?.errors) {
                    msg = Object.values(xhr.responseJSON.errors).flat().join(' ');
                }
                $('#sbQuickItemErr').removeClass('d-none').text(msg);
            },
            complete: function () {
                $btn.prop('disabled', false);
            }
        });
    });
});
</script>

{{-- Box / Unit Price Converter Modal (Sales Bill) --}}
<div class="modal fade" id="sb-box-modal" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-sm modal-dialog-centered" role="document">
        <div class="modal-content border-0 shadow">
            <div class="modal-header bg-info text-white py-2">
                <h6 class="modal-title font-weight-bold"><i class="fas fa-box mr-1"></i> Box / Unit Entry</h6>
                <button type="button" class="close text-white" data-dismiss="modal">&times;</button>
            </div>
            <div class="modal-body p-3">
                <div id="sb-box-item-label" class="small font-weight-bold text-primary mb-2 text-truncate"></div>
                <div class="row">
                    <div class="col-6 form-group mb-2">
                        <label class="small font-weight-bold mb-1">Boxes</label>
                        <input type="number" id="sb-box-count" class="form-control form-control-sm" min="1" step="1" value="1">
                    </div>
                    <div class="col-6 form-group mb-2">
                        <label class="small font-weight-bold mb-1">Units / Box</label>
                        <input type="number" id="sb-box-pack" class="form-control form-control-sm" min="1" step="1" value="12">
                    </div>
                </div>
                <div class="form-group mb-2">
                    <label class="small font-weight-bold mb-1">Price Input Mode</label>
                    <select id="sb-box-price-mode" class="form-control form-control-sm">
                        <option value="unit">1 Unit Sell Price (e.g. ₹100/pc)</option>
                        <option value="box">1 Box Total Price (e.g. ₹1,200/box)</option>
                    </select>
                </div>
                <div class="form-group mb-2">
                    <label class="small font-weight-bold mb-1" id="sb-box-price-label">1 Unit Sell Price (₹)</label>
                    <input type="number" id="sb-box-price" class="form-control form-control-sm" min="0" step="0.01" placeholder="0.00">
                </div>
                <div class="alert alert-light border py-2 px-2 mb-0 small font-weight-bold text-dark" id="sb-box-preview">
                    Total Units: 12 | Unit Price: ₹0.00
                </div>
            </div>
            <div class="modal-footer bg-light py-2">
                <button type="button" class="btn btn-secondary btn-sm" data-dismiss="modal">Cancel</button>
                <button type="button" id="sb-box-apply-btn" class="btn btn-info btn-sm font-weight-bold">Apply to Row</button>
            </div>
        </div>
    </div>
</div>
@endpush
