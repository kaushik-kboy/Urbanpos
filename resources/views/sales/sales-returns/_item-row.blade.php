@php
    $rowId = $index ?? 0;
    $itemId = data_get($line, 'item_id');
    $expDate = data_get($line, 'exp_date');
    if ($expDate instanceof \DateTimeInterface) {
        $expDate = $expDate->format('Y-m-d');
    }
    $qty = data_get($line, 'qty', '');
    $sellPrice = data_get($line, 'sell_price', '');
    $mrp = data_get($line, 'mrp', '');
    $discPercent = data_get($line, 'disc_percent', 0);
    $discAmount = data_get($line, 'disc_amount', 0);
    $gstPercent = data_get($line, 'gst_percent', 0);
    $netAmount = data_get($line, 'net_amount', 0);

    // Resolve item for display
    $resolvedItem = $itemId ? \App\Models\Item::find($itemId) : null;
    $itemCode = $resolvedItem ? ($resolvedItem->item_code ?: ($resolvedItem->ean_upc_code ?: '')) : (data_get($line, 'code') ?: '');
    $itemDesc = $resolvedItem ? ($resolvedItem->name . ($resolvedItem->item_code ? ' [' . $resolvedItem->item_code . ']' : '')) : '';
@endphp
<tr class="sr-item-row" data-row-index="{{ $rowId }}">
    {{-- Code / Barcode --}}
    <td style="min-width: 115px;" data-col-key="code">
        <input type="text"
               class="form-control form-control-sm sr-item-code font-weight-bold"
               value="{{ $rowId === '__INDEX__' ? '' : $itemCode }}"
               autocomplete="off"
               placeholder="Code / Barcode"
               title="Enter item code or barcode">
    </td>
    @php
        $lineBillId = data_get($line, 'sales_bill_id');
        $lineBillNo = data_get($line, 'bill_number') ?: (data_get($line, 'salesBill') ? data_get($line, 'salesBill')->bill_number : ($lineBillId ? \App\Models\SalesBill::where('id', $lineBillId)->value('bill_number') : null));
        $lineBillDate = data_get($line, 'bill_date');
    @endphp
    {{-- Description (readonly, auto-filled) --}}
    <td style="min-width: 220px;" data-col-key="item">
        <input type="text"
               class="form-control form-control-sm sr-item-desc bg-light text-truncate"
               readonly
               tabindex="-1"
               value="{{ $rowId === '__INDEX__' ? '' : $itemDesc }}"
               placeholder="Product Description">
        <div class="sr-bill-badge-wrapper mt-1" style="{{ $lineBillNo ? '' : 'display:none;' }}">
            <span class="badge badge-info font-weight-normal sr-bill-badge" style="font-size: 11px;">
                <i class="fas fa-file-invoice mr-1"></i><span class="sr-bill-badge-text">{{ $lineBillNo ? "Bill #{$lineBillNo}" . ($lineBillDate ? " ({$lineBillDate})" : "") : "" }}</span>
            </span>
        </div>
        <input type="hidden"
               name="items[{{ $rowId }}][item_id]"
               class="sr-item-select"
               value="{{ $rowId === '__INDEX__' ? '' : $itemId }}">
        <input type="hidden"
               name="items[{{ $rowId }}][sales_bill_id]"
               class="sr-item-bill-id"
               value="{{ $rowId === '__INDEX__' ? '' : $lineBillId }}">
        <input type="hidden"
               name="items[{{ $rowId }}][sales_bill_item_id]"
               class="sr-item-bill-item-id"
               value="{{ $rowId === '__INDEX__' ? '' : data_get($line, 'sales_bill_item_id') }}">
        <input type="hidden"
               name="items[{{ $rowId }}][batch_no]"
               class="sr-item-batch-no"
               value="{{ $rowId === '__INDEX__' ? '' : data_get($line, 'batch_no') }}">
    </td>
    {{-- Exp Date --}}
    <td style="width: 135px;" class="d-none" data-col-key="expiry" title="Expiry date (Read-only)">
        <input type="date" name="items[{{ $rowId }}][exp_date]"
               value="{{ $rowId === '__INDEX__' ? '' : $expDate }}"
               data-original-exp="{{ $rowId === '__INDEX__' ? '' : $expDate }}"
               class="form-control form-control-sm sr-exp-date bg-light"
               style="pointer-events: none;"
               readonly tabindex="-1"
               title="Expiry date (Read-only)">
    </td>
    {{-- Qty --}}
    <td style="width: 100px;" data-col-key="qty">
        <input type="number" step="0.001" min="0"
               name="items[{{ $rowId }}][qty]"
               value="{{ $rowId === '__INDEX__' ? '' : $qty }}"
               data-original-qty="{{ data_get($line, 'original_qty', '') }}"
               data-returned-qty="{{ data_get($line, 'already_returned_qty', data_get($line, 'already_returned', 0)) }}"
               data-remaining-qty="{{ data_get($line, 'remaining_qty', '') }}"
               class="form-control form-control-sm text-right sr-qty font-weight-bold"
               placeholder="Qty" autocomplete="off">
        <small class="text-muted d-block text-right sr-max-qty-label" style="font-size: 10px;"></small>
        <div class="sr-qty-error-msg text-danger font-weight-bold mt-1 text-right" style="font-size: 10px; line-height: 1.1; display: none;"></div>
    </td>
    {{-- Sell Price --}}
    <td style="width: 110px;" data-col-key="sell_price">
        <input type="number" step="0.01" min="0"
               name="items[{{ $rowId }}][sell_price]"
               value="{{ $rowId === '__INDEX__' ? '' : $sellPrice }}"
               class="form-control form-control-sm text-right sr-price bg-light"
               placeholder="0.00" autocomplete="off"
               readonly tabindex="-1">
    </td>
    {{-- MRP --}}
    <td style="width: 100px;" data-col-key="mrp">
        <input type="number" step="0.01" min="0"
               name="items[{{ $rowId }}][mrp]"
               value="{{ $rowId === '__INDEX__' ? '' : $mrp }}"
               class="form-control form-control-sm text-right sr-mrp bg-light"
               placeholder="0.00" autocomplete="off"
               readonly tabindex="-1">
    </td>
    {{-- Disc % --}}
    <td style="width: 85px;" data-col-key="disc_percent">
        <input type="number" step="0.01" min="0" max="100"
               name="items[{{ $rowId }}][disc_percent]"
               value="{{ $rowId === '__INDEX__' ? '' : $discPercent }}"
               class="form-control form-control-sm text-right sr-disc-percent"
               placeholder="0" autocomplete="off">
    </td>
    {{-- Disc Amt --}}
    <td style="width: 100px;" data-col-key="disc_amt">
        <input type="number" step="0.01" min="0"
               name="items[{{ $rowId }}][disc_amount]"
               value="{{ $rowId === '__INDEX__' ? '' : $discAmount }}"
               class="form-control form-control-sm text-right sr-disc-amount"
               placeholder="0.00" autocomplete="off">
    </td>
    {{-- GST % --}}
    <td style="width: 75px;" class="{{ !($srBranchGst ?? true) ? 'd-none' : '' }}" data-col-key="gst_percent">
        <input type="number" step="0.01" min="0"
               name="items[{{ $rowId }}][gst_percent]"
               value="{{ $rowId === '__INDEX__' ? '' : $gstPercent }}"
               class="form-control form-control-sm text-right sr-gst-percent bg-light"
               placeholder="0" autocomplete="off"
               readonly tabindex="-1">
    </td>
    {{-- Net Amount --}}
    <td class="text-right align-middle font-weight-bold text-dark" style="width: 115px;" data-col-key="net_amt">
        ₹<span class="sr-net-amount">{{ $rowId === '__INDEX__' ? '0.00' : number_format((float) $netAmount, 2) }}</span>
    </td>
    {{-- Remove --}}
    <td class="text-center align-middle" style="width: 40px;" data-col-key="actions">
        <button type="button" class="btn btn-xs btn-outline-danger sr-row-remove" title="Remove row">
            <i class="fas fa-times"></i>
        </button>
    </td>
</tr>
