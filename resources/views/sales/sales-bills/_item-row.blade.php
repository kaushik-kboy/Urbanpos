@php
    if (is_array($line)) {
        $line = (object) $line;
    }
    $selectedItemId = $line->item_id ?? null;
    $selectedItem = null;
    if ($selectedItemId && isset($items)) {
        $selectedItem = is_array($items) || $items instanceof \Illuminate\Support\Collection
            ? collect($items)->firstWhere('id', $selectedItemId)
            : null;
    }
    if ($selectedItemId && !$selectedItem) {
        $selectedItem = \App\Models\Item::with('gstTax:id,percentage')->find($selectedItemId);
    }
    $activeBranchId = $selectedBranch ?? (session('active_branch_id') ?: (auth()->user()?->branch_id ?: (\App\Models\Branch::value('id') ?? 1)));
    $lineStock = isset($line->stock)
        ? (float)$line->stock
        : ($selectedItemId ? (float)(\App\Models\ItemStock::where('item_id', $selectedItemId)->where('branch_id', $activeBranchId)->value('quantity') ?? 0) : 0);

    $itemCodeVal = data_get($line, 'code') ?: ($selectedItem ? ($selectedItem->item_code ?: ($selectedItem->ean_upc_code ?: '')) : '');
    $qtyVal = isset($line->qty) && $line->qty != 0 ? (int)$line->qty : '';
    $sellPriceVal = isset($line->sell_price) && $line->sell_price != 0 ? $line->sell_price : ($selectedItem?->sell_price > 0 ? $selectedItem->sell_price : '');
    $mrpPriceVal = isset($line->mrp) && $line->mrp != 0 ? $line->mrp : ($selectedItem?->mrp > 0 ? $selectedItem->mrp : '');
    $discPercentVal = isset($line->disc_percent) && $line->disc_percent != 0 ? ((float)$line->disc_percent == (int)$line->disc_percent ? (int)$line->disc_percent : $line->disc_percent) : '';
    $discAmountVal = isset($line->disc_amount) && $line->disc_amount != 0 ? $line->disc_amount : '';
    $rawGst = isset($line->gst_percent) && $line->gst_percent != 0 ? $line->gst_percent : ($selectedItem?->gstTax?->percentage > 0 ? $selectedItem->gstTax->percentage : '');
    $gstPercentVal = $rawGst !== '' ? ((float)$rawGst == (int)$rawGst ? (int)$rawGst : $rawGst) : '';
    $gstTaxAmtVal = isset($line->gst_tax_amount) && $line->gst_tax_amount != 0 ? number_format($line->gst_tax_amount, 2) : '';
    $netAmtVal = isset($line->net_amount) && $line->net_amount != 0 ? number_format($line->net_amount, 2) : '';
    $expDateVal = '';
    if (!empty($line->exp_date)) {
        $expDateVal = is_string($line->exp_date) ? $line->exp_date : optional($line->exp_date)->format('Y-m-d');
    }
@endphp
<tr data-stock="{{ $lineStock }}" data-batch-stock="{{ $line->batch_stock ?? '' }}" data-original-qty="{{ $line->qty ?? 0 }}" data-allow-negative-stock="{{ !empty($selectedItem?->allow_negative_stock) ? '1' : '0' }}">
    <td class="text-center align-middle font-weight-bold sb-sr-no" data-col-key="seq">{{ is_numeric($index) ? $index + 1 : 1 }}</td>
    <td style="min-width: 110px;" data-col-key="code">
        <input type="text" class="form-control form-control-sm sb-item-code font-weight-bold" value="{{ $itemCodeVal }}" autocomplete="off" placeholder="Code / Barcode" title="Code / Barcode">
    </td>
    <td style="min-width: 250px;" data-col-key="item">
        <input type="text"
               class="form-control form-control-sm sb-item-desc bg-light font-weight-bold text-truncate"
               readonly
               tabindex="-1"
               value="{{ $selectedItem ? $selectedItem->name . ($selectedItem->item_code ? ' ['.$selectedItem->item_code.']' : '') : '' }}"
               placeholder="Product Description"
               title="Product description (auto-filled on code entry)">
        <input type="hidden"
               name="items[{{ $index }}][item_id]"
               class="sb-item-select"
               value="{{ $selectedItemId }}">
        <input type="hidden" name="items[{{ $index }}][stock]" class="sb-item-stock-val" value="{{ $lineStock }}">
        <input type="hidden" name="items[{{ $index }}][batch_no]" class="sb-item-batch-no" value="{{ $line->batch_no ?? '' }}">
        <input type="hidden" name="items[{{ $index }}][batch_stock]" class="sb-item-batch-stock" value="{{ $line->batch_stock ?? '' }}">
        <input type="hidden" name="items[{{ $index }}][original_qty]" class="sb-item-original-qty" value="{{ $line->qty ?? 0 }}">
        <input type="hidden" name="items[{{ $index }}][override_cycle_days]" class="sb-item-override-cycle" value="{{ (isset($line->cycle_source) && $line->cycle_source === 'staff_override') ? ($line->cycle_days ?? '') : '' }}">
        <div class="sb-item-cycle-wrap mt-1 {{ !empty($line->cycle_days) ? '' : 'd-none' }}" style="font-size: 0.75rem;">
            @if (!empty($line->cycle_days))
                <button type="button" tabindex="-1" class="btn btn-xs {{ ($line->cycle_source ?? '') === 'staff_override' ? 'btn-warning text-dark' : 'btn-info text-white' }} px-2 py-0 font-weight-bold sb-btn-edit-cycle" title="Click to adjust cycle days">📅 Cycle: {{ (int) $line->cycle_days }}d</button>
            @endif
        </div>
        <div class="sb-item-other-stocks mt-1 d-none" style="font-size: 0.75rem;"></div>
    </td>
    <td style="width: 135px;" data-col-key="expiry" title="Expiry date (Read-only)">
        <div class="input-group input-group-sm">
            <input type="date"
                   name="items[{{ $index }}][exp_date]"
                   value="{{ $expDateVal }}"
                   data-original-exp="{{ $expDateVal }}"
                   readonly
                   tabindex="-1"
                   class="form-control form-control-sm sb-exp-date bg-light"
                   style="pointer-events: none;"
                   autocomplete="off"
                   title="Expiry date (Read-only)">
            <div class="input-group-append sb-batch-btn-wrap d-none" style="pointer-events: auto;">
                <button type="button" tabindex="-1" class="btn btn-warning btn-xs sb-btn-choose-batch" title="Multiple batches available! Click to choose batch">
                    <i class="fas fa-layer-group"></i>
                </button>
            </div>
        </div>
    </td>
    <td style="width: 85px;" data-col-key="qty">
        <input type="number" step="1" min="1" name="items[{{ $index }}][qty]" value="{{ $qtyVal }}" class="form-control form-control-sm sb-qty font-weight-bold text-right" autocomplete="off" placeholder="Qty">
        <div class="sb-qty-error-msg text-danger font-weight-bold mt-1 text-center" style="font-size: 10px; line-height: 1.1; display: none;"></div>
    </td>
    <td style="width: 100px;" data-col-key="sell_price">
        <input type="number" step="0.01" name="items[{{ $index }}][sell_price]" value="{{ $sellPriceVal }}" readonly tabindex="-1" class="form-control form-control-sm sb-sell-price text-right bg-light" autocomplete="off" placeholder="0.00" title="Sell Price (Read-only)">
    </td>
    <td style="width: 100px;" data-col-key="mrp">
        <input type="number" step="0.01" name="items[{{ $index }}][mrp]" value="{{ $mrpPriceVal }}" readonly tabindex="-1" class="form-control form-control-sm sb-mrp text-right bg-light" autocomplete="off" placeholder="0.00" title="MRP (Read-only)">
    </td>
    <td style="width: 80px;" data-col-key="disc_percent">
        <input type="number" step="any" min="0" max="100" name="items[{{ $index }}][disc_percent]" value="{{ $discPercentVal }}" class="form-control form-control-sm sb-disc-percent text-right" autocomplete="off" placeholder="0%">
    </td>
    <td style="width: 95px;" data-col-key="disc_amt">
        <input type="number" step="0.01" min="0" name="items[{{ $index }}][disc_amount]" value="{{ $discAmountVal }}" class="form-control form-control-sm sb-disc-amount text-right" autocomplete="off" placeholder="0.00">
    </td>
    <td style="width: 75px;" data-col-key="gst_percent">
        <input type="text" name="items[{{ $index }}][gst_percent]" value="{{ $gstPercentVal }}" readonly tabindex="-1" class="form-control form-control-sm sb-gst-percent text-right bg-light" autocomplete="off" placeholder="0%" title="GST % (Read-only)">
    </td>
    <td style="width: 85px;" data-col-key="gst_amt">
        <input type="text" class="form-control form-control-sm sb-gst-tax-amount text-right bg-light font-weight-bold" readonly tabindex="-1" value="{{ $gstTaxAmtVal }}" placeholder="0.00" title="Included GST Amount">
    </td>
    <td style="width: 105px;" class="text-right align-middle font-weight-bold text-success sb-row-net" data-col-key="net_amt">{{ $netAmtVal }}</td>
    <td style="width: 65px;" class="text-center align-middle text-nowrap" data-col-key="actions">
        <button type="button" tabindex="-1" class="btn btn-xs btn-outline-primary sb-split-row mr-1" title="Split into new row (for different discount or B2G1 free)"><i class="fas fa-columns"></i></button>
        <button type="button" tabindex="-1" class="btn btn-xs btn-outline-danger sb-remove-row"><i class="fas fa-times"></i></button>
    </td>
</tr>
