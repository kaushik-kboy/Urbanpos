@php
    $line = isset($line) ? (is_array($line) ? (object) $line : $line) : null;
    $selectedItemId = $line->item_id ?? null;
    $selectedItem = null;
    if ($selectedItemId) {
        $selectedItem = \App\Models\Item::find($selectedItemId);
    }
    $itemCodeVal = $selectedItem ? ($selectedItem->item_code ?: ($selectedItem->ean_upc_code ?: '')) : (data_get($line, 'code') ?: '');
    $selectedItemName = $selectedItem ? ($selectedItem->name . ($selectedItem->item_code ? ' ['.$selectedItem->item_code.']' : '')) : '';
    $expDateVal = '';
    if (!empty($line->exp_date)) {
        try {
            $expDateVal = \Carbon\Carbon::parse($line->exp_date)->format('d-m-Y');
        } catch (\Throwable) {
            $expDateVal = (string) $line->exp_date;
        }
    }
    $qtyVal = isset($line->qty) && $line->qty != 0 ? (int)$line->qty : '';
    $batchNoVal = data_get($line, 'batch_no', '');
    $computedAvail = null;
    $resolvedFromBranchId = $fromBranchId ?? ($selectedFromBranch ?? (isset($transfer) ? ($transfer->from_branch_id ?? null) : null));
    $isDispatchedTransfer = isset($transfer) && ($transfer->status ?? null) === 'Dispatched' && (int) $resolvedFromBranchId === (int) ($transfer->from_branch_id ?? 0);
    if ($selectedItemId && $resolvedFromBranchId) {
        $normExp = null;
        if (!empty($line->exp_date)) {
            try {
                $normExp = \Carbon\Carbon::parse(str_replace('/', '-', (string) $line->exp_date))->format('Y-m-d');
            } catch (\Throwable) {
                $normExp = null;
            }
        }
        $lineMrpKey = number_format((float) (isset($line->mrp) && (float) $line->mrp > 0 ? $line->mrp : ($selectedItem?->mrp ?? 0)), 2, '.', '');
        $bKey = (int) $selectedItemId . '|' . trim((string) $batchNoVal) . '|' . ($normExp ?? '') . '|' . $lineMrpKey;

        if ($batchNoVal !== '' || $normExp !== null) {
            $bStock = app(\App\Services\Inventory\BatchStockService::class)->getBatchStock(
                (int) $selectedItemId,
                (int) $resolvedFromBranchId,
                (string) $batchNoVal,
                $normExp,
                isset($line->mrp) && (float) $line->mrp > 0 ? (float) $line->mrp : null
            );
            if ($bStock !== null) {
                $computedAvail = (float) ($bStock['remaining_qty'] ?? 0);
                if ($isDispatchedTransfer) {
                    $computedAvail += (float) ($editReservedByBatch[$bKey] ?? ($editReservedByItem[(int) $selectedItemId] ?? 0));
                }
            }
        }
        if ($computedAvail === null) {
            $computedAvail = (float) (\App\Models\ItemStock::where('item_id', (int) $selectedItemId)
                ->where('branch_id', (int) $resolvedFromBranchId)
                ->value('quantity') ?? 0);
            if ($isDispatchedTransfer) {
                $computedAvail += (float) ($editReservedByItem[(int) $selectedItemId] ?? 0);
            }
        }
    }
    if ($computedAvail === null) {
        $computedAvail = data_get($line, 'available_qty', 0);
    }
    $availableVal = (string) ((int) round((float) $computedAvail));
    $mrpVal = isset($line->mrp) && (float)$line->mrp > 0 
        ? number_format((float)$line->mrp, 2, '.', '') 
        : ($selectedItem ? number_format((float)$selectedItem->mrp, 2, '.', '') : '0.00');
    $sellPriceVal = isset($line->sell_price) && (float)$line->sell_price > 0 
        ? number_format((float)$line->sell_price, 2, '.', '') 
        : ($mrpVal > 0 ? $mrpVal : ($selectedItem ? number_format((float)($selectedItem->sell_price ?: 0), 2, '.', '') : '0.00'));
    $unitCostVal = isset($line->unit_cost) && (float)$line->unit_cost > 0 
        ? number_format((float)$line->unit_cost, 2, '.', '') 
        : ($selectedItem ? number_format((float)($selectedItem->cost_price ?: ($selectedItem->landing_cost ?: ($selectedItem->sell_price ?: 0))), 2, '.', '') : '0.00');
    $amountVal = (is_numeric($qtyVal) && is_numeric($unitCostVal)) ? number_format((float)$qtyVal * (float)$unitCostVal, 2, '.', '') : '0.00';
@endphp
<tr class="item-row" data-row="{{ $index }}">
    <td class="text-center align-middle bg-light" data-col-key="seq">
        <span class="row-sno font-weight-bold">{{ is_numeric($index) ? $index + 1 : '__SNO__' }}</span>
    </td>
    <td style="min-width: 140px;" data-col-key="code">
        <input type="text"
               class="form-control form-control-sm item-code-input font-weight-bold"
               placeholder="Code / Barcode"
               value="{{ $itemCodeVal }}"
               autocomplete="off"
               title="Enter item code, scan barcode, or press Tab/Enter/F2 to search">
    </td>
    <td style="min-width: 240px;" data-col-key="item">
        <input type="text"
               class="form-control form-control-sm item-desc-input bg-light font-weight-bold text-truncate"
               readonly
               tabindex="-1"
               value="{{ $selectedItemName }}"
               placeholder="Product Description (auto-filled)"
               title="Product description (Click or F2 to search item)">
        <input type="hidden"
               name="items[{{ $index }}][item_id]"
               class="item-id-input item-select"
               value="{{ $selectedItemId }}">
        <input type="hidden"
               name="items[{{ $index }}][batch_no]"
               class="item-batch-no"
               value="{{ $batchNoVal }}">
        <input type="hidden"
               name="items[{{ $index }}][sell_price]"
               class="item-sell-price"
               value="{{ $sellPriceVal }}">
    </td>
    <td style="width: 150px;" data-col-key="expiry" title="Expiry date (Read-only)">
        <div class="input-group input-group-sm">
            <input type="text"
               name="items[{{ $index }}][exp_date]"
               value="{{ $expDateVal }}"
               data-original-exp="{{ $expDateVal }}"
               readonly
               tabindex="-1"
               style="pointer-events: none;"
               class="form-control form-control-sm item-exp-date text-center font-weight-bold bg-light"
               placeholder="DD/MM/YYYY"
               autocomplete="off"
               title="Expiry Date (Read-only)">
            <div class="input-group-append st-batch-btn-wrap {{ empty($batchNoVal) ? 'd-none' : '' }}" style="pointer-events: auto;">
                <button type="button" tabindex="-1" class="btn btn-warning btn-xs st-btn-choose-batch px-2 font-weight-bold" title="{{ $batchNoVal ? 'Batch: '.$batchNoVal.' (Click to choose/change batch)' : 'Multiple batches available! Click to choose batch' }}">
                    <i class="fas fa-layer-group mr-1"></i><span class="st-batch-badge-text item-batch-text">{{ $batchNoVal ?: 'Batch' }}</span>
                </button>
            </div>
        </div>
    </td>
    <td style="min-width: 95px;" data-col-key="available">
        <input type="text" name="items[{{ $index }}][available_qty]" class="form-control form-control-sm item-available text-right bg-light" value="{{ $availableVal }}" readonly tabindex="-1">
    </td>
    <td style="min-width: 120px;" data-col-key="qty">
        <div class="input-group input-group-sm st-qty-group">
            <div class="input-group-prepend">
                <button type="button" tabindex="-1" class="btn btn-outline-secondary px-1 st-qty-dec font-weight-bold" title="Decrease Qty (-)">-</button>
            </div>
            <input type="number"
                   step="1"
                   min="1"
                   name="items[{{ $index }}][qty]"
                   value="{{ $qtyVal }}"
                   class="form-control form-control-sm item-qty text-center font-weight-bold px-1"
                   placeholder="0"
                   onkeypress="return event.charCode >= 48 && event.charCode <= 57">
            <div class="input-group-append">
                <button type="button" tabindex="-1" class="btn btn-outline-secondary px-1 st-qty-inc font-weight-bold" title="Increase Qty (+)">+</button>
            </div>
        </div>
    </td>
    <td style="min-width: 105px;" data-col-key="mrp">
        <input type="number"
               step="0.01"
               min="0"
               name="items[{{ $index }}][mrp]"
               value="{{ $mrpVal }}"
               class="form-control form-control-sm item-mrp text-right font-weight-bold"
               placeholder="0.00"
               title="MRP (₹)">
    </td>
    <td style="min-width: 105px;" data-col-key="unit_cost">
        <input type="number"
               step="0.01"
               min="0"
               name="items[{{ $index }}][unit_cost]"
               value="{{ $unitCostVal }}"
               class="form-control form-control-sm item-cost text-right bg-light"
               placeholder="0.00"
               readonly
               tabindex="-1"
               title="Unit Cost (₹)">
    </td>
    <td style="min-width: 115px;" data-col-key="amount">
        <input type="text"
               class="form-control form-control-sm item-amount text-right bg-light font-weight-bold text-success"
               value="{{ $amountVal }}"
               placeholder="0.00"
               readonly
               tabindex="-1"
               title="Amount (₹)">
    </td>
    <td class="text-center align-middle" style="width: 45px;" data-col-key="actions">
        <button type="button" class="btn btn-xs btn-outline-danger row-remove" title="Delete row">
            <i class="fas fa-trash-alt"></i>
        </button>
    </td>
</tr>
