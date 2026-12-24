@php
    if (is_array($line)) {
        $line = (object) $line;
    }
    $selectedItemId = $line->item_id ?? null;
    $selectedItem = null;
    // 1) Prefer the pre-loaded Eloquent relation (avoids any DB query during edit)
    if ($selectedItemId && isset($line->item) && $line->item instanceof \App\Models\Item) {
        $selectedItem = $line->item;
    }
    // 2) Fall back to scanning the $items collection passed from the create form
    if (!$selectedItem && $selectedItemId && isset($items)) {
        $selectedItem = is_array($items) || $items instanceof \Illuminate\Support\Collection
            ? collect($items)->firstWhere('id', $selectedItemId)
            : null;
    }
    // 3) Last resort: single query (only fires when neither relation nor collection has the item)
    if ($selectedItemId && ! $selectedItem) {
        $selectedItem = \App\Models\Item::with('gstTax:id,percentage')->find($selectedItemId);
    }
    $batchExpiryMode = $selectedItem ? ($selectedItem->batch_expiry_details ?? 'Not Required') : 'Not Required';
    $isExpRequired = in_array($batchExpiryMode, ['Mandatory', 'Days', 'Month'], true);
    $isExpNotRequired = ($batchExpiryMode === 'Not Required');
    // Display actual item code (item_code / ean_upc_code)
    $itemCodeVal = $selectedItem ? ($selectedItem->item_code ?: ($selectedItem->ean_upc_code ?: ($line->code ?? ''))) : ($line->code ?? '');

    $costVal = isset($line->cost_price) && $line->cost_price != 0 ? (float)$line->cost_price : (float)($selectedItem->cost_price ?? 0);
    $sellVal = isset($line->sell_price) && $line->sell_price != 0 ? (float)$line->sell_price : (float)($selectedItem->sell_price ?? 0);
    $mrpVal = isset($line->mrp) && $line->mrp != 0 ? (float)$line->mrp : (float)($selectedItem->mrp ?? 0);
    $gstVal = isset($line->gst_percent) && $line->gst_percent != 0 ? (float)$line->gst_percent : (float)($selectedItem?->gstTax?->percentage ?? 0);

    $qtyVal = isset($line->qty) && $line->qty != 0 ? $line->qty : '';
    $freeQtyVal = isset($line->free_qty) && $line->free_qty != 0 ? $line->free_qty : '';
    $costPriceVal = isset($line->cost_price) && $line->cost_price != 0 ? $line->cost_price : ($selectedItem?->cost_price > 0 ? $selectedItem->cost_price : '');
    $sellPriceVal = isset($line->sell_price) && $line->sell_price != 0 ? $line->sell_price : ($selectedItem?->sell_price > 0 ? $selectedItem->sell_price : '');
    $mrpPriceVal = isset($line->mrp) && $line->mrp != 0 ? $line->mrp : ($selectedItem?->mrp > 0 ? $selectedItem->mrp : '');
    $discPercentVal = isset($line->disc_percent) && $line->disc_percent != 0 ? $line->disc_percent : '';
    $discAmountVal = isset($line->disc_amount) && $line->disc_amount != 0 ? $line->disc_amount : '';
    $gstPercentVal = isset($line->gst_percent) && $line->gst_percent != 0 ? $line->gst_percent : ($selectedItem?->gstTax?->percentage > 0 ? $selectedItem->gstTax->percentage : '');
    $gstTaxAmtVal = isset($line->gst_tax_amount) && $line->gst_tax_amount != 0 ? number_format($line->gst_tax_amount, 2, '.', '') : '';
    $netAmtVal = isset($line->net_amount) && $line->net_amount != 0 ? number_format($line->net_amount, 2) : '';
    $expDateVal = '';
    if (!empty($line->exp_date)) {
        $expDateVal = is_string($line->exp_date) ? $line->exp_date : optional($line->exp_date)->format('Y-m-d');
    }

    $numQty = (float) $qtyVal;
    $numFree = (float) $freeQtyVal;
    $numDiscAmt = (float) $discAmountVal;
    $totalUnits = $numQty + $numFree;

    if (isset($line->effective_cost) && (float)$line->effective_cost > 0) {
        $landingCostVal = round((float)$line->effective_cost, 2);
    } elseif ($totalUnits > 0 && $costVal > 0) {
        $baseAfterDisc = max(0, ($numQty * $costVal) - $numDiscAmt);
        $landingCostVal = round($baseAfterDisc / $totalUnits, 2);
    } else {
        $landingCostVal = $costVal > 0 ? $costVal : ($selectedItem?->landing_cost > 0 ? (float)$selectedItem->landing_cost : null);
    }

    $effectiveCostForProfit = ($landingCostVal !== null && $landingCostVal > 0) ? $landingCostVal : $costVal;

    $baseSellVal = $sellVal > 0 ? $sellVal : $mrpVal;
    $sellExclGstVal = ($baseSellVal > 0) ? ($baseSellVal / (1 + ($gstVal / 100))) : 0;
    $marginVal = ($sellExclGstVal > 0 && $effectiveCostForProfit > 0) ? round((($sellExclGstVal - $effectiveCostForProfit) / $sellExclGstVal) * 100, 2) : null;
    $profitVal = ($effectiveCostForProfit > 0 && $sellExclGstVal > 0) ? round((($sellExclGstVal - $effectiveCostForProfit) / $effectiveCostForProfit) * 100, 2) : null;

    $minQty = isset($line->min_qty) ? (float)$line->min_qty : 0;
    $soldQty = isset($line->sold_qty) ? (float)$line->sold_qty : 0;
@endphp
<tr style="line-height: 1.15;">
    <td class="text-center align-middle font-weight-bold pinv-sr-no px-0" style="width:28px; min-width:28px;" data-col-key="seq">{{ is_numeric($index) ? $index + 1 : 1 }}</td>
    {{-- Code / Barcode --}}
    <td class="px-1" style="width:110px; min-width:100px;" data-col-key="code">
        <input type="text" class="form-control form-control-sm pinv-item-code font-weight-bold px-1" value="{{ $itemCodeVal }}" autocomplete="off" placeholder="Code / Barcode" title="Enter or scan Code / Barcode (Enter/F2 for Search)">
    </td>
    {{-- Description --}}
    <td class="px-1" style="min-width:180px; width:195px;" data-col-key="item">
        <div class="d-flex align-items-center">
            <input type="text"
                   class="form-control form-control-sm pinv-item-desc bg-light font-weight-bold text-truncate px-1 flex-grow-1"
                   readonly
                   tabindex="-1"
                   value="{{ $selectedItem ? ($selectedItem->name . ($selectedItem->item_code ? ' ['.$selectedItem->item_code.']' : '')) : '' }}"
                   placeholder="Description"
                   title="{{ $selectedItem ? $selectedItem->name : 'Product description' }}{{ $soldQty > 0 ? ' ('.(int)$soldQty.' Sold - Min Qty: '.(int)$minQty.')' : '' }}">
            @if($soldQty > 0)
                <span class="badge badge-warning text-dark ml-1 font-weight-bold d-inline-flex align-items-center flex-shrink-0" style="font-size:0.65rem; padding: 2px 4px; height: 23px; line-height: 1;" title="{{ (int)$soldQty }} unit(s) already sold. Minimum allowed quantity: {{ (int)$minQty }}">
                    <i class="fas fa-shield-alt mr-1"></i>{{ (int)$soldQty }}
                </span>
            @endif
        </div>
        <input type="hidden"
               name="items[{{ $index }}][item_id]"
               class="pinv-item-select"
               data-batch-expiry="{{ $batchExpiryMode }}"
               data-shelf-life="{{ $selectedItem->shelf_life_days ?? 0 }}"
               value="{{ $selectedItemId }}">
    </td>
    {{-- Batch No --}}
    <td class="px-1" style="width:80px; min-width:80px;" data-col-key="batch">
        <input type="text"
               name="items[{{ $index }}][batch_no]"
               value="{{ $line->batch_no ?? '' }}"
               class="form-control form-control-sm pinv-batch-no px-1 text-uppercase font-weight-bold {{ $isExpNotRequired ? 'bg-light' : '' }}"
               autocomplete="off"
               @if($isExpNotRequired) tabindex="-1" @endif
               placeholder="Batch"
               title="{{ $isExpNotRequired ? 'Batch number not required for this item' : 'Batch Number' }}">
    </td>
    {{-- Exp Date --}}
    <td class="px-1 d-none" style="width:115px; min-width:115px;" data-col-key="expiry">
        <input type="date"
               name="items[{{ $index }}][exp_date]"
               value="{{ $expDateVal }}"
               class="form-control form-control-sm pinv-exp-date {{ $isExpNotRequired ? 'bg-light' : (($isExpRequired && !$expDateVal) ? 'border-danger' : ($isExpRequired && $expDateVal ? 'border-success' : '')) }}"
               autocomplete="off"
               @if($isExpRequired) required @endif
               @if($isExpNotRequired) tabindex="-1" @endif
               title="{{ $isExpRequired ? 'Expiry date is mandatory for this item' : ($isExpNotRequired ? 'Expiry date not required for this item' : 'Expiry date (optional)') }}">
        <small class="pinv-exp-badge text-danger font-weight-bold {{ ($isExpRequired && !$expDateVal) ? '' : 'd-none' }}" style="font-size:0.68rem;"><i class="fas fa-exclamation-circle"></i> Required</small>
    </td>
    {{-- Qty --}}
    <td class="px-1" style="width:65px; min-width:65px;" data-col-key="qty">
        <input type="number"
               step="1"
               min="{{ $minQty > 0 ? (int)$minQty : 1 }}"
               data-min-qty="{{ (int)$minQty }}"
               name="items[{{ $index }}][qty]"
               value="{{ $qtyVal ? (int)$qtyVal : '' }}"
               class="form-control form-control-sm pinv-qty text-right px-1 {{ $minQty > 0 ? 'border-warning font-weight-bold' : '' }}"
               autocomplete="off"
               title="{{ $minQty > 0 ? 'Minimum allowed quantity is ' . (int)$minQty . ' because units were already sold' : 'Quantity (in units)' }}"
               onkeypress="return event.charCode >= 48 && event.charCode <= 57">
        <button type="button"
                class="btn btn-xs btn-outline-info btn-block mt-1 py-0 pinv-box-btn"
                data-pack="{{ max(1, (int)($selectedItem->units_per_box ?? 1)) }}"
                tabindex="-1"
                style="font-size: 0.66rem; line-height: 1.25;"
                title="Enter Box Qty & Box/Unit Price">
            <i class="fas fa-box"></i> Box{{ ($selectedItem?->units_per_box ?? 1) > 1 ? ' ×'.(int)$selectedItem->units_per_box : '' }}
        </button>
    </td>
    {{-- Free --}}
    <td class="px-0" style="width:45px; min-width:45px;" data-col-key="free"><input type="number" step="1" min="0" name="items[{{ $index }}][free_qty]" value="{{ $freeQtyVal ? (int)$freeQtyVal : '' }}" class="form-control form-control-sm pinv-free-qty text-right px-1" autocomplete="off" placeholder="0" title="Free Quantity" onkeypress="return event.charCode >= 48 && event.charCode <= 57"></td>
    {{-- Cost Price --}}
    <td class="px-1" style="width:80px; min-width:80px;" data-col-key="cost_price"><input type="number" step="0.01" name="items[{{ $index }}][cost_price]" value="{{ $costPriceVal }}" class="form-control form-control-sm pinv-cost text-right px-1" autocomplete="off" title="Invoice Cost Price"></td>
    {{-- Landing Cost --}}
    <td class="px-1" style="width:80px; min-width:80px;" data-col-key="landing_cost"><input type="text" readonly tabindex="-1" class="form-control form-control-sm pinv-landing-cost bg-light text-right px-1 font-weight-bold text-info" value="{{ $landingCostVal !== null && $landingCostVal > 0 ? number_format($landingCostVal, 2) : '' }}" autocomplete="off" title="Landing Cost Price (Effective unit cost after free qty & discount)"></td>
    {{-- Sell Price --}}
    <td class="px-1" style="width:80px; min-width:80px;" data-col-key="sell_price"><input type="number" step="0.01" min="0" name="items[{{ $index }}][sell_price]" value="{{ $sellPriceVal }}" class="form-control form-control-sm pinv-sell text-right px-1" autocomplete="off" placeholder="0.00" title="Sell Price (Manual)"></td>
    {{-- MRP --}}
    <td class="px-1" style="width:75px; min-width:75px;" data-col-key="mrp"><input type="number" step="0.01" name="items[{{ $index }}][mrp]" value="{{ $mrpPriceVal }}" class="form-control form-control-sm pinv-mrp text-right px-1" autocomplete="off"></td>
    {{-- Margin % --}}
    <td class="px-0" style="width:50px; min-width:50px;" data-col-key="margin"><input type="text" readonly tabindex="-1" class="form-control form-control-sm pinv-margin bg-light text-right px-1 font-weight-bold" value="{{ $marginVal !== null && $marginVal != 0 ? number_format($marginVal, 1).'%' : '' }}" autocomplete="off" title="Margin %"></td>
    {{-- Profit % --}}
    <td class="px-0" style="width:50px; min-width:50px;" data-col-key="profit"><input type="text" readonly tabindex="-1" class="form-control form-control-sm pinv-profit bg-light text-right px-1 font-weight-bold" value="{{ $profitVal !== null && $profitVal != 0 ? number_format($profitVal, 1).'%' : '' }}" autocomplete="off" title="Profit %"></td>
    {{-- Disc % --}}
    <td class="px-0" style="width:48px; min-width:48px;" data-col-key="disc_percent"><input type="number" step="0.01" min="0" max="100" name="items[{{ $index }}][disc_percent]" value="{{ $discPercentVal }}" class="form-control form-control-sm pinv-disc-percent text-right px-1" autocomplete="off" placeholder="0%"></td>
    {{-- Disc Amt --}}
    <td class="px-1" style="width:70px; min-width:70px;" data-col-key="disc_amt"><input type="number" step="0.01" min="0" name="items[{{ $index }}][disc_amount]" value="{{ $discAmountVal }}" class="form-control form-control-sm pinv-disc-amount text-right px-1" autocomplete="off"></td>
    {{-- GST % --}}
    <td class="px-0 {{ !($pinvBranchGst ?? true) ? 'd-none' : '' }}" style="width:45px; min-width:45px;" data-col-key="gst_percent"><input type="number" step="0.01" readonly tabindex="-1" name="items[{{ $index }}][gst_percent]" value="{{ $gstPercentVal }}" class="form-control form-control-sm pinv-gst bg-light text-right px-1" autocomplete="off" placeholder="0%" title="GST % (Read-only)"></td>
    {{-- GST Tax Amt --}}
    <td class="px-1 {{ !($pinvBranchGst ?? true) ? 'd-none' : '' }}" style="width:75px; min-width:75px;" data-col-key="gst_amt"><input type="number" step="0.01" readonly tabindex="-1" name="items[{{ $index }}][gst_tax_amount]" value="{{ $gstTaxAmtVal }}" class="form-control form-control-sm pinv-gst-amt bg-light text-right px-1" autocomplete="off" title="GST Tax Amount (Read-only)"></td>
    {{-- Net Amount --}}
    <td class="px-1 text-right align-middle font-weight-bold text-success pinv-row-net" style="width:85px; min-width:85px; font-size:0.84rem;" data-col-key="net_amt">{{ $netAmtVal }}</td>
    {{-- Remove --}}
    <td class="px-0 text-center align-middle" style="width:32px; min-width:32px;" data-col-key="actions">
        <button type="button"
                class="btn btn-xs {{ $minQty > 0 ? 'btn-outline-secondary disabled' : 'btn-outline-danger' }} pinv-remove-row"
                {{ $minQty > 0 ? 'data-locked=1' : '' }}
                data-min-qty="{{ (int)$minQty }}"
                title="{{ $minQty > 0 ? 'Cannot remove: ' . (int)$soldQty . ' unit(s) already sold from this invoice' : 'Remove row' }}"
                tabindex="-1">
            <i class="fas fa-times"></i>
        </button>
    </td>
</tr>
