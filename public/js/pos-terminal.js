/**
 * UrbanPOS High-Speed Retail POS Terminal Engine
 */

(function() {
    'use strict';

    // State
    const state = {
        cart: [],
        customer_id: null,
        customer_pet_id: null,
        branch_id: (typeof window !== 'undefined' && window.CURRENT_USER_BRANCH_ID) ? parseInt(window.CURRENT_USER_BRANCH_ID, 10) : null,
        invoice_type: 'Retail Invoice',
        sales_type: '',
        purchase_type: 'Local',
        fulfillment: '',
        delivery_type: '',
        bill_discount: 0,
        customer_coupon_id: null,
        coupon_discount: 0,
        coupon_code: '',
        tender_mode: null, // Cash, UPI, Card, Split, Credit (No default mode)
        split_payments: {
            cash: 0,
            card: 0,
            wallet: 0,
            credit: 0,
            wallet_type: 'GPAY'
        },
        cash_received: 0,
        last_scan_time: 0,
        last_scan_code: '',
        held_bills: [],
        last_added_idx: -1
    };

    function formatDmyDate(val) {
        if (!val) return '';
        const str = String(val).trim().substring(0, 10);
        const m = str.match(/^(\d{4})[-/.](\d{1,2})[-/.](\d{1,2})$/);
        if (m) {
            const pad = n => String(n).padStart(2, '0');
            return `${pad(m[3])}-${pad(m[2])}-${m[1]}`;
        }
        const m2 = str.match(/^(\d{1,2})[-/.](\d{1,2})[-/.](\d{4})$/);
        if (m2) {
            const pad = n => String(n).padStart(2, '0');
            return `${pad(m2[1])}-${pad(m2[2])}-${m2[3]}`;
        }
        return str;
    }

    function isAllowNegative(val) {
        return val === true || val === 1 || val === '1' || val === 'true';
    }

    function getNearExpiryBadgeHtml(expDate) {
        if (!expDate) return '';
        const expStr = String(expDate).substring(0, 10);
        if (!/^\d{4}-\d{2}-\d{2}$/.test(expStr)) return '';
        const today = new Date();
        today.setHours(0, 0, 0, 0);
        const parts = expStr.split('-');
        const exp = new Date(parseInt(parts[0], 10), parseInt(parts[1], 10) - 1, parseInt(parts[2], 10));
        const diffDays = Math.round((exp.getTime() - today.getTime()) / 86400000);
        if (diffDays >= 0 && diffDays <= 60) {
            return `<span class="badge badge-warning text-dark ml-1 small font-weight-bold" title="Expires in ${diffDays} day(s) — Recommend selling first (FEFO)"><i class="fas fa-clock mr-1"></i>NEAR EXPIRY (${diffDays}d)</span>`;
        }
        return '';
    }

    function getItemStock(item) {
        if (!item) return null;
        if (item.batch_stock !== undefined && item.batch_stock !== null && item.batch_stock !== '') {
            return parseFloat(item.batch_stock);
        }
        if (item.stock !== undefined && item.stock !== null && item.stock !== '') {
            return parseFloat(item.stock);
        }
        if (item.current_stock !== undefined && item.current_stock !== null && item.current_stock !== '') {
            return parseFloat(item.current_stock);
        }
        return null;
    }

    function isItemStockExceeded(item, requestedQty, excludeRowIdx = -1) {
        if (!item || item.is_service || ['Service', 'Service Component', 'Service Item', 'Non-Inventory'].includes(item.product_type)) return false;
        const stock = getItemStock(item);
        if (stock === null || isNaN(stock)) return false;
        const reqQty = parseFloat(requestedQty) || 0;
        if (stock <= 0) return true; // Zero or negative physical stock is strictly blocked in POS

        const hasBatch = !!(item.batch_no || item.exp_date || (item.batch_stock !== undefined && item.batch_stock !== null && item.batch_stock !== ''));
        // Physical batch lots can never allow negative stock under any condition
        const allowNeg = hasBatch ? false : isAllowNegative(item.allow_negative_stock);
        if (allowNeg) return false;

        const otherRowsQty = getTotalCartQtyForItem(item, excludeRowIdx, item.batch_no || null, item.exp_date || null, item.mrp || null);
        const totalReq = otherRowsQty + reqQty;
        return totalReq > (stock + 0.0001);
    }

    function getActiveBranchId() {
        return state.branch_id || (typeof window !== 'undefined' && window.CURRENT_USER_BRANCH_ID) || '';
    }

    // Audio Feedback Generator using Web Audio API
    const sound = {
        ctx: null,
        init() {
            if (!this.ctx && (window.AudioContext || window.webkitAudioContext)) {
                this.ctx = new (window.AudioContext || window.webkitAudioContext)();
            }
        },
        beep(freq = 1800, duration = 0.08, type = 'sine') {
            try {
                this.init();
                if (!this.ctx) return;
                const osc = this.ctx.createOscillator();
                const gain = this.ctx.createGain();
                osc.type = type;
                osc.frequency.setValueAtTime(freq, this.ctx.currentTime);
                gain.gain.setValueAtTime(0.12, this.ctx.currentTime);
                gain.gain.exponentialRampToValueAtTime(0.001, this.ctx.currentTime + duration);
                osc.connect(gain);
                gain.connect(this.ctx.destination);
                osc.start();
                osc.stop(this.ctx.currentTime + duration);
            } catch (e) {
                // Ignore audio errors
            }
        },
        success() {
            this.beep(880, 0.06);
            setTimeout(() => this.beep(1760, 0.1), 70);
        },
        error() {
            this.beep(300, 0.15, 'sawtooth');
        }
    };

    // DOM Elements
    let scanInput, searchResults, cartTableBody, emptyCartNotice;
    let subtotalEl, discountEl, gstEl, roundOffEl, grandTotalEl;
    let cashReceivedInput, changeDueEl, payBtn, itemsCountBadge;

    document.addEventListener('DOMContentLoaded', () => {
        initDOMElements();
        initState();
        initCustomerLogic();
        setupEventListeners();
        setupKeyboardShortcuts();
        loadHeldBills();
        renderCart();
        initPosItemSearchModal();
        focusScanner();
    });

    function initDOMElements() {
        scanInput = document.getElementById('posScanInput');
        searchResults = document.getElementById('posSearchResults');
        cartTableBody = document.getElementById('posCartBody');
        emptyCartNotice = document.getElementById('posEmptyCart');
        subtotalEl = document.getElementById('posSubtotal');
        discountEl = document.getElementById('posDiscount');
        gstEl = document.getElementById('posGst');
        roundOffEl = document.getElementById('posRoundOff');
        grandTotalEl = document.getElementById('posGrandTotal');
        cashReceivedInput = document.getElementById('posCashReceived');
        changeDueEl = document.getElementById('posChangeDue');
        payBtn = document.getElementById('posPayBtn');
        itemsCountBadge = document.getElementById('posItemsCountBadge');
    }

    function initState() {
        const branchSelectVal = document.getElementById('posBranchSelect')?.value;
        state.branch_id = branchSelectVal ? parseInt(branchSelectVal, 10) : ((typeof window !== 'undefined' && window.CURRENT_USER_BRANCH_ID) ? parseInt(window.CURRENT_USER_BRANCH_ID, 10) : null);
        if (window.INITIAL_CUSTOMER && window.INITIAL_CUSTOMER.id) {
            state.customer_id = window.INITIAL_CUSTOMER.id;
            state.customer = window.INITIAL_CUSTOMER;
            const initPetId = $('#posTaggedPetId').val();
            state.customer_pet_id = initPetId ? parseInt(initPetId, 10) : null;
            // Sales Bill Type is branch-wise (Retail, Spa, Home, etc.), not customer tax type
        } else {
            state.customer_id = null;
            state.customer = null;
            state.customer_pet_id = null;
        }

        const initFulfillment = window.EDIT_BILL?.fulfillment || window.EDIT_BILL?.delivery_type || $('#posFulfillmentSelect').val() || '';
        state.fulfillment = initFulfillment;
        state.delivery_type = initFulfillment;
        if (initFulfillment && $('#posFulfillmentSelect').length) {
            $('#posFulfillmentSelect').val(initFulfillment);
        }

        const initSalesType = window.EDIT_BILL?.sales_type || $('#posSalesTypeSelect').val() || '';
        setSalesType(initSalesType);

        const initPurchaseType = window.EDIT_BILL?.purchase_type || $('#posPurchaseTypeSelect').val() || window.INITIAL_CUSTOMER?.purchase_type || 'Local';
        setPurchaseType(initPurchaseType);

        if (window.EDIT_BILL) {
            state.edit_id = window.EDIT_BILL.id;
            state.customer_id = window.EDIT_BILL.customer_id;
            if (window.EDIT_BILL.customer) {
                state.customer = window.EDIT_BILL.customer;
            }
            state.customer_pet_id = window.EDIT_BILL.customer_pet_id || null;
            if (state.customer_pet_id) $('#posTaggedPetId').val(state.customer_pet_id);
            state.invoice_type = window.EDIT_BILL.invoice_type || 'Retail Invoice';
            state.sales_type = window.EDIT_BILL.sales_type || '';
            setSalesType(state.sales_type);
            state.purchase_type = window.EDIT_BILL.purchase_type || 'Local';
            setPurchaseType(state.purchase_type);
            const billFulfillment = window.EDIT_BILL.fulfillment || window.EDIT_BILL.delivery_type || '';
            state.fulfillment = billFulfillment;
            state.delivery_type = billFulfillment;
            if (billFulfillment && $('#posFulfillmentSelect').length) {
                $('#posFulfillmentSelect').val(billFulfillment);
            }

            // Point 2 & 3: Bill discount and remarks initialization
            state.bill_discount = window.EDIT_BILL.bill_discount ? parseFloat(window.EDIT_BILL.bill_discount) : 0;
            if ($('#posBillDiscount').length && state.bill_discount > 0) {
                $('#posBillDiscount').val(state.bill_discount);
            }
            if ($('#posRemarks').length && window.EDIT_BILL.remarks) {
                $('#posRemarks').val(window.EDIT_BILL.remarks);
            }

            // Point 7: Customer can NEVER be changed on edit in POS
            $('#posCustomerSelect').prop('disabled', true);
            $('#posEditCustomerBtn').prop('disabled', true).hide();
            $('#posCustomerSearchWrapper .select2-container').css('pointer-events', 'none');

            // Point 6: POS View Mode handling
            if (window.IS_VIEW_ONLY) {
                if (scanInput) {
                    scanInput.disabled = true;
                    scanInput.placeholder = 'View-Only Mode: Reading Bill #' + (window.EDIT_BILL.bill_number || '');
                }
                $('#pos-btn-item-lookup, #posHoldBtn, #posRecallBtn, #posClearBtn').prop('disabled', true);
                $('#posBillDiscount, #posRemarks, #posSalesTypeSelect, #posFulfillmentSelect, #posBillerSelect, #posBranchSelect, #posCustAddressSelect').prop('disabled', true);
                $('.pos-tender-btn').prop('disabled', true);
            }

            // Restore Tender Mode & Payment Breakdown (Task 3: Split and Single Tenders)
            const billPayments = window.EDIT_BILL.payments || [];
            const billPaymentType = (window.EDIT_BILL.payment_type || '').toLowerCase();
            const isSplitPayment = billPaymentType === 'split' || billPayments.length > 1;

            if (isSplitPayment) {
                state.tender_mode = 'Split';
                state.split_payments = { cash: 0, card: 0, wallet: 0, credit: 0, wallet_type: 'UPI' };
                
                billPayments.forEach(p => {
                    const tenderName = (p.tender_type?.name || p.tender_type?.type || '').toLowerCase();
                    const amt = parseFloat(p.amount) || 0;
                    if (tenderName.includes('cash')) {
                        state.split_payments.cash += amt;
                    } else if (tenderName.includes('card')) {
                        state.split_payments.card += amt;
                    } else if (tenderName.includes('credit')) {
                        state.split_payments.credit += amt;
                    } else {
                        state.split_payments.wallet += amt;
                        if (p.tender_type?.name) {
                            state.split_payments.wallet_type = p.tender_type.name;
                        }
                    }
                });

                $('.pos-tender-btn').removeClass('active');
                $('.pos-tender-btn[data-mode="Split"]').addClass('active');
                $('#posCashSection, #posUpiSection, #posCreditSection').hide();
                $('#posSplitSection').show();
                updateSplitPreviewUI();

                if (window.IS_VIEW_ONLY) {
                    $('#posEditSplitBtn').hide();
                }
            } else if (billPayments.length === 1) {
                const singleP = billPayments[0];
                const tenderName = singleP.tender_type?.name || window.EDIT_BILL.payment_type || 'Cash';
                state.tender_mode = tenderName;
                state.cash_received = parseFloat(singleP.amount) || 0;
                if (cashReceivedInput) cashReceivedInput.value = state.cash_received;
                
                $('.pos-tender-btn').removeClass('active');
                $(`.pos-tender-btn[data-mode="${tenderName}"]`).addClass('active');
            } else if (window.EDIT_BILL.payment_type) {
                state.tender_mode = window.EDIT_BILL.payment_type;
                $('.pos-tender-btn').removeClass('active');
                $(`.pos-tender-btn[data-mode="${window.EDIT_BILL.payment_type}"]`).addClass('active');
            }

            if (!isSplitPayment) {
                state.cash_received = billPayments.length > 0 ? parseFloat(billPayments[0].amount) : 0;
                if (cashReceivedInput) cashReceivedInput.value = state.cash_received;
            }
            
            if (window.EDIT_BILL.items && window.EDIT_BILL.items.length > 0) {
                state.cart = window.EDIT_BILL.items.map(i => ({
                    id: i.item_id,
                    name: i.item ? i.item.name : 'Unknown Item',
                    code: i.item ? (i.item.item_code || i.item.ean_upc_code || '') : '',
                    batch_no: i.batch_no || '',
                    exp_date: i.exp_date ? (typeof i.exp_date === 'string' ? i.exp_date.substring(0, 10) : '') : '',
                    sell_price: parseFloat(i.sell_price) || 0,
                    mrp: parseFloat(i.mrp) || 0,
                    qty: parseFloat(i.qty) || 1,
                    gst_percent: i.item && i.item.gst_tax ? parseFloat(i.item.gst_tax.percentage || i.item.gst_tax.igst || 0) : 0,
                    disc_percent: parseFloat(i.disc_percent) || 0,
                    disc_amount: parseFloat(i.disc_amount) || 0,
                    allow_negative_stock: i.item ? (i.item.allow_negative_stock ? 1 : 0) : 0,
                    stock: (parseFloat(i.stock) || 0),
                    batch_stock: (parseFloat(i.batch_stock) || 0)
                }));
            } else if (parseFloat(window.EDIT_BILL.total) > 0) {
                // Point 1: Handle legacy/migrated bills without items safely
                state.cart = [{
                    id: 0,
                    name: 'Sales Items (Migrated Bill #' + (window.EDIT_BILL.bill_number || '') + ')',
                    code: 'MIGRATED',
                    batch_no: '',
                    exp_date: '',
                    sell_price: parseFloat(window.EDIT_BILL.total) || 0,
                    mrp: parseFloat(window.EDIT_BILL.total) || 0,
                    qty: parseFloat(window.EDIT_BILL.total_qty) || 1,
                    gst_percent: 0,
                    disc_percent: 0,
                    disc_amount: 0,
                    allow_negative_stock: 1,
                    stock: 1,
                    batch_stock: 1
                }];
            }
            
            // Re-render UI pieces on load
            setTimeout(() => {
                if (document.getElementById('posBranchSelect')) document.getElementById('posBranchSelect').value = window.EDIT_BILL.branch_id || state.branch_id;
                renderCart();
            }, 200);
        }
    }

    // Check and strictly enforce that all previous cart items have filled Qty before advancing
    function checkAndEnforceUnfilledQty(allowIdx = null) {
        const unfilledIdx = state.cart.findIndex((c, i) => i !== allowIdx && (c.qty === '' || c.qty === null || c.qty === undefined || isNaN(parseFloat(c.qty)) || parseFloat(c.qty) <= 0));
        if (unfilledIdx !== -1) {
            const it = state.cart[unfilledIdx];
            showNotification(`Please enter quantity for "${it.name}" before proceeding.`, 'danger');
            if (typeof sound !== 'undefined' && sound.error) sound.error();
            focusRowQty(unfilledIdx);
            const $cell = $(`.pos-row-qty[data-idx="${unfilledIdx}"]`);
            const $inp = $cell.find('input');
            if ($inp.length) {
                $inp.addClass('is-invalid border-danger text-danger bg-warning-light');
                $inp.focus().select();
            }
            return false;
        }
        return true;
    }
    window.posCheckUnfilledQty = checkAndEnforceUnfilledQty;

    // Focus Qty field helper - ensures input is rendered, focused, selected and scrolled into view
    function focusRowQty(idx) {
        if (idx === undefined || idx === null || isNaN(idx) || !state.cart[idx]) {
            idx = state.last_added_idx >= 0 ? state.last_added_idx : (state.cart.length - 1);
            if (idx < 0 || !state.cart[idx]) return;
        }
        window._posLastItemSelectTime = Date.now();
        window._posLastActiveRowIdx = idx;
        openQuantityInput(idx);
        const $cell = $(`.pos-row-qty[data-idx="${idx}"]`);
        const $inp = $cell.find('input');
        if ($inp.length) {
            if (document.activeElement && document.activeElement !== $inp[0]) {
                document.activeElement.blur();
            }
            $inp[0].focus();
            $inp[0].select();
            const row = $cell.closest('tr')[0];
            if (row && typeof row.scrollIntoView === 'function') {
                row.scrollIntoView({ block: 'nearest' });
            }
        }
    }
    window.posFocusRowQty = focusRowQty;

    // Helper: commit any open inputs in other rows before opening a new input
    function commitAllOtherOpenInputs(keepIdx) {
        if (!cartTableBody) return;
        $(cartTableBody).find('input.pos-row-input').each(function () {
            const otherIdx = parseInt($(this).data('idx'), 10);
            if (!isNaN(otherIdx) && otherIdx !== keepIdx) {
                const $otherCell = $(this).closest('td');
                const otherItem = state.cart[otherIdx];
                if (!otherItem) return;

                if ($otherCell.hasClass('pos-row-qty')) {
                    const rawVal = $(this).val().trim();
                    const val = parseInt(rawVal.replace(/[^\d]/g, ''), 10);
                    if (!isNaN(val) && val > 0 && !isItemStockExceeded(otherItem, val, otherIdx)) {
                        otherItem.qty = val;
                        $otherCell.text(val);
                        recalculateRow(otherIdx, 'qty');
                    } else if (otherItem.qty && !isNaN(parseInt(otherItem.qty, 10)) && parseInt(otherItem.qty, 10) > 0) {
                        $otherCell.text(parseInt(otherItem.qty, 10));
                    } else {
                        $otherCell.html('<span class="text-danger font-weight-bold">Qty</span>');
                    }
                } else if ($otherCell.hasClass('pos-row-sell-price')) {
                    const val = parseFloat($(this).val()) || otherItem.sell_price || 0;
                    otherItem.sell_price = Math.max(0, val);
                    $otherCell.text('₹ ' + (otherItem.sell_price || 0).toFixed(2));
                    recalculateRow(otherIdx, 'base');
                } else if ($otherCell.hasClass('pos-row-disc-pct')) {
                    const val = parseFloat($(this).val()) || 0;
                    otherItem.disc_percent = Math.min(100, Math.max(0, val));
                    const disp = otherItem.disc_percent > 0 ? (otherItem.disc_percent % 1 === 0 ? otherItem.disc_percent : otherItem.disc_percent.toFixed(2)) + '%' : '0%';
                    $otherCell.text(disp);
                    recalculateRow(otherIdx, 'percent');
                } else if ($otherCell.hasClass('pos-row-disc-amt')) {
                    const val = parseFloat($(this).val()) || 0;
                    otherItem.disc_amount = Math.max(0, val);
                    $otherCell.text('₹ ' + (otherItem.disc_amount || 0).toFixed(2));
                    recalculateRow(otherIdx, 'amount');
                }
            }
        });
    }

    // Inline editing helpers & keyboard flow for Qty, Sell Price, Dis % and Dis Amt
    function openQuantityInput(idx) {
        if (isNaN(idx) || !state.cart[idx]) return;
        commitAllOtherOpenInputs(idx);
        const $cell = $(`.pos-row-qty[data-idx="${idx}"]`);
        if (!$cell.length) return;
        const item = state.cart[idx];
        const currentVal = (item.qty === '' || item.qty === null || item.qty === undefined) ? '' : item.qty;
        if ($cell.find('input').length) {
            const $existing = $cell.find('input');
            if (currentVal !== '') {
                $existing.val(currentVal);
            }
            $existing.focus().select();
            setTimeout(() => $existing.focus().select(), 20);
            return;
        }
        $cell.html(`<input type="number" step="1" min="1" class="pos-row-input pos-qty-input pos-row-qty-input font-weight-bold text-center" style="height: 26px; width: 58px; padding: 1px 4px; font-size: 0.85rem;" value="${currentVal}" placeholder="Qty" data-idx="${idx}">`);
        const $input = $cell.find('input');
        $input.focus().select();
        setTimeout(() => $input.focus().select(), 20);

        $input.on('blur', function (e) {
            // If user clicked an action button (remove row, switch batch, modal, reset) or another row in cart table, don't trap them
            const related = e.relatedTarget || document.activeElement;
            if (related && $(related).closest('.btn, button, .modal, #posCartBody, table, tr, td, .pos-batch-row, .btn-remove-item').length) {
                const rawVal = $(this).val().trim();
                const val = parseInt(rawVal.replace(/[^\d]/g, ''), 10);
                if (!isNaN(val) && val > 0 && !isItemStockExceeded(item, val, idx)) {
                    state.cart[idx].qty = val;
                    $cell.text(val);
                    recalculateRow(idx, 'qty');
                }
                return;
            }

            // Prevent newly opened Qty input from accidental collapse while modals are closing or backdrop is animating (ONLY for this active row!)
            const isThisNewlyOpened = (idx === window._posLastActiveRowIdx) && (Date.now() - (window._posLastItemSelectTime || 0) < 600);
            if (window._posSuppressQtyBlur || isThisNewlyOpened) {
                if (related && $(related).closest('#posCartBody, .btn, button, .modal').length) {
                    // allow transition
                } else {
                    setTimeout(() => {
                        if ($cell.find('input').length && (!document.activeElement || !$(document.activeElement).closest('#posCartBody').length)) {
                            $cell.find('input').focus().select();
                        }
                    }, 50);
                    return;
                }
            }

            const rawVal = $(this).val().trim();
            let val = parseInt(rawVal.replace(/[^\d]/g, ''), 10);
            if (rawVal === '' || isNaN(val) || val <= 0) {
                state.cart[idx].qty = '';
                $(this).addClass('is-invalid border-danger text-danger bg-warning-light');
                $('#posPayBtn, #posBtnSaveOnly, #posBtnSaveWhatsApp').prop('disabled', true);
                showNotification(`Please enter quantity for "${item.name}" before proceeding.`, 'warning');
                if (typeof sound !== 'undefined' && sound.error) sound.error();
                recalculateRow(idx, 'qty');
                return;
            }

            if (isItemStockExceeded(item, val, idx)) {
                promptBatchSplitIfAvailable(idx, val, $cell, $(this), null);
                return;
            }

            $(this).removeClass('is-invalid border-danger text-danger bg-warning-light');
            state.cart[idx].qty = val;
            $cell.text(val);
            recalculateRow(idx, 'qty');
        });

        $input.on('keydown', function (ke) {
            if (ke.key === '.' || ke.key === ',' || ke.key === 'Decimal') {
                ke.preventDefault();
                return false;
            }
            const rawVal = $(this).val().trim();
            let val = parseInt(rawVal.replace(/[^\d]/g, ''), 10);
            if (ke.key === 'Tab') {
                ke.preventDefault();
                if (rawVal === '' || isNaN(val) || val <= 0) {
                    $(this).addClass('is-invalid border-danger text-danger');
                    showNotification('Please enter item quantity before proceeding.', 'warning');
                    if (typeof sound !== 'undefined' && sound.error) sound.error();
                    $(this).focus().select();
                    return;
                }

                if (isItemStockExceeded(item, val, idx)) {
                    promptBatchSplitIfAvailable(idx, val, $cell, $(this), function () {
                        if (ke.shiftKey) {
                            if (idx > 0) openDiscountAmountInput(idx - 1);
                            else focusScanner();
                        } else {
                            openDiscountPercentInput(idx);
                        }
                    });
                    return;
                }

                $(this).removeClass('is-invalid border-danger text-danger');
                state.cart[idx].qty = val;
                $cell.text(val % 1 === 0 ? val : val.toFixed(2));
                recalculateRow(idx, 'qty');

                if (ke.shiftKey) {
                    if (idx > 0) {
                        openDiscountAmountInput(idx - 1);
                    } else {
                        focusScanner();
                    }
                } else {
                    openDiscountPercentInput(idx);
                }
            } else if (ke.key === 'Enter') {
                ke.preventDefault();
                if (rawVal === '' || isNaN(val) || val <= 0) {
                    $(this).addClass('is-invalid border-danger text-danger');
                    showNotification('Please enter item quantity before proceeding.', 'warning');
                    if (typeof sound !== 'undefined' && sound.error) sound.error();
                    $(this).focus().select();
                    return;
                }

                if (isItemStockExceeded(item, val, idx)) {
                    promptBatchSplitIfAvailable(idx, val, $cell, $(this), function () {
                        focusScanner();
                    });
                    return;
                }

                $(this).removeClass('is-invalid border-danger text-danger');
                state.cart[idx].qty = val;
                $cell.text(val % 1 === 0 ? val : val.toFixed(2));
                recalculateRow(idx, 'qty');
                focusScanner();
            } else if (ke.key === 'Escape') {
                ke.preventDefault();
                const oldVal = (item.qty === '' || item.qty === null || item.qty === undefined) ? '' : item.qty;
                if (oldVal === '' || isNaN(parseFloat(oldVal)) || parseFloat(oldVal) <= 0) {
                    // Cleanly remove newly added unfilled item so cashier can easily escape
                    state.cart.splice(idx, 1);
                    renderCart();
                    showNotification(`Item "${item.name}" removed from cart.`, 'info');
                } else {
                    const num = parseFloat(oldVal);
                    $cell.text(num % 1 === 0 ? num : num.toFixed(2));
                }
                focusScanner();
            }
        });
    }

    function openDiscountPercentInput(idx) {
        if (isNaN(idx) || !state.cart[idx]) return;
        commitAllOtherOpenInputs(idx);
        const $cell = $(`.pos-row-disc-pct[data-idx="${idx}"]`);
        if (!$cell.length) return;
        if ($cell.find('input').length) {
            $cell.find('input').focus().select();
            return;
        }
        const item = state.cart[idx];
        const currentVal = item.disc_percent > 0 ? item.disc_percent : '';
        $cell.html(`<input type="number" step="any" min="0" max="100" class="pos-row-input pos-disc-percent text-right" style="height: 26px; width: 62px; padding: 1px 4px; font-size: 0.85rem;" value="${currentVal}" placeholder="0" data-idx="${idx}">`);
        const $input = $cell.find('input');
        $input.focus().select();

        $input.on('blur', function () {
            let val = parseFloat($(this).val()) || 0;
            if (val > 100) val = 100;
            if (val < 0) val = 0;
            state.cart[idx].disc_percent = val;
            recalculateRow(idx, 'percent');
            const disp = state.cart[idx].disc_percent > 0 ? (state.cart[idx].disc_percent % 1 === 0 ? state.cart[idx].disc_percent : state.cart[idx].disc_percent.toFixed(2)) + '%' : '0%';
            $cell.text(disp);
        });

        $input.on('keydown', function (ke) {
            if (ke.key === 'Tab') {
                ke.preventDefault();
                let val = parseFloat($(this).val()) || 0;
                if (val > 100) val = 100;
                if (val < 0) val = 0;
                state.cart[idx].disc_percent = val;
                recalculateRow(idx, 'percent');
                const disp = state.cart[idx].disc_percent > 0 ? (state.cart[idx].disc_percent % 1 === 0 ? state.cart[idx].disc_percent : state.cart[idx].disc_percent.toFixed(2)) + '%' : '0%';
                $cell.text(disp);

                if (ke.shiftKey) {
                    openQuantityInput(idx);
                } else {
                    openDiscountAmountInput(idx);
                }
            } else if (ke.key === 'Enter') {
                ke.preventDefault();
                $(this).blur();
                focusScanner();
            } else if (ke.key === 'Escape') {
                ke.preventDefault();
                const disp = item.disc_percent > 0 ? (item.disc_percent % 1 === 0 ? item.disc_percent : item.disc_percent.toFixed(2)) + '%' : '0%';
                $cell.text(disp);
                focusScanner();
            }
        });
    }

    function openSellPriceInput(idx) {
        if (window.IS_SELL_PRICE_READONLY) {
            if (typeof showNotification === 'function') {
                showNotification('Selling price is locked as read-only.', 'warning');
            }
            return;
        }
        if (isNaN(idx) || !state.cart[idx]) return;
        commitAllOtherOpenInputs(idx);
        const $cell = $(`.pos-row-sell-price[data-idx="${idx}"]`);
        if (!$cell.length) return;
        if ($cell.find('input').length) {
            $cell.find('input').focus().select();
            return;
        }
        const item = state.cart[idx];
        const currentVal = item.sell_price > 0 ? parseFloat(item.sell_price) : '';
        $cell.html(`<input type="number" step="any" min="0" class="pos-row-input pos-sell-price-input text-right font-weight-bold" style="height: 26px; width: 75px; padding: 1px 4px; font-size: 0.85rem;" value="${currentVal}" placeholder="0.00" data-idx="${idx}">`);
        const $input = $cell.find('input');
        $input.focus().select();

        $input.on('blur', function () {
            let val = parseFloat($(this).val()) || 0;
            if (val < 0) val = 0;
            state.cart[idx].sell_price = val;
            recalculateRow(idx, 'base');
            $cell.text('₹ ' + (state.cart[idx].sell_price || 0).toFixed(2));
        });

        $input.on('keydown', function (ke) {
            if (ke.key === 'Tab') {
                ke.preventDefault();
                let val = parseFloat($(this).val()) || 0;
                if (val < 0) val = 0;
                state.cart[idx].sell_price = val;
                recalculateRow(idx, 'base');
                $cell.text('₹ ' + (state.cart[idx].sell_price || 0).toFixed(2));

                if (ke.shiftKey) {
                    openQuantityInput(idx);
                } else {
                    openDiscountPercentInput(idx);
                }
            } else if (ke.key === 'Enter') {
                ke.preventDefault();
                $(this).blur();
                focusScanner();
            } else if (ke.key === 'Escape') {
                ke.preventDefault();
                $cell.text('₹ ' + (item.sell_price || 0).toFixed(2));
                focusScanner();
            }
        });
    }

    function openDiscountAmountInput(idx) {
        if (isNaN(idx) || !state.cart[idx]) return;
        commitAllOtherOpenInputs(idx);
        const $cell = $(`.pos-row-disc-amt[data-idx="${idx}"]`);
        if (!$cell.length) return;
        if ($cell.find('input').length) {
            $cell.find('input').focus().select();
            return;
        }
        const item = state.cart[idx];
        const currentVal = item.disc_amount > 0 ? parseFloat(item.disc_amount) : '';
        $cell.html(`<input type="number" step="any" min="0" class="pos-row-input pos-disc-amount text-right" style="height: 26px; width: 75px; padding: 1px 4px; font-size: 0.85rem;" value="${currentVal}" placeholder="0.00" data-idx="${idx}">`);
        const $input = $cell.find('input');
        $input.focus().select();

        $input.on('blur', function () {
            let val = parseFloat($(this).val()) || 0;
            const base = (parseFloat(item.qty) || 1) * (item.sell_price || 0);
            if (base > 0 && val > base) {
                val = base;
                showNotification('Discount amount cannot exceed line total', 'warning');
            }
            if (val < 0) val = 0;
            state.cart[idx].disc_amount = val;
            recalculateRow(idx, 'amount');
            $cell.text('₹ ' + (state.cart[idx].disc_amount || 0).toFixed(2));
        });

        $input.on('keydown', function (ke) {
            if (ke.key === 'Tab') {
                ke.preventDefault();
                let val = parseFloat($(this).val()) || 0;
                const base = (parseFloat(item.qty) || 1) * (item.sell_price || 0);
                if (base > 0 && val > base) val = base;
                if (val < 0) val = 0;
                state.cart[idx].disc_amount = val;
                recalculateRow(idx, 'amount');
                $cell.text('₹ ' + (state.cart[idx].disc_amount || 0).toFixed(2));

                if (ke.shiftKey) {
                    openDiscountPercentInput(idx);
                } else {
                    if (state.cart[idx + 1]) {
                        openQuantityInput(idx + 1);
                    } else {
                        focusScanner();
                    }
                }
            } else if (ke.key === 'Enter') {
                ke.preventDefault();
                $(this).blur();
                focusScanner();
            } else if (ke.key === 'Escape') {
                ke.preventDefault();
                $cell.text('₹ ' + (item.disc_amount || 0).toFixed(2));
                focusScanner();
            }
        });
    }

    function setupEventListeners() {
        // Scanner Barcode / Query input
        // Hide floating dropdown on typing to keep barcode scanning direct and clean
        scanInput.addEventListener('input', (e) => {
            hideSearchResults();
        });

        // Tab & Enter on scanInput opens item modal or scans (Task 5)
        scanInput.addEventListener('keydown', (e) => {
            if (e.key === 'Enter') {
                e.preventDefault();
                if (typeof checkAndEnforceUnfilledQty === 'function' && !checkAndEnforceUnfilledQty()) {
                    return;
                }
                const code = scanInput.value.trim();
                if (code) {
                    processBarcodeScan(code);
                } else {
                    if (typeof window.openPosItemSearchModal === 'function') {
                        window.openPosItemSearchModal();
                    }
                }
            } else if (e.key === 'Tab' && !e.shiftKey) {
                e.preventDefault();
                if (typeof checkAndEnforceUnfilledQty === 'function' && !checkAndEnforceUnfilledQty()) {
                    return;
                }
                const code = scanInput.value.trim();
                if (code) {
                    processBarcodeScan(code);
                } else if (state.cart.length > 0) {
                    // Item already in cart: Tab from barcode input goes straight to QTY of the active/last cart row!
                    const targetIdx = state.cart.length - 1;
                    openQuantityInput(targetIdx);
                    setTimeout(() => {
                        const $inp = $(`.pos-row-qty[data-idx="${targetIdx}"] input`);
                        if ($inp.length) $inp.focus().select();
                    }, 40);
                } else {
                    if (typeof window.openPosItemSearchModal === 'function') {
                        window.openPosItemSearchModal();
                    }
                }
            } else if (e.key === 'ArrowDown') {
                // Navigate search dropdown if visible
                const first = searchResults.querySelector('.pos-search-item');
                if (first) {
                    e.preventDefault();
                    first.focus();
                }
            }
        });

        // Click outside closes search dropdown
        document.addEventListener('click', (e) => {
            if (!e.target.closest('#posScannerContainer')) {
                hideSearchResults();
            }
        });

        // Branch change
        const branchSelect = document.getElementById('posBranchSelect');
        if (branchSelect) {
            state.branch_id = parseInt(branchSelect.value, 10) || state.branch_id;
            branchSelect.addEventListener('change', () => {
                state.branch_id = parseInt(branchSelect.value, 10);
                if (state.customer_id) {
                    loadCustomerInvoices(state.customer_id);
                }
            });
        }

        // Cash received input
        if (cashReceivedInput) {
            cashReceivedInput.addEventListener('input', () => {
                state.cash_received = parseFloat(cashReceivedInput.value) || 0;
                updateChangeDue();
            });
        }

        // Tender modes
        document.querySelectorAll('.pos-tender-btn').forEach(btn => {
            btn.addEventListener('click', (e) => {
                for (let i = 0; i < state.cart.length; i++) {
                    const it = state.cart[i];
                    if (it.qty === '' || it.qty === null || it.qty === undefined || isNaN(parseFloat(it.qty)) || parseFloat(it.qty) <= 0) {
                        showNotification(`Please enter quantity for "${it.name}".`, 'warning');
                        openQuantityInput(i);
                        if (typeof sound !== 'undefined' && sound.error) sound.error();
                        return;
                    }
                    if (isItemStockExceeded(it, it.qty, i)) {
                        const stock = getItemStock(it);
                        const otherRowsQty = getTotalCartQtyForItem(it, i, it.batch_no || null, it.exp_date || null, it.mrp || null);
                        const availRemaining = Math.max(0, stock - otherRowsQty);
                        const availDisp = (availRemaining === parseInt(availRemaining, 10)) ? parseInt(availRemaining, 10) : availRemaining;
                        showNotification(`Insufficient stock for "${it.name}". Only ${availDisp} units are available.`, 'danger');
                        openQuantityInput(i);
                        if (typeof sound !== 'undefined' && sound.error) sound.error();
                        return;
                    }
                }
                if (btn.dataset.mode === 'Credit') {
                    if (state.customer_is_credit_allowed === false) {
                        const custName = $('#posSelectedCustName').text().trim() || 'Selected Customer';
                        const mode = state.customer_payment_mode || 'No Credit';
                        if (typeof Swal !== 'undefined') {
                            Swal.fire({
                                icon: 'warning',
                                title: 'Credit Not Allowed',
                                text: `Credit sale is not allowed for customer "${custName}" (Payment Mode: ${mode}).`,
                                confirmButtonColor: '#3085d6'
                            });
                        } else {
                            alert(`Credit sale is not allowed for customer "${custName}" (Payment Mode: ${mode}).`);
                        }
                        return;
                    }
                }
                document.querySelectorAll('.pos-tender-btn').forEach(b => b.classList.remove('active'));
                btn.classList.add('active');
                state.tender_mode = btn.dataset.mode;
                toggleTenderControls();
            });
        });

        // 4 Save Action Buttons (Task 5: Save, Save & WhatsApp, Save & Print, Cancel)
        if (payBtn) {
            payBtn.addEventListener('click', () => submitSale('print'));
        }
        document.getElementById('posBtnSaveOnly')?.addEventListener('click', () => submitSale('save'));
        document.getElementById('posBtnSaveWhatsApp')?.addEventListener('click', () => submitSale('whatsapp'));
        document.getElementById('posBtnCancelTender')?.addEventListener('click', function () {
            state.tender_mode = null;
            state.cash_received = 0;
            state.split_payments = { cash: 0, card: 0, wallet: 0, credit: 0, wallet_type: 'GPAY' };
            $('#posSplitRowCash, #posSplitRowCard, #posSplitRowWallet, #posSplitRowCredit').hide();
            $('#posSplitDispTotal').text('₹ 0.00');
            $('#posSplitSection').hide();
            document.querySelectorAll('.pos-tender-btn').forEach(b => {
                b.classList.remove('active');
            });
            toggleTenderControls();
            if (cashReceivedInput) cashReceivedInput.value = '';
            showNotification('Payment mode selection cleared', 'info');
        });

        // Action bar buttons
        document.getElementById('posHoldBtn')?.addEventListener('click', holdCurrentBill);
        document.getElementById('posRecallBtn')?.addEventListener('click', recallHeldBill);
        document.getElementById('posClearBtn')?.addEventListener('click', resetTerminalAll);

        // Fulfillment Change
        $('#posFulfillmentSelect').on('change', function () {
            if (window.IS_VIEW_ONLY) return;
            $(this).removeClass('is-invalid border-danger');
            state.fulfillment = this.value;
            state.delivery_type = this.value;
            if (state.fulfillment) {
                showNotification(`Fulfillment set to ${state.fulfillment}`, 'info');
            }
        });

        // Sales Bill Type Change (Branch-wise)
        $('#posSalesTypeSelect').on('change', function () {
            if (window.IS_VIEW_ONLY) return;
            $(this).removeClass('is-invalid border-danger');
            setSalesType(this.value);
            const totals = computeTotals();
            updateSummaryUI(totals);
            if (state.sales_type) {
                showNotification(`Sales Bill Type set to ${state.sales_type}`, 'info');
            }
        });

        // Bill Discount Input listener (Point 2: Bill discount like sales bill)
        $('#posBillDiscount').on('input change', function () {
            if (window.IS_VIEW_ONLY) return;
            const val = Math.max(0, parseFloat($(this).val()) || 0);
            state.bill_discount = val;
            const totals = computeTotals();
            updateSummaryUI(totals);
        });

        // Coupon Apply & Clear Handlers
        $('#posApplyCouponBtn').on('click', async function () {
            if (window.IS_VIEW_ONLY || state.edit_id) return;
            const couponId = $('#posCouponSelect').val();
            const $msg = $('#posCouponStatusMsg');
            if (!couponId) {
                $msg.text('Please select a coupon first.').removeClass('text-success').addClass('text-danger').show();
                return;
            }
            if (!state.customer_id) {
                $msg.text('Please select a customer first.').removeClass('text-success').addClass('text-danger').show();
                return;
            }
            if (!state.cart || state.cart.length === 0) {
                $msg.text('Add at least 1 item to cart before applying a coupon.').removeClass('text-success').addClass('text-danger').show();
                return;
            }

            const btn = this;
            btn.disabled = true;
            try {
                const itemsPayload = state.cart.map(item => {
                    const qtyNum = parseFloat(item.qty) || 0;
                    const base = qtyNum * (parseFloat(item.sell_price) || 0);
                    const lineDisc = parseFloat(item.disc_amount) || 0;
                    return {
                        item_id: item.id,
                        qty: qtyNum,
                        sell_price: parseFloat(item.sell_price) || 0,
                        net_amount: Math.max(0, base - lineDisc)
                    };
                });

                const channel = String(state.invoice_type || '').toLowerCase().includes('spa') ? 'spa' : 'retail';
                const resp = await fetch(`${window.APP_URL || ''}/sales/sales-bills/preview-coupon`, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || window.CSRF_TOKEN
                    },
                    body: JSON.stringify({
                        customer_coupon_id: parseInt(couponId, 10),
                        customer_id: parseInt(state.customer_id, 10),
                        branch_id: state.branch_id || null,
                        channel: channel,
                        items: itemsPayload
                    })
                });
                const res = await resp.json();
                if (resp.ok && res.success) {
                    state.customer_coupon_id = res.customer_coupon_id;
                    state.coupon_discount = parseFloat(res.discount) || 0;
                    state.coupon_code = res.code || '';
                    $('#posCouponAppliedBadge').show();
                    $('#posClearCouponBtn').show();
                    $msg.text(`Applied ${state.coupon_code}: -₹${state.coupon_discount.toFixed(2)} OFF`).removeClass('text-danger').addClass('text-success').show();
                    updateSummaryUI(computeTotals());
                    sound.beep(1400, 0.08);
                } else {
                    const errText = (res.errors && res.errors.customer_coupon_id && res.errors.customer_coupon_id[0]) || res.message || 'Cannot apply coupon.';
                    $msg.text(errText).removeClass('text-success').addClass('text-danger').show();
                    sound.error();
                }
            } catch (e) {
                $msg.text('Failed to validate coupon. Please retry.').removeClass('text-success').addClass('text-danger').show();
            } finally {
                btn.disabled = false;
            }
        });

        $('#posClearCouponBtn').on('click', function () {
            clearAppliedCoupon(false);
        });

        // Split modal handlers
        $(document).on('input', '.split-input', function () {
            $('#posSplitAlert').addClass('d-none');
            recalculateSplitRemaining();
        });

        $(document).on('click', '.btn-split-fill', function () {
            const targetSelector = $(this).data('target');
            const $target = $(targetSelector);
            if (!$target.length) return;

            const totals = computeTotals();
            const billTotal = totals.grandTotal;

            let otherSum = 0;
            $('.split-input').each(function () {
                if (this !== $target[0]) {
                    otherSum += (parseFloat($(this).val()) || 0);
                }
            });

            const maxForThis = Math.max(0, Math.round((billTotal - otherSum) * 100) / 100);
            $target.val(maxForThis > 0 ? maxForThis.toFixed(2) : '0.00');
            recalculateSplitRemaining();
            $target.focus().select();
        });

        $('#posEditSplitBtn').on('click', function () {
            openSplitPaymentModal();
        });

        $('#posSplitConfirmBtn').on('click', function () {
            const res = recalculateSplitRemaining();
            if (res.tendered <= 0) {
                $('#posSplitAlert').removeClass('d-none');
                $('#posSplitAlertText').text('Please enter at least one payment amount.');
                return;
            }

            if (res.remaining > 0) {
                if (res.credit === 0) {
                    $('#posSplitCreditInput').val(res.remaining.toFixed(2));
                    const updated = recalculateSplitRemaining();
                    if (updated.remaining === 0) {
                        showNotification('Remaining balance assigned to Customer Credit / Due.', 'info');
                    }
                } else {
                    $('#posSplitAlert').removeClass('d-none');
                    $('#posSplitAlertText').text('Total payment (₹' + res.tendered.toFixed(2) + ') does not equal bill total (₹' + res.billTotal.toFixed(2) + '). Please balance remaining ₹' + res.remaining.toFixed(2));
                    return;
                }
            }

            if (res.remaining < 0) {
                $('#posSplitAlert').removeClass('d-none');
                $('#posSplitAlertText').text('Total payments (₹' + res.tendered.toFixed(2) + ') cannot exceed bill total (₹' + res.billTotal.toFixed(2) + ').');
                return;
            }

            // Save to state
            state.split_payments = {
                cash: parseFloat($('#posSplitCashInput').val()) || 0,
                card: parseFloat($('#posSplitCardInput').val()) || 0,
                wallet: parseFloat($('#posSplitWalletInput').val()) || 0,
                credit: parseFloat($('#posSplitCreditInput').val()) || 0,
                wallet_type: $('#posSplitWalletType').val() || 'GPAY'
            };

            updateSplitPreviewUI();
            $('#posSplitModal').modal('hide');
            showNotification('Split payment breakdown applied!', 'success');
            sound.beep(1760, 0.08);

            if (payBtn) payBtn.focus();
        });

        $('#posSplitModal').on('keydown', function (e) {
            if (e.key === 'Enter') {
                e.preventDefault();
                $('#posSplitConfirmBtn').trigger('click');
            }
        });

        // (Helper functions moved to module scope above)

        // Click to open inputs
        $(document).on('click', '.pos-row-qty', function (e) {
            const idx = parseInt($(this).data('idx'));
            if (!checkAndEnforceUnfilledQty(idx)) {
                e.preventDefault();
                e.stopPropagation();
                return;
            }
            openQuantityInput(idx);
        });

        $(document).on('click', '.pos-row-sell-price', function (e) {
            if (window.IS_SELL_PRICE_READONLY) {
                e.preventDefault();
                e.stopPropagation();
                if (typeof showNotification === 'function') {
                    showNotification('Selling price is locked as read-only.', 'info');
                }
                return;
            }
            const idx = parseInt($(this).data('idx'));
            if (!checkAndEnforceUnfilledQty(idx)) {
                e.preventDefault();
                e.stopPropagation();
                return;
            }
            openSellPriceInput(idx);
        });

        $(document).on('click', '.pos-row-disc-pct', function (e) {
            const idx = parseInt($(this).data('idx'));
            if (!checkAndEnforceUnfilledQty(idx)) {
                e.preventDefault();
                e.stopPropagation();
                return;
            }
            openDiscountPercentInput(idx);
        });

        $(document).on('click', '.pos-row-disc-amt', function (e) {
            const idx = parseInt($(this).data('idx'));
            if (!checkAndEnforceUnfilledQty(idx)) {
                e.preventDefault();
                e.stopPropagation();
                return;
            }
            openDiscountAmountInput(idx);
        });

        // Cell focus events for keyboard accessibility
        $(document).on('focus', '.pos-row-qty', function (e) {
            if (e.target === this) {
                const idx = parseInt($(this).data('idx'));
                openQuantityInput(idx);
            }
        });

        $(document).on('focus', '.pos-row-sell-price', function (e) {
            if (window.IS_SELL_PRICE_READONLY) return;
            if (e.target === this) {
                const idx = parseInt($(this).data('idx'));
                openSellPriceInput(idx);
            }
        });

        $(document).on('focus', '.pos-row-disc-pct', function (e) {
            if (e.target === this) {
                const idx = parseInt($(this).data('idx'));
                openDiscountPercentInput(idx);
            }
        });

        $(document).on('focus', '.pos-row-disc-amt', function (e) {
            if (e.target === this) {
                const idx = parseInt($(this).data('idx'));
                openDiscountAmountInput(idx);
            }
        });

        // Prevent decimal points in quantity input
        $(document).on('keydown', '.pos-qty-input', function (ke) {
            if (ke.key === '.' || ke.key === ',' || ke.key === 'Decimal') {
                ke.preventDefault();
                return false;
            }
        });

        // Real-time calculation and validation while typing in Qty input
        $(document).on('input change keyup paste', '.pos-qty-input', function (e) {
            const idx = parseInt($(this).data('idx'));
            if (isNaN(idx) || !state.cart[idx]) return;
            let rawVal = $(this).val();
            let cleanVal = rawVal.replace(/[^\d]/g, '');
            if (cleanVal !== rawVal) {
                $(this).val(cleanVal);
                rawVal = cleanVal;
            }
            let val = parseInt(rawVal, 10);
            const payBtns = $('#posPayBtn, #posBtnSaveOnly, #posBtnSaveWhatsApp');
            const cartItem = state.cart[idx];

            if (rawVal === '' || isNaN(val) || val <= 0) {
                $(this).addClass('is-invalid border-danger text-danger').attr('title', 'Quantity must be greater than 0');
                state.cart[idx].qty = '';
                recalculateRow(idx, 'qty');
                payBtns.prop('disabled', true);
                return;
            }

            // Real-time stock validation (across all rows for this item/batch)
            if (isItemStockExceeded(cartItem, val, idx)) {
                promptBatchSplitIfAvailable(idx, val, $(this).closest('td'), $(this), null);
                return;
            }

            $(this).removeClass('is-invalid border-danger text-danger').attr('title', '');
            state.cart[idx].qty = val;
            recalculateRow(idx, 'qty');

            let allValid = true;
            for (let i = 0; i < state.cart.length; i++) {
                let it = state.cart[i];
                let q = it.qty;
                if (q === '' || q === null || q === undefined || isNaN(parseFloat(q)) || parseFloat(q) <= 0) {
                    allValid = false;
                    break;
                }
                if (isItemStockExceeded(it, q, i)) {
                    allValid = false;
                    break;
                }
            }
            if ($(this).hasClass('is-invalid')) allValid = false;
            if (allValid && state.cart.length > 0) {
                payBtns.prop('disabled', false);
            } else {
                payBtns.prop('disabled', true);
            }
        });

        $(document).on('input', '.pos-sell-price-input', function () {
            const idx = parseInt($(this).data('idx'));
            if (isNaN(idx) || !state.cart[idx]) return;
            let val = parseFloat($(this).val()) || 0;
            if (val < 0) val = 0;
            state.cart[idx].sell_price = val;
            recalculateRow(idx, 'base');
        });

        $(document).on('input', '.pos-disc-percent', function () {
            const idx = parseInt($(this).data('idx'));
            if (isNaN(idx) || !state.cart[idx]) return;
            let val = parseFloat($(this).val()) || 0;
            if (val > 100) val = 100;
            if (val < 0) val = 0;
            state.cart[idx].disc_percent = val;
            recalculateRow(idx, 'percent');
        });

        $(document).on('change', '.pos-disc-percent', function () {
            const idx = parseInt($(this).data('idx'));
            if (isNaN(idx) || !state.cart[idx]) return;
            let val = parseFloat($(this).val()) || 0;
            if (val > 100) {
                val = 100;
                $(this).val(100);
                showNotification('Discount cannot exceed 100%', 'warning');
            } else if (val < 0) {
                val = 0;
                $(this).val(0);
            }
            state.cart[idx].disc_percent = val;
            recalculateRow(idx, 'percent');
        });

        $(document).on('input', '.pos-disc-amount', function () {
            const idx = parseInt($(this).data('idx'));
            if (isNaN(idx) || !state.cart[idx]) return;
            let val = parseFloat($(this).val()) || 0;
            const item = state.cart[idx];
            const base = (parseFloat(item.qty) || 1) * (item.sell_price || 0);
            if (val < 0) val = 0;
            state.cart[idx].disc_amount = (base > 0 && val > base) ? base : val;
            recalculateRow(idx, 'amount');
        });

        $(document).on('change', '.pos-disc-amount', function () {
            const idx = parseInt($(this).data('idx'));
            if (isNaN(idx) || !state.cart[idx]) return;
            let val = parseFloat($(this).val()) || 0;
            const item = state.cart[idx];
            const base = (parseFloat(item.qty) || 1) * (item.sell_price || 0);
            if (base > 0 && val > base) {
                val = base;
                $(this).val(base.toFixed(2));
                showNotification('Discount amount cannot exceed line total', 'warning');
            } else if (val < 0) {
                val = 0;
                $(this).val('0.00');
            }
            state.cart[idx].disc_amount = val;
            recalculateRow(idx, 'amount');
        });
    }

    function toggleTenderControls() {
        const cashSection = document.getElementById('posCashSection');
        const upiSection = document.getElementById('posUpiSection');
        const splitSection = document.getElementById('posSplitSection');
        const creditSection = document.getElementById('posCreditSection');
        if (!cashSection || !upiSection) return;

        if (state.tender_mode === 'Cash') {
            cashSection.style.display = 'block';
            upiSection.style.display = 'none';
            if (splitSection) splitSection.style.display = 'none';
            if (creditSection) creditSection.style.display = 'none';
        } else if (state.tender_mode === 'UPI') {
            cashSection.style.display = 'none';
            upiSection.style.display = 'block';
            if (splitSection) splitSection.style.display = 'none';
            if (creditSection) creditSection.style.display = 'none';
            generateUpiQrCode();
        } else if (state.tender_mode === 'Credit') {
            cashSection.style.display = 'none';
            upiSection.style.display = 'none';
            if (splitSection) splitSection.style.display = 'none';
            if (creditSection) creditSection.style.display = 'block';
        } else if (state.tender_mode === 'Split') {
            cashSection.style.display = 'none';
            upiSection.style.display = 'none';
            if (splitSection) splitSection.style.display = 'block';
            if (creditSection) creditSection.style.display = 'none';
            openSplitPaymentModal();
        } else {
            cashSection.style.display = 'none';
            upiSection.style.display = 'none';
            if (splitSection) splitSection.style.display = 'none';
            if (creditSection) creditSection.style.display = 'none';
        }
    }

    function openSplitPaymentModal() {
        if (state.cart.length === 0) {
            showNotification('Please add items to cart before configuring Split Payment.', 'warning');
            document.querySelector('[data-mode="Cash"]')?.click();
            return;
        }

        const totals = computeTotals();
        const billTotal = totals.grandTotal;

        $('#posSplitBillTotal').text('₹ ' + billTotal.toFixed(2));
        $('#posSplitAlert').addClass('d-none');

        const sp = state.split_payments || {};
        const cashVal = sp.cash > 0 ? sp.cash : '';
        const cardVal = sp.card > 0 ? sp.card : '';
        const walletVal = sp.wallet > 0 ? sp.wallet : '';
        const creditVal = sp.credit > 0 ? sp.credit : '';

        $('#posSplitCashInput').val(cashVal);
        $('#posSplitCardInput').val(cardVal);
        $('#posSplitWalletInput').val(walletVal);
        $('#posSplitCreditInput').val(creditVal);
        if (sp.wallet_type) {
            $('#posSplitWalletType').val(sp.wallet_type);
        }

        recalculateSplitRemaining();

        $('#posSplitModal').modal('show');
        setTimeout(() => {
            $('#posSplitCashInput').focus().select();
        }, 300);
    }

    function recalculateSplitRemaining() {
        const totals = computeTotals();
        const billTotal = totals.grandTotal;

        const cash = parseFloat($('#posSplitCashInput').val()) || 0;
        const card = parseFloat($('#posSplitCardInput').val()) || 0;
        const wallet = parseFloat($('#posSplitWalletInput').val()) || 0;
        const credit = parseFloat($('#posSplitCreditInput').val()) || 0;

        const tendered = Math.round((cash + card + wallet + credit) * 100) / 100;
        const remaining = Math.round((billTotal - tendered) * 100) / 100;

        const $remEl = $('#posSplitRemaining');
        if (remaining === 0) {
            $remEl.removeClass('text-danger text-warning').addClass('text-success').text('₹ 0.00 (Balanced)');
        } else if (remaining > 0) {
            $remEl.removeClass('text-success text-warning').addClass('text-danger').text('₹ ' + remaining.toFixed(2) + ' Due');
        } else {
            $remEl.removeClass('text-success text-danger').addClass('text-warning').text('₹ ' + Math.abs(remaining).toFixed(2) + ' Excess');
        }

        return { billTotal, tendered, remaining, cash, card, wallet, credit };
    }

    function updateSplitPreviewUI() {
        const sp = state.split_payments || {};
        const cash = parseFloat(sp.cash) || 0;
        const card = parseFloat(sp.card) || 0;
        const wallet = parseFloat(sp.wallet) || 0;
        const credit = parseFloat(sp.credit) || 0;
        const walletType = sp.wallet_type || 'UPI';

        const total = Math.round((cash + card + wallet + credit) * 100) / 100;

        if (cash > 0) {
            $('#posSplitRowCash').show();
            $('#posSplitDispCash').text('₹ ' + cash.toFixed(2));
        } else {
            $('#posSplitRowCash').hide();
        }

        if (card > 0) {
            $('#posSplitRowCard').show();
            $('#posSplitDispCard').text('₹ ' + card.toFixed(2));
        } else {
            $('#posSplitRowCard').hide();
        }

        if (wallet > 0) {
            $('#posSplitRowWallet').show();
            $('#posSplitDispWalletType').text(walletType);
            $('#posSplitDispWallet').text('₹ ' + wallet.toFixed(2));
        } else {
            $('#posSplitRowWallet').hide();
        }

        if (credit > 0) {
            $('#posSplitRowCredit').show();
            $('#posSplitDispCredit').text('₹ ' + credit.toFixed(2));
        } else {
            $('#posSplitRowCredit').hide();
        }

        $('#posSplitDispTotal').text('₹ ' + total.toFixed(2));
    }

    // ============================================================
    // POS BATCH MODAL & MULTI-BATCH SUPPORT ENGINE (Task 1)
    // ============================================================
    let posBatchSelectCallback = null;

    function applyBatchDetailsToItem(item, b) {
        if (!item || !b) return;
        item.batch_no = b.batch_no || '';
        if (b.qty !== undefined && b.qty !== null && b.qty !== '') {
            const bQty = parseFloat(b.qty);
            if (!isNaN(bQty)) {
                item.batch_stock = bQty;
                item.stock = bQty;
            }
        }
        if (b.exp_date) item.exp_date = b.exp_date;
        if (b.sell_price && parseFloat(b.sell_price) > 0) item.sell_price = parseFloat(b.sell_price);
        if (b.mrp && parseFloat(b.mrp) > 0) item.mrp = parseFloat(b.mrp);
        if (item.mrp > 0 && item.sell_price > item.mrp) {
            item.sell_price = item.mrp;
        }
    }

    function highlightPosBatchNavRow($row) {
        if (!$row || !$row.length) return;
        $('#pos-modal-batches-body tr.batch-nav-row').removeClass('table-primary batch-row-selected');
        $row.addClass('table-primary batch-row-selected');
        if ($row[0] && $row[0].scrollIntoView) {
            $row[0].scrollIntoView({ block: 'nearest' });
        }
        $row.find('.btn-apply-pos-batch').focus();
    }

    function openPosBatchModal(item, batches, onSelect) {
        posBatchSelectCallback = onSelect;
        const $modal = $('#pos-batch-modal');
        $('#pos-modal-item-title').text(item.name || 'Item');
        $('#pos-modal-item-code').text(item.code || item.item_code || item.ean_upc_code || '—');

        const $tbody = $('#pos-modal-batches-body');
        $tbody.empty();

        const todayStr = new Date().toISOString().substring(0, 10);
        const allowNeg = isAllowNegative(item.allow_negative_stock);

        const availableBatches = (batches || []).filter(function (b) {
            const qtyNum = parseFloat(b.qty !== undefined ? b.qty : (b.remaining_qty || 0));
            return qtyNum > 0;
        });

        if (availableBatches.length === 0) {
            showNotification(`No batches in stock for "${item.name || 'item'}".`, 'warning');
            return;
        }

        availableBatches.forEach(function (b, idx) {
            const pName = b.productname || item.name || 'Item';
            const bNo = b.batch_no || 'Default';
            const expDisplay = b.exp_date ? formatDmyDate(b.exp_date) : 'No Expiry';
            const bExpStr = b.exp_date ? b.exp_date.toString().substring(0, 10) : '';
            const isBatchExpired = bExpStr && (bExpStr < todayStr);
            const qtyNum = parseFloat(b.qty !== undefined ? b.qty : (b.remaining_qty || 0));
            const isBatchOOS = qtyNum <= 0 && !allowNeg;
            const isBlocked = isBatchExpired || isBatchOOS;

            const qtyDisplay = Number.isInteger(qtyNum) ? qtyNum : parseFloat(qtyNum.toFixed(3));
            const sellDisplay = b.sell_price ? '₹ ' + parseFloat(b.sell_price).toFixed(2) : '—';
            const mrpDisplay = b.mrp ? '₹ ' + parseFloat(b.mrp).toFixed(2) : '—';
            const bRowClass = isBlocked ? 'pos-batch-row batch-disabled text-muted bg-light' : 'pos-batch-row batch-nav-row';
            const bRowStyle = isBlocked ? 'cursor: not-allowed; opacity: 0.6;' : 'cursor: pointer;';

            const actionBtn = isBatchExpired
                ? `<button type="button" class="btn btn-danger btn-xs px-2" disabled title="Batch Expired"><i class="fas fa-ban mr-1"></i>Expired</button>`
                : (isBatchOOS
                    ? `<button type="button" class="btn btn-secondary btn-xs px-2" disabled title="Out of Stock"><i class="fas fa-ban mr-1"></i>Out of Stock</button>`
                    : `<button type="button" class="btn btn-success btn-xs px-2 btn-apply-pos-batch font-weight-bold"><i class="fas fa-check mr-1"></i>Select</button>`);

            const tr = `
                <tr class="${bRowClass}" style="${bRowStyle}" data-idx="${idx}">
                    <td class="align-middle text-center font-weight-bold text-muted">${idx + 1}</td>
                    <td class="align-middle font-weight-bold text-dark">
                        ${escapeHtml(pName)}
                        ${isBatchExpired ? '<span class="badge badge-danger ml-1 small">EXPIRED</span>' : (isBatchOOS ? '<span class="badge badge-secondary ml-1 small">No Stock</span>' : ((!isBatchExpired && !isBatchOOS) ? getNearExpiryBadgeHtml(bExpStr) : ''))}
                    </td>
                    <td class="align-middle text-center"><span class="badge badge-info px-2 py-1">${escapeHtml(bNo)}</span></td>
                    <td class="align-middle text-center font-weight-bold ${isBatchExpired ? 'text-danger' : 'text-primary'}"><i class="far fa-calendar-alt mr-1"></i> ${expDisplay}</td>
                    <td class="align-middle text-right font-weight-bold ${isBatchOOS ? 'text-danger' : 'text-success'}">${qtyDisplay}</td>
                    <td class="align-middle text-right font-weight-bold text-primary">${sellDisplay}</td>
                    <td class="align-middle text-right text-muted">${mrpDisplay}</td>
                    <td class="align-middle text-center">${actionBtn}</td>
                </tr>
            `;
            $tbody.append(tr);
        });

        $modal.modal('show');
        setTimeout(function () {
            const $firstNav = $('#pos-modal-batches-body tr.batch-nav-row:first');
            if ($firstNav.length) {
                highlightPosBatchNavRow($firstNav);
            }
        }, 250);

        // Click handler on row / button
        $tbody.off('click').on('click', 'tr.pos-batch-row:not(.batch-disabled)', function () {
            const bIdx = parseInt($(this).data('idx'), 10);
            const selBatch = availableBatches[bIdx];
            if (selBatch) {
                window._posLastItemSelectTime = Date.now();
                const bsData = $modal.data('bs.modal');
                if (bsData) bsData._triggerElement = null;
                $modal.modal('hide');
                if (posBatchSelectCallback) posBatchSelectCallback(selBatch);
                const targetIdx = state.last_added_idx >= 0 ? state.last_added_idx : (state.cart.length - 1);
                if (targetIdx >= 0) {
                    focusRowQty(targetIdx);
                    setTimeout(() => focusRowQty(targetIdx), 50);
                    setTimeout(() => focusRowQty(targetIdx), 150);
                    setTimeout(() => focusRowQty(targetIdx), 300);
                    setTimeout(() => focusRowQty(targetIdx), 500);
                }
            }
        });

        $modal.off('hidden.bs.modal.batchFocus').on('hidden.bs.modal.batchFocus', function () {
            const targetIdx = state.last_added_idx >= 0 ? state.last_added_idx : (state.cart.length - 1);
            if (targetIdx >= 0 && state.cart[targetIdx]) {
                focusRowQty(targetIdx);
                setTimeout(() => focusRowQty(targetIdx), 50);
                setTimeout(() => focusRowQty(targetIdx), 150);
                setTimeout(() => focusRowQty(targetIdx), 300);
            }
        });
    }

    // Keyboard navigation for Batch Selection Modal (ArrowUp, ArrowDown, Enter, Tab, Esc, 1-9)
    $(document).on('keydown', function (e) {
        const $modal = $('#pos-batch-modal');
        if (!$modal.is(':visible') && !$modal.hasClass('show')) return;

        const $selectableRows = $('#pos-modal-batches-body tr.batch-nav-row');
        if (!$selectableRows.length) return;

        const $current = $('#pos-modal-batches-body tr.batch-row-selected');
        let idx = $selectableRows.index($current);
        if (idx === -1) idx = 0;

        if (e.key === 'ArrowDown') {
            e.preventDefault();
            e.stopPropagation();
            const nextIdx = (idx + 1) % $selectableRows.length;
            highlightPosBatchNavRow($selectableRows.eq(nextIdx));
        } else if (e.key === 'ArrowUp') {
            e.preventDefault();
            e.stopPropagation();
            const prevIdx = (idx - 1 + $selectableRows.length) % $selectableRows.length;
            highlightPosBatchNavRow($selectableRows.eq(prevIdx));
        } else if (e.key === 'Enter' || (e.key === 'Tab' && !e.shiftKey)) {
            e.preventDefault();
            e.stopPropagation();
            const $target = $current.length ? $current : $selectableRows.first();
            if ($target.length && !$target.hasClass('batch-disabled')) {
                $target.trigger('click');
            }
        } else if (e.key >= '1' && e.key <= '9') {
            const numIdx = parseInt(e.key, 10) - 1;
            if (numIdx < $selectableRows.length) {
                e.preventDefault();
                e.stopPropagation();
                $selectableRows.eq(numIdx).trigger('click');
            }
        }
    });

    $(document).on('mouseenter', '#pos-modal-batches-body tr.batch-nav-row', function () {
        $('#pos-modal-batches-body tr.batch-nav-row').removeClass('table-primary batch-row-selected');
        $(this).addClass('table-primary batch-row-selected');
    });

    // ============================================================
    // POS BATCH SPLIT & AUTO-DISTRIBUTION ENGINE
    // ============================================================
    let currentSplitPlan = null;

    async function promptBatchSplitIfAvailable(idx, val, $cell, $input, onValid) {
        const item = state.cart[idx];
        if (!item) return;

        const branchId = state.branch_id || (document.getElementById('posBranchSelect')?.value ? parseInt(document.getElementById('posBranchSelect').value, 10) : null) || window.CURRENT_USER_BRANCH_ID || '';
        let batches = [];
        let totalBranchStock = 0;

        try {
            const editBillParam = state.edit_id ? `&sales_bill_id=${state.edit_id}` : '';
            const url = `${window.APP_URL || ''}/sales/sales-bills/lookup-item?item_id=${item.id}&branch_id=${branchId}${editBillParam}`;
            const resp = await fetch(url);
            const data = await resp.json();
            if (data && data.found) {
                batches = (Array.isArray(data.batches) ? data.batches : []).filter(b => {
                    const q = parseFloat(b.qty !== undefined ? b.qty : (b.remaining_qty || 0));
                    return q > 0;
                });
                totalBranchStock = parseFloat(data.item?.total_branch_stock ?? (data.item?.stock ?? 0));
            }
        } catch (e) {
            console.warn('Batch lookup for split failed:', e);
        }

        const currBatchNo = item.batch_no || '';
        const currExpDate = item.exp_date || '';
        const currBatchObj = batches.find(b => (b.batch_no || '') === currBatchNo && (b.exp_date || '') === currExpDate)
            || batches.find(b => (b.batch_no || '') === currBatchNo)
            || { qty: getItemStock(item) || 0, batch_no: currBatchNo, exp_date: currExpDate };

        const otherCartQtySameBatch = getTotalCartQtyForItem(item, idx, currBatchNo || null, currExpDate || null, item.mrp || null);
        const currBatchAvail = Math.max(0, parseFloat(currBatchObj.qty !== undefined ? currBatchObj.qty : (currBatchObj.remaining_qty || 0)) - otherCartQtySameBatch);

        // Sum other available batches
        const otherBatches = batches.filter(b => {
            return (b.batch_no || '') !== currBatchNo || (b.exp_date || '') !== currExpDate;
        });

        let totalAvailAllBatches = currBatchAvail;
        otherBatches.forEach(b => {
            totalAvailAllBatches += Math.max(0, parseFloat(b.qty !== undefined ? b.qty : (b.remaining_qty || 0)));
        });

        // If other batches exist and total available can fulfill more than current batch
        if (otherBatches.length > 0 && totalAvailAllBatches > currBatchAvail) {
            openBatchSplitModal(item, idx, val, currBatchAvail, batches, otherBatches, totalAvailAllBatches, $cell, $input, onValid);
            return;
        }

        // If no other batches exist, show standard limit error
        const availRemaining = currBatchAvail;
        const availDisp = parseInt(availRemaining, 10);
        const errMsg = availRemaining <= 0
            ? `Product "${item.name}" is out of stock (${availDisp} available).`
            : `Stock Limit Exceeded: Only ${availDisp} units available for "${item.name}". Entered quantity (${val}) cannot exceed available stock!`;

        state.cart[idx].qty = '';
        $input.addClass('is-invalid border-danger text-danger bg-warning-light');
        $('#posPayBtn, #posBtnSaveOnly, #posBtnSaveWhatsApp').prop('disabled', true);
        showNotification(errMsg, 'danger');
        if (typeof sound !== 'undefined' && sound.error) sound.error();
        recalculateRow(idx, 'qty');
        setTimeout(() => {
            if ($cell.find('input').length) {
                $cell.find('input').focus().select();
            }
        }, 20);
    }

    function openBatchSplitModal(item, idx, reqQty, currBatchAvail, allBatches, otherBatches, totalAvail, $cell, $input, onValid) {
        const $modal = $('#pos-batch-split-modal');
        $('#pos-split-modal-item-name').text(item.name || 'Item');
        $('#pos-split-modal-req-qty').text(reqQty + ' units');
        $('#pos-split-modal-curr-batch').text(item.batch_no || 'Default Batch');
        $('#pos-split-modal-curr-avail').text(currBatchAvail + ' units');

        const plan = [];
        let remainingNeeded = reqQty;

        // Current batch allocation
        if (currBatchAvail > 0) {
            const alloc1 = Math.min(currBatchAvail, remainingNeeded);
            plan.push({
                is_current: true,
                batch_no: item.batch_no || 'Current Batch',
                raw_batch_no: item.raw_batch_no || item.batch_no || '',
                exp_date: item.exp_date || '',
                mrp: item.mrp || 0,
                sell_price: item.sell_price || 0,
                cost_price: item.cost_price || 0,
                qty: alloc1,
                batch_stock: currBatchAvail
            });
            remainingNeeded -= alloc1;
        }

        // Other batches allocation
        otherBatches.forEach(b => {
            if (remainingNeeded <= 0) return;
            const bStock = Math.max(0, parseFloat(b.qty !== undefined ? b.qty : (b.remaining_qty || 0)));
            if (bStock <= 0) return;
            const alloc = Math.min(bStock, remainingNeeded);
            plan.push({
                is_current: false,
                batch_no: b.batch_no || '',
                raw_batch_no: b.raw_batch_no || b.batch_no || '',
                exp_date: b.exp_date || '',
                mrp: b.mrp || item.mrp || 0,
                sell_price: b.sell_price || item.sell_price || 0,
                cost_price: b.cost_price || item.cost_price || 0,
                qty: alloc,
                batch_stock: bStock
            });
            remainingNeeded -= alloc;
        });

        const totalAllocated = plan.reduce((sum, p) => sum + p.qty, 0);
        $('#pos-split-modal-total-badge').text(`Total Allocated: ${totalAllocated} / ${reqQty}`);

        let tbodyHtml = '';
        plan.forEach(p => {
            const expDisp = p.exp_date ? formatDmyDate(p.exp_date) : '—';
            tbodyHtml += `
                <tr>
                    <td class="align-middle font-weight-bold">
                        ${escapeHtml(p.batch_no)}
                        ${p.is_current ? '<span class="badge badge-info ml-1">Current Row</span>' : '<span class="badge badge-success ml-1">Additional Row</span>'}
                    </td>
                    <td class="align-middle text-center small text-muted">${expDisp}</td>
                    <td class="align-middle text-right font-weight-bold text-success" style="font-size: 1rem;">${p.qty}</td>
                    <td class="align-middle text-right font-weight-bold text-dark">₹${parseFloat(p.sell_price || 0).toFixed(2)}</td>
                </tr>
            `;
        });
        $('#pos-split-modal-body').html(tbodyHtml);

        currentSplitPlan = {
            itemIdx: idx,
            item: item,
            plan: plan,
            currBatchAvail: currBatchAvail,
            $cell: $cell,
            $input: $input,
            onValid: onValid
        };

        $('#pos-btn-split-keep-max').text(`Keep ${currBatchAvail} Units Only`);

        $modal.modal('show');
        setTimeout(() => $('#pos-btn-split-confirm').focus(), 150);
    }

    $(document).on('click', '#pos-btn-split-confirm', function () {
        if (!currentSplitPlan) return;
        const { itemIdx, item, plan, onValid } = currentSplitPlan;
        $('#pos-batch-split-modal').modal('hide');

        const firstAlloc = plan[0];
        if (firstAlloc) {
            state.cart[itemIdx].qty = firstAlloc.qty;
            state.cart[itemIdx].batch_no = firstAlloc.batch_no;
            state.cart[itemIdx].raw_batch_no = firstAlloc.raw_batch_no || firstAlloc.batch_no;
            state.cart[itemIdx].exp_date = firstAlloc.exp_date;
            state.cart[itemIdx].mrp = firstAlloc.mrp;
            state.cart[itemIdx].sell_price = firstAlloc.sell_price;
            state.cart[itemIdx].batch_stock = firstAlloc.batch_stock;
            recalculateRow(itemIdx, 'qty');
        }

        for (let i = 1; i < plan.length; i++) {
            const alloc = plan[i];
            const newItem = JSON.parse(JSON.stringify(item));
            newItem.qty = alloc.qty;
            newItem.batch_no = alloc.batch_no;
            newItem.raw_batch_no = alloc.raw_batch_no || alloc.batch_no;
            newItem.exp_date = alloc.exp_date;
            newItem.mrp = alloc.mrp;
            newItem.sell_price = alloc.sell_price;
            newItem.cost_price = alloc.cost_price;
            newItem.batch_stock = alloc.batch_stock;
            state.cart.push(newItem);
            const newIdx = state.cart.length - 1;
            recalculateRow(newIdx, 'qty');
        }

        renderCart();
        showNotification(`Quantity split across ${plan.length} batches successfully!`, 'success');
        if (typeof onValid === 'function') onValid();
        focusScanner();
    });

    $(document).on('click', '#pos-btn-split-keep-max', function () {
        if (!currentSplitPlan) return;
        const { itemIdx, currBatchAvail, onValid } = currentSplitPlan;
        $('#pos-batch-split-modal').modal('hide');
        state.cart[itemIdx].qty = currBatchAvail;
        recalculateRow(itemIdx, 'qty');
        renderCart();
        showNotification(`Quantity set to maximum batch available (${currBatchAvail}).`, 'info');
        if (typeof onValid === 'function') onValid();
        focusScanner();
    });

    $(document).on('click', '#pos-btn-split-manual', function () {
        if (!currentSplitPlan) return;
        const { itemIdx } = currentSplitPlan;
        $('#pos-batch-split-modal').modal('hide');
        chooseBatchForRow(itemIdx);
    });

    $(document).on('keydown', '#pos-batch-split-modal', function (e) {
        if (e.key === 'Enter') {
            e.preventDefault();
            e.stopPropagation();
            $('#pos-btn-split-confirm').trigger('click');
        }
    });

    // Helper: Lookup item details + batches and add to cart
    async function resolveAndAddItem(item) {
        if (typeof checkAndEnforceUnfilledQty === 'function' && !checkAndEnforceUnfilledQty()) {
            return false;
        }
        try {
            const branchId = state.branch_id || (document.getElementById('posBranchSelect')?.value ? parseInt(document.getElementById('posBranchSelect').value, 10) : null) || window.CURRENT_USER_BRANCH_ID || '';
            const editBillParam = state.edit_id ? `&sales_bill_id=${state.edit_id}` : '';
            const queryParam = item.id ? `item_id=${item.id}` : `q=${encodeURIComponent(item.code || item.item_code || '')}`;
            const url = `${window.APP_URL || ''}/sales/sales-bills/lookup-item?${queryParam}&branch_id=${branchId}${editBillParam}`;
            const resp = await fetch(url);
            const data = await resp.json();
            if (data && data.found && data.item) {
                const itemToAdd = data.item;
                const allowNeg = isAllowNegative(itemToAdd.allow_negative_stock);
                const batches = (Array.isArray(data.batches) ? data.batches : []).filter(function (b) {
                    const q = parseFloat(b.qty !== undefined ? b.qty : (b.remaining_qty || 0));
                    return q > 0 || allowNeg;
                });
                if (batches.length > 1) {
                    openPosBatchModal(itemToAdd, batches, function (selectedBatch) {
                        applyBatchDetailsToItem(itemToAdd, selectedBatch);
                        if (addItemToCart(itemToAdd)) {
                            sound.beep(2100, 0.07);
                            if (scanInput) scanInput.value = '';
                            hideSearchResults();
                        }
                    });
                    return true;
                } else if (batches.length === 1) {
                    applyBatchDetailsToItem(itemToAdd, batches[0]);
                } else if (data.item.exp_date) {
                    itemToAdd.exp_date = data.item.exp_date;
                }
                const res = addItemToCart(itemToAdd);
                if (res) {
                    sound.beep(2100, 0.07);
                    if (scanInput) scanInput.value = '';
                    hideSearchResults();
                }
                return res;
            }
        } catch (e) {
            console.warn('lookupItem failed, falling back to basic item:', e);
        }
        return addItemToCart(item);
    }

    async function chooseBatchForRow(idx) {
        const item = state.cart[idx];
        if (!item) return;
        const branchId = state.branch_id || (document.getElementById('posBranchSelect')?.value ? parseInt(document.getElementById('posBranchSelect').value, 10) : null) || window.CURRENT_USER_BRANCH_ID || '';
        const editBillParam = state.edit_id ? `&sales_bill_id=${state.edit_id}` : '';
        const url = `${window.APP_URL || ''}/sales/sales-bills/lookup-item?item_id=${item.id}&branch_id=${branchId}${editBillParam}`;
        try {
            const resp = await fetch(url);
            const data = await resp.json();
            const allowNeg = isAllowNegative(item.allow_negative_stock);
            const batches = ((data && data.batches) ? data.batches : []).filter(function (b) {
                const q = parseFloat(b.qty !== undefined ? b.qty : (b.remaining_qty || 0));
                return q > 0 || allowNeg;
            });
            if (!batches || batches.length === 0) {
                showNotification(`No batches in stock for "${item.name}".`, 'info');
                return;
            }
            openPosBatchModal(item, batches, function (selectedBatch) {
                applyBatchDetailsToItem(item, selectedBatch);
                recalculateRow(idx, 'base');
                renderCart();
                showNotification(`Batch switched to "${selectedBatch.batch_no || 'Default'}" for "${item.name}"`, 'success');
            });
        } catch (e) {
            showNotification('Error fetching batches for item', 'danger');
        }
    }

    // Barcode & Item Search
    async function processBarcodeScan(code) {
        if (typeof checkAndEnforceUnfilledQty === 'function' && !checkAndEnforceUnfilledQty()) {
            if (scanInput) scanInput.value = '';
            return;
        }

        // Double-scan guard (prevent hardware scanner bounce within 350ms)
        const now = Date.now();
        if (code === state.last_scan_code && (now - state.last_scan_time) < 350) {
            return;
        }
        state.last_scan_time = now;
        state.last_scan_code = code;

        try {
            const editBillParam = state.edit_id ? `&sales_bill_id=${state.edit_id}` : '';
            const branchId = state.branch_id || (document.getElementById('posBranchSelect')?.value ? parseInt(document.getElementById('posBranchSelect').value, 10) : null) || window.CURRENT_USER_BRANCH_ID || '';
            const url = `${window.APP_URL || ''}/sales/sales-bills/lookup-item?q=${encodeURIComponent(code)}&query=${encodeURIComponent(code)}&exact_match_only=1&branch_id=${branchId}&limit=1${editBillParam}`;
            const resp = await fetch(url);
            const data = await resp.json();

            let itemToAdd = null;
            if (data && data.found && data.item) {
                itemToAdd = data.item;
                const allowNeg = isAllowNegative(itemToAdd.allow_negative_stock);
                const batches = (Array.isArray(data.batches) ? data.batches : []).filter(function (b) {
                    const q = parseFloat(b.qty !== undefined ? b.qty : (b.remaining_qty || 0));
                    return q > 0 || allowNeg;
                });
                if (batches.length > 1) {
                    openPosBatchModal(itemToAdd, batches, function (selectedBatch) {
                        applyBatchDetailsToItem(itemToAdd, selectedBatch);
                        if (addItemToCart(itemToAdd)) {
                            sound.beep(2100, 0.07);
                            scanInput.value = '';
                            hideSearchResults();
                        }
                    });
                    return;
                } else if (batches.length === 1) {
                    applyBatchDetailsToItem(itemToAdd, batches[0]);
                } else if (data.item.exp_date) {
                    itemToAdd.exp_date = data.item.exp_date;
                }
            } else if (Array.isArray(data) && data.length > 0) {
                itemToAdd = data[0];
            } else if (data && data.items && data.items.length > 0) {
                itemToAdd = data.items[0];
            }

            if (itemToAdd) {
                if (addItemToCart(itemToAdd)) {
                    sound.beep(2100, 0.07);
                    scanInput.value = '';
                    hideSearchResults();
                }
            } else {
                sound.error();
                showNotification('Product not found for this Item Code/Barcode.', 'warning');
            }
        } catch (e) {
            sound.error();
            showNotification('Error querying barcode', 'danger');
        }
    }

    async function searchItems(query) {
        try {
            const editBillParam = state.edit_id ? `&sales_bill_id=${state.edit_id}` : '';
            const url = `${window.APP_URL || ''}/sales/sales-bills/item-list?search=${encodeURIComponent(query)}&branch_id=${state.branch_id || ''}${editBillParam}`;
            const resp = await fetch(url);
            const data = await resp.json();
            const items = data.items || (Array.isArray(data) ? data : []);
            renderSearchResults(items);
        } catch (e) {
            hideSearchResults();
        }
    }

    function renderSearchResults(items) {
        if (!items || items.length === 0) {
            searchResults.innerHTML = '<div class="p-3 text-muted text-center small">No matching items found (Press Enter or Tab to search item catalog)</div>';
            searchResults.style.display = 'block';
            return;
        }

        let html = '';
        items.slice(0, 10).forEach(item => {
            const price = parseFloat(item.sell_price || item.mrp || 0).toFixed(2);
            const stock = parseFloat(item.qty || 0);
            const stockBadge = stock > 0 ? `<span class="badge badge-success">${stock} in stock</span>` : `<span class="badge badge-danger">0 in stock</span>`;
            let otherStocksHtml = '';
            if (Array.isArray(item.other_stocks) && item.other_stocks.length > 0) {
                otherStocksHtml = item.other_stocks.map(function (ost) {
                    let ostQty = parseFloat(ost.stock || 0);
                    let bCls = ostQty > 0 ? 'badge-info text-white' : 'badge-light text-muted border';
                    return `<span class="badge ${bCls} ml-1" title="Stock at ${escapeHtml(ost.branch_name)}"><i class="fas fa-store mr-1"></i>${escapeHtml(ost.branch_name)}: ${ostQty}</span>`;
                }).join(' ');
            }
            const expBadge = item.exp_date ? `<span class="badge badge-info ml-1"><i class="far fa-calendar-alt mr-1"></i>${formatDmyDate(item.exp_date)}</span>` : '';
            const partBadge = item.part_number ? `<span class="badge badge-warning text-dark ml-1 font-weight-normal"><i class="fas fa-cog mr-1"></i>${escapeHtml(item.part_number)}</span>` : '';
            const carBadge = item.car_compatibility ? `<span class="badge badge-secondary ml-1 font-weight-normal"><i class="fas fa-car mr-1"></i>${escapeHtml(item.car_compatibility)}</span>` : '';
            const warrantyBadge = item.warranty_months ? `<span class="badge badge-info ml-1 font-weight-normal"><i class="fas fa-shield-alt mr-1"></i>${item.warranty_months}M</span>` : '';
            html += `
                <div class="pos-search-item" data-item='${JSON.stringify(item).replace(/'/g, "&#39;")}'>
                    <div>
                        <strong class="text-dark">${escapeHtml(item.name)}</strong> ${partBadge} ${carBadge} ${warrantyBadge}
                        <div class="small text-muted">ID: <code>${item.id}</code> &bull; Code: <code>${escapeHtml(item.item_code || item.code || '-')}</code> &bull; ${stockBadge} ${otherStocksHtml} ${expBadge}</div>
                    </div>
                    <div class="text-right">
                        <strong class="text-primary" style="font-size: 1.05rem;">₹ ${price}</strong>
                    </div>
                </div>
            `;
        });

        searchResults.innerHTML = html;
        searchResults.style.display = 'block';

        searchResults.querySelectorAll('.pos-search-item').forEach(el => {
            el.addEventListener('click', async () => {
                const itemData = JSON.parse(el.dataset.item);
                if (scanInput) scanInput.value = '';
                hideSearchResults();
                await resolveAndAddItem(itemData);
            });
        });
    }

    function hideSearchResults() {
        if (searchResults) searchResults.style.display = 'none';
    }

    // Cart Management
    function getTotalCartQtyForItem(itemIdOrItem, excludeIdx = -1, batchNo = null, expDate = null, mrp = null) {
        let itemId = itemIdOrItem;
        let bNo = batchNo;
        let exp = expDate;
        let itemMrp = mrp;

        if (itemIdOrItem && typeof itemIdOrItem === 'object') {
            itemId = parseInt(itemIdOrItem.id || itemIdOrItem.item_id);
            if (bNo === null && itemIdOrItem.batch_no !== undefined) bNo = itemIdOrItem.batch_no;
            if (exp === null && itemIdOrItem.exp_date !== undefined) exp = itemIdOrItem.exp_date;
            if (itemMrp === null && (itemIdOrItem.mrp !== undefined || itemIdOrItem.sell_price !== undefined)) {
                itemMrp = itemIdOrItem.mrp || itemIdOrItem.sell_price;
            }
        }

        const expStr = exp ? (typeof exp === 'string' ? exp.substring(0, 10) : '') : '';
        const mrpNum = itemMrp !== null && itemMrp !== undefined ? parseFloat(itemMrp) : null;

        let total = 0;
        state.cart.forEach((c, idx) => {
            if (idx !== excludeIdx && c.id === itemId) {
                if (bNo !== null && (c.batch_no || '') !== (bNo || '')) {
                    return;
                }
                if (expStr && (c.exp_date ? c.exp_date.substring(0, 10) : '') !== expStr) {
                    return;
                }
                if (mrpNum !== null && !isNaN(mrpNum) && mrpNum > 0) {
                    const cMrp = parseFloat(c.mrp || c.sell_price || 0);
                    if (cMrp > 0 && Math.abs(cMrp - mrpNum) > 0.01) {
                        return;
                    }
                }
                total += parseFloat(c.qty) || 0;
            }
        });
        return total;
    }

    function addItemToCart(item) {
        if (!item) return false;
        if (typeof checkAndEnforceUnfilledQty === 'function' && !checkAndEnforceUnfilledQty()) {
            return false;
        }
        const itemId = parseInt(item.id || item.item_id);
        if (isNaN(itemId)) return false;

        const batchNo = item.batch_no || '';
        const expDate = item.exp_date ? (typeof item.exp_date === 'string' ? item.exp_date.substring(0, 10) : '') : '';
        const itemMrp = parseFloat(item.mrp || 0);
        const itemSell = parseFloat(item.sell_price || item.unit_price || 0);

        // Prevent selling expired items (Task 2)
        if (expDate) {
            const todayStr = new Date().toISOString().substring(0, 10);
            if (expDate < todayStr) {
                showNotification(`Cannot add expired item: "${item.name || item.productname || 'Item'}" (Expired on ${expDate}). Selling expired products is strictly prohibited.`, 'danger');
                if (typeof sound !== 'undefined' && sound.error) sound.error();
                return false;
            }
        }

        const hasBatch = !!(batchNo || expDate || (item.batch_stock !== undefined && item.batch_stock !== null && item.batch_stock !== ''));
        const allowNeg = hasBatch ? false : (isAllowNegative(item.allow_negative_stock) || state.cart.some(c => c.id === itemId && isAllowNegative(c.allow_negative_stock)));
        let availableStock = null;
        if (item.batch_stock !== undefined && item.batch_stock !== null && item.batch_stock !== '') {
            availableStock = parseFloat(item.batch_stock);
        } else if (item.stock !== undefined && item.stock !== null) {
            availableStock = parseFloat(item.stock);
        } else if (item.current_stock !== undefined && item.current_stock !== null) {
            availableStock = parseFloat(item.current_stock);
        } else if (item.qty !== undefined && item.qty !== null) {
            availableStock = parseFloat(item.qty);
        } else {
            const inCart = state.cart.find(c => {
                if (c.id !== itemId) return false;
                if ((c.batch_no || '') !== batchNo) return false;
                if ((c.exp_date || '') !== expDate) return false;
                const cMrp = parseFloat(c.mrp || 0);
                if ((itemMrp > 0 || cMrp > 0) && Math.abs(cMrp - itemMrp) > 0.01) return false;
                return (c.batch_stock !== undefined && c.batch_stock !== null);
            });
            if (inCart) {
                availableStock = parseFloat(inCart.batch_stock);
            } else {
                const inCartGeneral = state.cart.find(c => c.id === itemId && c.stock !== undefined && c.stock !== null);
                if (inCartGeneral) availableStock = parseFloat(inCartGeneral.stock);
            }
        }

        const existingIdx = state.cart.findIndex(c => {
            if (c.id !== itemId) return false;
            if ((c.batch_no || '') !== batchNo) return false;
            if ((c.exp_date || '') !== expDate) return false;

            const cMrp = parseFloat(c.mrp || 0);
            if ((itemMrp > 0 || cMrp > 0) && Math.abs(cMrp - itemMrp) > 0.01) {
                return false;
            }

            const cSell = parseFloat(c.sell_price || c.unit_price || 0);
            if ((itemSell > 0 || cSell > 0) && Math.abs(cSell - itemSell) > 0.01) {
                return false;
            }

            // Do not merge if discount rates differ (e.g. 20% vs 30% vs 100% Free)
            const cDiscPct = parseFloat(c.disc_percent || 0);
            const itemDiscPct = parseFloat(item.disc_percent || 0);
            if (Math.abs(cDiscPct - itemDiscPct) > 0.01) {
                return false;
            }

            return true;
        });

        let targetIdx = -1;

        if (existingIdx !== -1) {
            if (availableStock === null && state.cart[existingIdx].stock !== undefined && state.cart[existingIdx].stock !== null) {
                availableStock = parseFloat(state.cart[existingIdx].stock);
            }
            const currentItemTotal = getTotalCartQtyForItem(itemId, -1, batchNo || null, expDate || null, itemMrp || null);
            const proposedTotal = currentItemTotal + 1;
            if (!allowNeg && availableStock !== null && proposedTotal > availableStock + 0.0001) {
                const availDisp = (availableStock === parseInt(availableStock, 10)) ? parseInt(availableStock, 10) : availableStock;
                let otherStockHint = '';
                if (Array.isArray(item.other_stocks) && item.other_stocks.length > 0) {
                    let availBranches = item.other_stocks.filter(s => parseFloat(s.stock || 0) > 0);
                    if (availBranches.length > 0) {
                        otherStockHint = ' | Available in other branch: ' + availBranches.map(s => `${s.branch_name} (${parseFloat(s.stock)})`).join(', ');
                    }
                }
                const errMsg = availableStock <= 0
                    ? `Cannot add item. "${item.name || state.cart[existingIdx].name || 'Item'}" is out of stock (${availDisp} available).${otherStockHint}`
                    : `Insufficient stock for "${item.name || state.cart[existingIdx].name || 'Item'}". Only ${availDisp} units are available.`;
                showNotification(errMsg, 'danger');
                if (typeof sound !== 'undefined' && sound.error) sound.error();
                return false;
            }

            if (state.cart[existingIdx].qty === '' || state.cart[existingIdx].qty === null || state.cart[existingIdx].qty === undefined) {
                targetIdx = existingIdx;
            } else {
                state.cart[existingIdx].qty = (parseFloat(state.cart[existingIdx].qty) || 0) + 1;
                if (availableStock !== null) {
                    state.cart[existingIdx].stock = availableStock;
                    if (batchNo) state.cart[existingIdx].batch_stock = availableStock;
                }
                recalculateRow(existingIdx, 'qty');
                targetIdx = existingIdx;
            }
        } else {
            const currentItemTotal = getTotalCartQtyForItem(itemId, -1, batchNo || null, expDate || null, itemMrp || null);
            const proposedTotal = currentItemTotal + 1;
            if (!allowNeg && availableStock !== null && proposedTotal > availableStock + 0.0001) {
                const availDisp = (availableStock === parseInt(availableStock, 10)) ? parseInt(availableStock, 10) : availableStock;
                let otherStockHint = '';
                if (Array.isArray(item.other_stocks) && item.other_stocks.length > 0) {
                    let availBranches = item.other_stocks.filter(s => parseFloat(s.stock || 0) > 0);
                    if (availBranches.length > 0) {
                        otherStockHint = ' | Available in other branch: ' + availBranches.map(s => `${s.branch_name} (${parseFloat(s.stock)})`).join(', ');
                    }
                }
                const errMsg = availableStock <= 0
                    ? `Cannot add item. "${item.name || item.productname || 'Item'}" is out of stock (${availDisp} available).${otherStockHint}`
                    : `Insufficient stock for "${item.name || item.productname || 'Item'}". Only ${availDisp} units are available.`;
                showNotification(errMsg, 'danger');
                if (typeof sound !== 'undefined' && sound.error) sound.error();
                return false;
            }

            if (availableStock !== null && availableStock <= 0) {
                const availDisp = (availableStock === parseInt(availableStock, 10)) ? parseInt(availableStock, 10) : availableStock;
                let otherStockHint = '';
                if (Array.isArray(item.other_stocks) && item.other_stocks.length > 0) {
                    let availBranches = item.other_stocks.filter(s => parseFloat(s.stock || 0) > 0);
                    if (availBranches.length > 0) {
                        otherStockHint = ' | Available in other branch: ' + availBranches.map(s => `${s.branch_name} (${parseFloat(s.stock)})`).join(', ');
                    }
                }
                showNotification(`Cannot add item. "${item.name || item.productname || 'Item'}" is out of stock (${availDisp} available).${otherStockHint}`, 'danger');
                if (typeof sound !== 'undefined' && sound.error) sound.error();
                return false;
            }

            const finalMrp = parseFloat(item.mrp || item.sell_price || 0);
            let finalSell = parseFloat(item.sell_price || item.mrp || 0);
            if (finalMrp > 0 && finalSell > finalMrp) {
                finalSell = finalMrp;
            }

            const newItem = {
                id: itemId,
                name: item.name || item.productname || 'Unknown Item',
                code: item.item_code || item.code || item.ean_upc_code || item.barcode || '',
                batch_no: batchNo,
                batch_stock: (item.batch_stock !== undefined && item.batch_stock !== null) ? parseFloat(item.batch_stock) : null,
                exp_date: expDate,
                sell_price: finalSell,
                mrp: finalMrp,
                qty: '',
                stock: availableStock,
                allow_negative_stock: allowNeg,
                gst_percent: parseFloat(item.gst_percent || 0),
                disc_percent: parseFloat(item.disc_percent || 0),
                disc_amount: parseFloat(item.disc_amount || 0),
                consumption_category: item.consumption_category || null,
                default_cycle_days: item.default_cycle_days ? parseInt(item.default_cycle_days, 10) : null,
                multiply_cycle_by_qty: item.multiply_cycle_by_qty !== undefined ? !!item.multiply_cycle_by_qty : true,
                cycle_days: item.default_cycle_days ? parseInt(item.default_cycle_days, 10) : null,
                cycle_source: item.default_cycle_days ? 'master' : null,
                override_cycle_days: null
            };
            state.cart.push(newItem);
            targetIdx = state.cart.length - 1;
            renderCart();
            scheduleConsumptionCycleRefresh();
        }

        state.last_added_idx = targetIdx;

        // Auto-focus Qty field of the added/selected item and select text (Task 5)
        focusRowQty(targetIdx);
        setTimeout(() => focusRowQty(targetIdx), 50);
        setTimeout(() => focusRowQty(targetIdx), 150);

        return true;
    }

    function recalculateRow(idx, source) {
        const item = state.cart[idx];
        if (!item) return;

        const qtyNum = parseFloat(item.qty) || 0;
        const base = Math.max(0, qtyNum * item.sell_price);

        if (item.disc_percent > 100) item.disc_percent = 100;
        if (item.disc_percent < 0) item.disc_percent = 0;
        if (base > 0 && item.disc_amount > base) item.disc_amount = base;
        if (item.disc_amount < 0) item.disc_amount = 0;

        if (source === 'percent') {
            if (base > 0 && item.disc_percent > 0) {
                item.disc_amount = Math.min(base, Math.round((base * item.disc_percent / 100) * 100) / 100);
            } else {
                item.disc_amount = 0;
            }
        } else if (source === 'amount') {
            if (base > 0 && item.disc_amount > 0) {
                item.disc_percent = Math.min(100, Math.round(((item.disc_amount / base) * 100) * 100) / 100);
            } else {
                item.disc_percent = 0;
            }
        } else { // qty changed
            if (item.disc_percent > 0 && base > 0) {
                item.disc_amount = Math.min(base, Math.round((base * item.disc_percent / 100) * 100) / 100);
            } else if (item.disc_amount > 0 && base > 0) {
                if (item.disc_amount > base) {
                    item.disc_amount = base;
                }
                item.disc_percent = Math.min(100, Math.round(((item.disc_amount / base) * 100) * 100) / 100);
            } else if (base <= 0) {
                item.disc_amount = 0;
                item.disc_percent = 0;
            }
        }

        // Update Qty cell
        const qtyCell = cartTableBody ? cartTableBody.querySelector(`.pos-row-qty[data-idx="${idx}"]`) : null;
        if (qtyCell) {
            const qtyInput = qtyCell.querySelector('input');
            const qtyVal = (item.qty === '' || item.qty === null || item.qty === undefined) ? '' : item.qty;
            if (qtyInput) {
                if (source !== 'qty') {
                    qtyInput.value = qtyVal;
                }
            } else {
                qtyCell.innerHTML = (qtyVal !== '' && !isNaN(parseFloat(qtyVal)) && parseFloat(qtyVal) > 0)
                    ? parseInt(qtyVal, 10)
                    : '<span class="text-danger font-weight-bold">Qty</span>';
            }
        }
        if (!item.override_cycle_days && item.consumption_category) {
            scheduleConsumptionCycleRefresh();
        }

        // Update Sell Price cell
        const sellCell = cartTableBody ? cartTableBody.querySelector(`.pos-row-sell-price[data-idx="${idx}"]`) : null;
        if (sellCell) {
            const sellInput = sellCell.querySelector('input');
            if (sellInput) {
                if (source !== 'base') {
                    sellInput.value = item.sell_price > 0 ? item.sell_price : '';
                }
            } else {
                sellCell.textContent = '₹ ' + (item.sell_price || 0).toFixed(2);
            }
        }

        // Update Dis % and Dis Amt cells (whether input or formatted text)
        const pctCell = cartTableBody ? cartTableBody.querySelector(`.pos-row-disc-pct[data-idx="${idx}"]`) : null;
        if (pctCell) {
            const pctInput = pctCell.querySelector('input');
            if (pctInput) {
                if (source !== 'percent') {
                    pctInput.value = item.disc_percent > 0 ? (item.disc_percent % 1 === 0 ? item.disc_percent : item.disc_percent.toFixed(2)) : '';
                }
            } else {
                pctCell.textContent = item.disc_percent > 0 ? (item.disc_percent % 1 === 0 ? item.disc_percent : item.disc_percent.toFixed(2)) + '%' : '0%';
            }
        }
        const amtCell = cartTableBody ? cartTableBody.querySelector(`.pos-row-disc-amt[data-idx="${idx}"]`) : null;
        if (amtCell) {
            const amtInput = amtCell.querySelector('input');
            if (amtInput) {
                if (source !== 'amount') {
                    amtInput.value = item.disc_amount > 0 ? item.disc_amount : '';
                }
            } else {
                amtCell.textContent = '₹ ' + (item.disc_amount || 0).toFixed(2);
            }
        }

        const net = Math.max(0, base - (item.disc_amount || 0));
        const netEl = cartTableBody ? cartTableBody.querySelector(`.pos-row-net[data-idx="${idx}"]`) : null;
        if (netEl) netEl.textContent = '₹ ' + net.toFixed(2);

        updateSummaryUI(computeTotals());

        const payBtns = $('#posPayBtn, #posBtnSaveOnly, #posBtnSaveWhatsApp');
        let hasInvalidQty = false;
        for (let i = 0; i < state.cart.length; i++) {
            const it = state.cart[i];
            const q = it.qty;
            if (q === '' || q === null || q === undefined || isNaN(parseFloat(q)) || parseFloat(q) <= 0) {
                hasInvalidQty = true;
                break;
            }
            if (isItemStockExceeded(it, q, i)) {
                hasInvalidQty = true;
                break;
            }
        }
        payBtns.prop('disabled', hasInvalidQty);
    }

    function updateItemQty(index, delta) {
        if (!state.cart[index]) return;
        const cartItem = state.cart[index];
        const newQty = (parseFloat(cartItem.qty) || 0) + delta;
        if (newQty <= 0) {
            state.cart.splice(index, 1);
            renderCart();
            return;
        }
        if (delta > 0) {
            if (isItemStockExceeded(cartItem, newQty, index)) {
                const stock = getItemStock(cartItem);
                const otherRowsQty = getTotalCartQtyForItem(cartItem, index, cartItem.batch_no || null, cartItem.exp_date || null, cartItem.mrp || null);
                const availRemaining = Math.max(0, stock - otherRowsQty);
                const availDisp = (availRemaining === parseInt(availRemaining, 10)) ? parseInt(availRemaining, 10) : availRemaining;
                const errMsg = availRemaining <= 0
                    ? `Cannot add item. Product is out of stock (${availDisp} available).`
                    : `Insufficient stock. Only ${availDisp} units are available.`;
                showNotification(errMsg, 'danger');
                if (typeof sound !== 'undefined' && sound.error) sound.error();
                return;
            }
        }
        cartItem.qty = newQty;
        recalculateRow(index, 'qty');
        const qtyInput = cartTableBody ? cartTableBody.querySelector(`input.pos-qty-input[data-idx="${index}"]`) : null;
        if (qtyInput) qtyInput.value = newQty;
    }

    function setItemQty(index, val) {
        if (!state.cart[index]) return;
        const q = parseFloat(val);
        if (isNaN(q) || q <= 0) {
            state.cart.splice(index, 1);
            renderCart();
            return;
        }
        const cartItem = state.cart[index];
        const otherRowsQty = getTotalCartQtyForItem(cartItem, index, cartItem.batch_no || null, cartItem.exp_date || null, cartItem.mrp || null);
        const totalRequested = otherRowsQty + q;
        const allowNeg = isAllowNegative(cartItem.allow_negative_stock);
        const stock = (cartItem.batch_stock !== undefined && cartItem.batch_stock !== null && cartItem.batch_stock !== '')
            ? parseFloat(cartItem.batch_stock)
            : (cartItem.stock !== undefined && cartItem.stock !== null ? parseFloat(cartItem.stock) : null);
        if (!allowNeg && stock !== null && totalRequested > stock + 0.0001) {
            const availDisp = (stock === parseInt(stock, 10)) ? parseInt(stock, 10) : stock;
            const errMsg = stock <= 0
                ? `Cannot add item. Product is out of stock (${availDisp} available).`
                : `Insufficient stock. Only ${availDisp} units are available.`;
            showNotification(errMsg, 'danger');
            if (typeof sound !== 'undefined' && sound.error) sound.error();
            return;
        }
        cartItem.qty = q;
        recalculateRow(index, 'qty');
        const qtyInput = cartTableBody ? cartTableBody.querySelector(`input.pos-qty-input[data-idx="${index}"]`) : null;
        if (qtyInput) qtyInput.value = q;
    }

    function removeItem(index) {
        if (!state.cart[index]) return;
        state.cart.splice(index, 1);
        renderCart();
        focusScanner();
    }

    function splitRow(index) {
        const item = state.cart[index];
        if (!item) return;

        const currentQty = parseFloat(item.qty) || 0;
        const allowNeg = isAllowNegative(item.allow_negative_stock);
        const stock = (item.batch_stock !== undefined && item.batch_stock !== null && item.batch_stock !== '')
            ? parseFloat(item.batch_stock)
            : (item.stock !== undefined && item.stock !== null ? parseFloat(item.stock) : null);

        const newRowIdx = index + 1;

        if (currentQty <= 1) {
            // If qty is 1, check stock before duplicating 1 more unit into cart
            const totalRequested = getTotalCartQtyForItem(item, -1, item.batch_no || null, item.exp_date || null, item.mrp || null) + 1;
            if (!allowNeg && stock !== null && totalRequested > stock + 0.0001) {
                const availDisp = (stock === parseInt(stock, 10)) ? parseInt(stock, 10) : stock;
                showNotification(`Cannot duplicate row. Insufficient stock (${availDisp} available).`, 'danger');
                if (typeof sound !== 'undefined' && sound.error) sound.error();
                return;
            }

            const newItem = JSON.parse(JSON.stringify(item));
            newItem.qty = 1;
            newItem.disc_percent = 0;
            newItem.disc_amount = 0;
            state.cart.splice(newRowIdx, 0, newItem);
            recalculateRow(newRowIdx, 'qty');
            renderCart();
            showNotification(`Added new line for "${item.name}" (Qty: 1). You can now apply different discount or make it free (B2G1).`, 'success');
        } else {
            // When currentQty > 1:
            // Decrement 1 unit from existing row, create new row with Qty 1
            state.cart[index].qty = currentQty - 1;
            recalculateRow(index, 'qty');

            const newItem = JSON.parse(JSON.stringify(item));
            newItem.qty = 1;
            newItem.disc_percent = 0;
            newItem.disc_amount = 0;
            state.cart.splice(newRowIdx, 0, newItem);
            recalculateRow(newRowIdx, 'qty');

            renderCart();
            showNotification(`Split 1 unit of "${item.name}" into a new line!`, 'success');
        }

        setTimeout(() => {
            openDiscountPercentInput(newRowIdx);
        }, 120);
    }

    function resetTerminalAll() {
        if (state.cart.length > 0 || state.customer_id) {
            if (!confirm('Are you sure you want to reset terminal? All items, customer, discounts, and payment modes will be cleared.')) {
                return;
            }
        }

        // 1. Clear cart
        state.cart = [];

        // 2. Clear customer
        state.customer_id = null;
        state.customer = null;
        state.customer_pet_id = null;
        const $custSelect = $('#posCustomerSelect');
        if ($custSelect.length) {
            $custSelect.val(null).trigger('change.select2');
        }
        $('#posSelectedCustomerBox').hide();
        $('#posCustomerInvoicesSection').hide();
        $('#posCustomerSearchWrapper').show();
        $('#posSelectedCustPets').hide();
        $('#posTaggedPetId').val('');
        $('#posActiveTaggedPetName').text('None');
        $('#posCustPetChips').empty();
        $('#posPetSelectDropdown').empty();
        state.customer_address_id = null;
        $('#posSelectedCustAddresses').hide();
        $('#posCustAddressSelect').empty();
        $('#posCustAddressPreview').empty();
        $('#posCustMapLinkBtn').attr('href', '#').hide();
        $('#posLoyaltyContainer').hide();
        $('#posCustomerInvoicesTable tbody').empty();

        // 3. Clear prices and discounts
        state.bill_discount = 0;
        state.cash_received = 0;
        if (cashReceivedInput) cashReceivedInput.value = '';
        if ($('#posBillDiscount').length) $('#posBillDiscount').val('');
        if ($('#posRemarks').length) $('#posRemarks').val('');

        // 4. Reset payment mode
        state.tender_mode = null;
        document.querySelectorAll('.pos-tender-btn').forEach(b => b.classList.remove('active'));
        state.split_payments = { cash: 0, card: 0, wallet: 0, credit: 0, wallet_type: 'GPAY' };
        $('#posSplitRowCash, #posSplitRowCard, #posSplitRowWallet, #posSplitRowCredit').hide();
        $('#posSplitDispTotal').text('₹ 0.00');
        $('#posSplitSection').hide();
        toggleTenderControls();

        // 5. Clear scan input
        if (scanInput) scanInput.value = '';

        // 6. Reset Fulfillment, Sales Type to unselected placeholder & Purchase Type to default customer
        state.fulfillment = '';
        state.delivery_type = '';
        $('#posFulfillmentSelect').val('').removeClass('is-invalid border-danger');
        setSalesType('');
        setPurchaseType(window.INITIAL_CUSTOMER?.purchase_type || 'Local');

        // 7. Re-render UI
        renderCart();
        focusScanner();
        showNotification('Terminal reset completely (Items, customer, discounts & tender mode cleared).', 'info');
    }

    const clearCart = resetTerminalAll;
    window.resetTerminalAll = resetTerminalAll;

    // Set Purchase Type (Local vs Interstate from Customer Master) & Tax Mode
    function setPurchaseType(purchaseType) {
        if (!purchaseType) return;
        const normalized = String(purchaseType).trim().toLowerCase() === 'interstate' ? 'Interstate' : 'Local';
        state.purchase_type = normalized;
        const $select = $('#posPurchaseTypeSelect');
        if ($select.length && $select.val() !== normalized) {
            $select.val(normalized);
        }
        const $badge = $('#posPurchaseTypeBadge');
        if ($badge.length) {
            $badge.text(normalized);
            if (normalized === 'Interstate') {
                $badge.removeClass('text-dark').addClass('text-primary font-weight-bolder');
            } else {
                $badge.removeClass('text-primary font-weight-bolder').addClass('text-dark');
            }
        }
        const isInterstate = normalized === 'Interstate';
        const taxLabel = document.getElementById('posTaxLabel');
        if (taxLabel) {
            taxLabel.textContent = isInterstate ? 'Tax (IGST Included)' : 'Tax (GST Included)';
        }
        if (state.cart && state.cart.length > 0) {
            updateSummaryUI(computeTotals());
        }
    }

    // Set Sales Bill Type (Branch-wise, e.g. Retail, Spa, Home, B2B, IPC)
    function setSalesType(salesType) {
        if (!salesType) {
            state.sales_type = '';
            const $select = $('#posSalesTypeSelect');
            if ($select.length && $select.val() !== '') {
                $select.val('');
            }
            const $text = $('#posSalesTypeText');
            const $badge = $('#posSalesTypeBadge');
            if ($text.length) {
                $text.text('-- Select Sales Type --');
            }
            if ($badge.length) {
                $badge.text('-- Select --').removeClass('badge-primary badge-success badge-info badge-warning').addClass('badge-secondary text-white');
            }
            return;
        }
        const normalized = String(salesType).trim();
        state.sales_type = normalized;
        const $select = $('#posSalesTypeSelect');
        if ($select.length && $select.val() !== normalized) {
            $select.val(normalized);
        }
        const $text = $('#posSalesTypeText');
        const $badge = $('#posSalesTypeBadge');
        if ($text.length) {
            $text.text(normalized);
        }
        if ($badge.length) {
            $badge.text(normalized).removeClass('badge-secondary text-white').addClass('badge-light text-dark');
        }
    }

    // Calculations & Rendering
    function computeTotals() {
        let subtotal = 0;
        let totalTax = 0;
        let totalItems = 0;
        const couponDisc = parseFloat(state.coupon_discount) || 0;
        let totalDiscount = (state.bill_discount || 0) + couponDisc;

        state.cart.forEach(item => {
            const qtyNum = parseFloat(item.qty) || 0;
            const base = qtyNum * item.sell_price;
            const lineDisc = item.disc_amount || 0;
            const lineNet = Math.max(0, base - lineDisc);

            subtotal += base;
            totalDiscount += lineDisc;
            totalItems += qtyNum;

            // Included GST calculation
            if (item.gst_percent > 0) {
                const taxPortion = lineNet - (lineNet / (1 + (item.gst_percent / 100)));
                totalTax += taxPortion;
            }
        });

        const discountedSubtotal = Math.max(0, subtotal - totalDiscount);
        const roundedGrandTotal = Math.round(discountedSubtotal);
        const roundOff = roundedGrandTotal - discountedSubtotal;

        return {
            subtotal,
            discount: totalDiscount,
            itemDiscount: totalDiscount - (state.bill_discount || 0) - couponDisc,
            billDiscount: state.bill_discount || 0,
            couponDiscount: couponDisc,
            tax: totalTax,
            roundOff: roundOff,
            grandTotal: roundedGrandTotal,
            totalItems: totalItems
        };
    }

    function renderCart() {
        if (!cartTableBody) return;

        const btnSaveOnly = document.getElementById('posBtnSaveOnly');
        const btnSaveWhatsApp = document.getElementById('posBtnSaveWhatsApp');

        if (state.cart.length === 0) {
            if (state.customer_coupon_id) {
                clearAppliedCoupon(true);
            }
            cartTableBody.innerHTML = '';
            if (emptyCartNotice) emptyCartNotice.style.display = 'flex';
            if (payBtn) payBtn.disabled = true;
            if (btnSaveOnly) btnSaveOnly.disabled = true;
            if (btnSaveWhatsApp) btnSaveWhatsApp.disabled = true;
            updateSummaryUI(computeTotals());
            return;
        }

        if (emptyCartNotice) emptyCartNotice.style.display = 'none';
        if (payBtn) payBtn.disabled = false;
        if (btnSaveOnly) btnSaveOnly.disabled = false;
        if (btnSaveWhatsApp) btnSaveWhatsApp.disabled = false;

        let html = '';
        let hasInvalidQty = false;
        state.cart.forEach((item, idx) => {
            const qtyVal = (item.qty === '' || item.qty === null || item.qty === undefined) ? '' : item.qty;
            const isInvalidQty = (qtyVal === '' || isNaN(parseFloat(qtyVal)) || parseFloat(qtyVal) <= 0);
            if (isInvalidQty) hasInvalidQty = true;

            const qtyNum = parseFloat(qtyVal) || 0;
            const base = qtyNum * item.sell_price;
            const net = Math.max(0, base - (item.disc_amount || 0));
            const expDisplay = item.exp_date ? formatDmyDate(item.exp_date) : '—';
            const discPctDisp = item.disc_percent > 0 ? (item.disc_percent % 1 === 0 ? item.disc_percent : item.disc_percent.toFixed(2)) + '%' : '0%';
            const discAmtDisp = '₹ ' + (item.disc_amount > 0 ? parseFloat(item.disc_amount).toFixed(2) : '0.00');

            const allowNeg = isAllowNegative(item.allow_negative_stock);
            const stock = (item.batch_stock !== undefined && item.batch_stock !== null && item.batch_stock !== '')
                ? parseFloat(item.batch_stock)
                : (item.stock !== undefined && item.stock !== null ? parseFloat(item.stock) : null);
            const otherRowsQty = getTotalCartQtyForItem(item, idx, item.batch_no || null, item.exp_date || null, item.mrp || null);
            const totalRequested = otherRowsQty + (parseFloat(qtyVal) || 0);
            const isStockExceeded = !allowNeg && stock !== null && totalRequested > stock + 0.0001;
            if (isStockExceeded) hasInvalidQty = true;

            let qtyDisp;
            if (isInvalidQty) {
                qtyDisp = '<span class="text-danger font-weight-bold">Qty</span>';
            } else if (isStockExceeded) {
                const availDisp = parseInt(stock, 10);
                qtyDisp = `<span class="text-danger font-weight-bold" title="Insufficient stock (${availDisp} available)">${parseInt(qtyNum, 10)} ⚠️</span>`;
            } else {
                qtyDisp = parseInt(qtyNum, 10);
            }

            const itemCodeDisp = item.code || item.item_code || (item.id ? String(item.id) : '-');
            const batchBadge = item.batch_no
                ? `<button type="button" class="btn btn-xs btn-outline-info ml-1 px-1 py-0 font-weight-bold text-nowrap" style="font-size: 0.72rem; line-height: 1.2;" onclick="window.posEngine.chooseBatchForRow(${idx})" title="Batch: ${escapeHtml(item.batch_no)} (Click to switch batch)"><i class="fas fa-layer-group mr-1"></i>${escapeHtml(item.batch_no)}</button>`
                : '';

            const cycleBadge = buildCycleBadgeHtml(idx, item);

            html += `
                <tr>
                    <td class="text-center font-weight-bold text-muted" style="width: 35px;">${idx + 1}</td>
                    <td class="text-center font-weight-bold" style="width: 75px;">
                        <span class="badge badge-light border font-monospace text-dark" title="Item Code: ${escapeHtml(itemCodeDisp)} (ID: ${item.id})">${escapeHtml(itemCodeDisp)}</span>
                    </td>
                    <td>
                        <div class="d-flex align-items-center justify-content-between flex-wrap">
                            <div class="font-weight-bold text-dark text-truncate" style="max-width: 210px;" title="${escapeHtml(item.name)}">${escapeHtml(item.name)}</div>
                            <div class="d-flex align-items-center"><span class="pos-cycle-slot" data-idx="${idx}">${cycleBadge}</span>${batchBadge}</div>
                        </div>
                    </td>
                    <td class="text-center small text-nowrap ${item.exp_date ? 'font-weight-bold text-dark' : 'text-muted'}" style="width: 105px; white-space: nowrap;">
                        <div>${expDisplay}</div>
                        ${getNearExpiryBadgeHtml(item.exp_date)}
                    </td>
                    <td class="text-center font-weight-bold text-dark pos-row-qty" data-idx="${idx}" tabindex="0" style="width: 70px; cursor: pointer;" title="Click or Tab to edit quantity">
                        ${qtyDisp}
                    </td>
                    <td class="text-right font-weight-bold text-dark pos-row-sell-price ${window.IS_SELL_PRICE_READONLY ? 'pos-sell-price-readonly' : ''}" data-idx="${idx}" ${window.IS_SELL_PRICE_READONLY ? '' : 'tabindex="0"'} style="width: 80px; ${window.IS_SELL_PRICE_READONLY ? 'cursor: default;' : 'cursor: pointer;'}" ${window.IS_SELL_PRICE_READONLY ? 'title="Selling price is read-only"' : 'title="Click or Tab to edit selling price"'}>
                        ₹ ${item.sell_price.toFixed(2)}
                    </td>
                    <td class="text-right text-muted small" style="width: 80px;">
                        ₹ ${item.mrp.toFixed(2)}
                    </td>
                    <td class="text-right text-muted small pos-row-disc-pct" data-idx="${idx}" tabindex="0" style="width: 75px; cursor: pointer;" title="Click or Tab to edit discount %">
                        ${discPctDisp}
                    </td>
                    <td class="text-right text-muted small pos-row-disc-amt" data-idx="${idx}" tabindex="0" style="width: 85px; cursor: pointer;" title="Click or Tab to edit discount amount">
                        ${discAmtDisp}
                    </td>
                    <td class="text-right font-weight-bold text-success pos-row-net" data-idx="${idx}" style="width: 95px; font-size: 0.95rem;">
                        ₹ ${net.toFixed(2)}
                    </td>
                    <td class="text-center text-nowrap" style="width: 65px;">
                        <button type="button" class="btn btn-xs btn-outline-primary shadow-none mr-1" title="Split into new row (Shift 1 qty to separate line for different discount / B2G1 free)" onclick="window.posEngine.splitRow(${idx})">
                            <i class="fas fa-columns"></i>
                        </button>
                        <button type="button" class="btn btn-xs btn-outline-danger shadow-none" title="Remove Item" onclick="window.posEngine.removeRow(${idx})">
                            <i class="fas fa-times"></i>
                        </button>
                    </td>
                </tr>
            `;
        });

        cartTableBody.innerHTML = html;
        if (hasInvalidQty) {
            if (payBtn) payBtn.disabled = true;
            if (btnSaveOnly) btnSaveOnly.disabled = true;
            if (btnSaveWhatsApp) btnSaveWhatsApp.disabled = true;
        }
        const totals = computeTotals();
        updateSummaryUI(totals);
    }

    function updateSummaryUI(totals) {
        if (subtotalEl) subtotalEl.textContent = '₹ ' + totals.subtotal.toFixed(2);
        if (discountEl) discountEl.textContent = '- ₹ ' + (totals.itemDiscount !== undefined ? totals.itemDiscount : totals.discount).toFixed(2);
        if (gstEl) gstEl.textContent = '₹ ' + totals.tax.toFixed(2);
        const taxLabel = document.getElementById('posTaxLabel');
        if (taxLabel) taxLabel.textContent = (state.purchase_type === 'Interstate' || state.sales_type === 'Interstate') ? 'Tax (IGST Included)' : 'Tax (GST Included)';
        if (roundOffEl) roundOffEl.textContent = (totals.roundOff >= 0 ? '+ ₹ ' : '- ₹ ') + Math.abs(totals.roundOff).toFixed(2);
        const couponRow = document.getElementById('posCouponDiscountRow');
        const couponDisp = document.getElementById('posCouponDiscountDisp');
        const couponLbl = document.getElementById('posCouponCodeLabel');
        if (couponRow && !state.edit_id) {
            if ((totals.couponDiscount || 0) > 0) {
                couponRow.style.display = 'flex';
                if (couponLbl) couponLbl.textContent = state.coupon_code || '';
                if (couponDisp) couponDisp.textContent = '- ₹ ' + totals.couponDiscount.toFixed(2);
            } else {
                couponRow.style.display = 'none';
            }
        }
        if (grandTotalEl) grandTotalEl.textContent = '₹ ' + totals.grandTotal.toFixed(2);
        if (itemsCountBadge) itemsCountBadge.textContent = `${totals.totalItems} units`;

        // If Cash mode, update change due
        updateChangeDue();

        // If UPI mode, update QR code in real time
        if (state.tender_mode === 'UPI') {
            generateUpiQrCode();
        }

        // If Split mode, update preview breakdown
        if (state.tender_mode === 'Split') {
            updateSplitPreviewUI();
        }
    }

    function updateChangeDue() {
        if (!changeDueEl) return;
        const total = computeTotals().grandTotal;
        const rec = state.cash_received;
        if (rec > 0 && rec < total - 0.05) {
            const shortAmt = (total - rec).toFixed(2);
            changeDueEl.innerHTML = `<span class="text-danger font-weight-bold">Due: -₹ ${shortAmt}</span>`;
            if (cashReceivedInput) {
                cashReceivedInput.classList.add('border-danger');
            }
        } else {
            const change = Math.max(0, rec - total);
            changeDueEl.textContent = '₹ ' + change.toFixed(2);
            if (cashReceivedInput) {
                cashReceivedInput.classList.remove('border-danger', 'is-invalid');
            }
        }
    }

    // Dynamic UPI QR Code
    function generateUpiQrCode() {
        const qrImg = document.getElementById('posUpiQrImage');
        const qrAmount = document.getElementById('posUpiQrAmount');
        if (!qrImg) return;

        const total = computeTotals().grandTotal;
        if (qrAmount) qrAmount.textContent = '₹ ' + total.toFixed(2);

        // Store VPA - active branch or default configured
        const vpa = (window.BRANCH_UPI_ID || '').trim() || (window.STORE_VPA || 'chandakinfotech@icici');
        const name = encodeURIComponent((window.BRANCH_UPI_NAME || '').trim() || (window.STORE_NAME || 'UrbanPOS'));
        const upiUrl = `upi://pay?pa=${vpa}&pn=${name}&am=${total.toFixed(2)}&cu=INR&tn=UrbanPOS%20Bill`;
        const qrApi = `https://api.qrserver.com/v1/create-qr-code/?size=180x180&data=${encodeURIComponent(upiUrl)}`;
        qrImg.src = qrApi;
    }

    // ==========================================
    // CUSTOMER MANAGEMENT & INVOICES MODAL
    // ==========================================
    let currentCustomerInvoices = [];
    let filteredCustomerInvoices = [];
    let cimCurrentPage = 1;
    const CIM_PAGE_SIZE = 7;
    let lastCustomerSearchTerm = '';
    let posPetIndex = 0;
    let posAddressIndex = 0;

    function refreshPosAddressCardChrome() {
        const $visibleRows = $('#pos-cust-address-rows .pos-address-row').filter(function () {
            return $(this).find('.pos-addr-delete-flag').val() !== '1';
        });
        $('#pos-addr-count-badge').text($visibleRows.length);
        $visibleRows.each(function (i) {
            $(this).find('.pos-addr-idx-label').text('#' + (i + 1));
        });
    }

    function addPosAddressRow(addrData = null) {
        const container = document.getElementById('pos-cust-address-rows');
        if (!container) return;
        const idx = posAddressIndex++;
        const visibleCount = $('#pos-cust-address-rows .pos-address-row').filter(function () {
            return $(this).find('.pos-addr-delete-flag').val() !== '1';
        }).length;
        const isFirst = visibleCount === 0;
        const isPrimary = addrData ? Boolean(addrData.is_primary) : isFirst;
        const areaOptions = $('#posCust_area_id').html() || '<option value="">-- Select Area --</option>';

        const rowType = String(addrData?.address_type || addrData?.type || addrData?.label || (isFirst ? 'Home' : 'Office'));
        const rowLine = escapeHtml(addrData?.address_line || addrData?.line || '');
        const rowState = escapeHtml(addrData?.state || 'Gujarat');
        const rowCity = escapeHtml(addrData?.city || 'Ahmedabad');
        const rowPostal = escapeHtml(addrData?.postal_code || addrData?.pincode || '');
        const rowLandmark = escapeHtml(addrData?.landmark || '');
        const rowMap = escapeHtml(addrData?.google_map_link || '');

        const types = ['Home', 'Office', 'Shop', 'Warehouse', 'Farmhouse', 'Clinic', 'Other'];
        if (rowType && !types.includes(rowType)) {
            types.push(rowType);
        }
        const typeOptionsHtml = types.map(t => `<option value="${escapeHtml(t)}" ${t === rowType ? 'selected' : ''}>${escapeHtml(t)}</option>`).join('');

        const rowHtml = `
            <div class="pos-address-row card mb-3 border shadow-sm" data-index="${idx}">
                <input type="hidden" name="addresses[${idx}][id]" value="${addrData?.id || ''}">
                <input type="hidden" name="addresses[${idx}][_delete]" class="pos-addr-delete-flag" value="0">
                <input type="hidden" name="addresses[${idx}][is_primary]" class="pos-addr-is-primary-hidden" value="${isPrimary ? '1' : '0'}">
                <div class="card-header bg-light d-flex flex-wrap justify-content-between align-items-center py-2 px-3" style="gap: 8px;">
                    <div class="d-flex align-items-center">
                        <span class="badge badge-info mr-2 pos-addr-idx-label">#${visibleCount + 1}</span>
                        <div class="custom-control custom-radio">
                            <input type="radio" id="pos_primary_addr_${idx}" name="pos_primary_address_radio" value="${idx}" class="custom-control-input pos-addr-primary-radio" ${isPrimary ? 'checked' : ''}>
                            <label class="custom-control-label small font-weight-bold text-dark" for="pos_primary_addr_${idx}" style="cursor:pointer;">Default / Primary Address</label>
                        </div>
                    </div>
                    <button type="button" class="btn btn-outline-danger btn-xs pos-addr-remove-btn font-weight-bold" title="Remove Address">
                        <i class="fas fa-trash-alt mr-1"></i> Remove
                    </button>
                </div>
                <div class="card-body p-3">
                    <div class="row">
                        <div class="col-12 col-sm-4 col-md-3 mb-2">
                            <label class="small font-weight-bold mb-1">Address Type <span class="text-danger">*</span></label>
                            <select name="addresses[${idx}][address_type]" class="form-control form-control-sm">${typeOptionsHtml}</select>
                        </div>
                        <div class="col-12 col-sm-8 col-md-5 mb-2">
                            <label class="small font-weight-bold mb-1">Address Line / Flat / Street <span class="text-danger">*</span></label>
                            <input type="text" name="addresses[${idx}][address_line]" class="form-control form-control-sm" placeholder="Flat/Plot No, Society, Street" value="${rowLine}">
                        </div>
                        <div class="col-12 col-md-4 mb-2">
                            <label class="small font-weight-bold mb-1">Area</label>
                            <select name="addresses[${idx}][area_id]" class="form-control form-control-sm pos-addr-area-select">${areaOptions}</select>
                        </div>
                        <div class="col-6 col-md-3 mb-2">
                            <label class="small font-weight-bold mb-1">State</label>
                            <input type="text" name="addresses[${idx}][state]" class="form-control form-control-sm" value="${rowState}" placeholder="Gujarat">
                        </div>
                        <div class="col-6 col-md-3 mb-2">
                            <label class="small font-weight-bold mb-1">City</label>
                            <input type="text" name="addresses[${idx}][city]" class="form-control form-control-sm" value="${rowCity}" placeholder="Ahmedabad">
                        </div>
                        <div class="col-6 col-md-3 mb-2">
                            <label class="small font-weight-bold mb-1">Pincode</label>
                            <input type="text" name="addresses[${idx}][postal_code]" class="form-control form-control-sm" placeholder="380005" value="${rowPostal}">
                        </div>
                        <div class="col-6 col-md-3 mb-2">
                            <label class="small font-weight-bold mb-1">Landmark</label>
                            <input type="text" name="addresses[${idx}][landmark]" class="form-control form-control-sm" placeholder="Near..." value="${rowLandmark}">
                        </div>
                        <div class="col-12 mb-0">
                            <label class="small font-weight-bold mb-1"><i class="fas fa-map-pin text-danger mr-1"></i> Google Map Link</label>
                            <div class="input-group input-group-sm">
                                <input type="url" name="addresses[${idx}][google_map_link]" class="form-control form-control-sm pos-addr-map-input" placeholder="https://maps.google.com/?q=... or https://maps.app.goo.gl/..." value="${rowMap}">
                                ${rowMap ? `<div class="input-group-append"><a href="${rowMap}" target="_blank" rel="noopener" class="btn btn-outline-secondary btn-sm"><i class="fas fa-external-link-alt"></i> Open</a></div>` : ''}
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        `;
        const wrapper = document.createElement('div');
        wrapper.innerHTML = rowHtml.trim();
        const rowEl = wrapper.firstElementChild;
        container.appendChild(rowEl);

        if (addrData?.area_id) {
            $(rowEl).find('.pos-addr-area-select').val(String(addrData.area_id));
        }
        refreshPosAddressCardChrome();
    }

    $(document).on('click', '#posAddAddressRowBtn', function () {
        addPosAddressRow({ address_type: 'Office', state: 'Gujarat', city: 'Ahmedabad', is_primary: false });
    });

    $(document).on('change', '.pos-addr-primary-radio', function () {
        const $selectedRow = $(this).closest('.pos-address-row');
        $('#pos-cust-address-rows .pos-address-row').each(function () {
            $(this).find('.pos-addr-is-primary-hidden').val(this === $selectedRow[0] ? '1' : '0');
        });
    });

    $(document).on('click', '.pos-addr-remove-btn', function () {
        const $row = $(this).closest('.pos-address-row');
        const wasPrimary = $row.find('.pos-addr-is-primary-hidden').val() === '1';
        const idVal = $row.find('input[name*="[id]"]').val();
        if (idVal) {
            $row.find('.pos-addr-delete-flag').val('1');
            $row.find('.pos-addr-is-primary-hidden').val('0');
            $row.hide();
        } else {
            $row.remove();
        }
        if (wasPrimary) {
            const $firstVis = $('#pos-cust-address-rows .pos-address-row').filter(function () {
                return $(this).find('.pos-addr-delete-flag').val() !== '1';
            }).first();
            if ($firstVis.length) {
                $firstVis.find('.pos-addr-primary-radio').prop('checked', true);
                $firstVis.find('.pos-addr-is-primary-hidden').val('1');
            }
        }
        refreshPosAddressCardChrome();
    });

    function addPetRow(petData = null) {
        const template = document.getElementById('pos-pet-row-template');
        if (!template) return;
        const html = template.innerHTML.replaceAll('__INDEX__', posPetIndex);
        const wrapper = document.createElement('div');
        wrapper.innerHTML = html;
        const row = wrapper.firstElementChild;

        if (petData) {
            row.querySelector('.pos-pet-id').value = petData.id || '';
            if (petData.breed_id) row.querySelector('.pos-pet-breed').value = petData.breed_id;
            if (petData.pet_type_id) row.querySelector('.pos-pet-type').value = petData.pet_type_id;
            row.querySelector('.pos-pet-name').value = petData.name || '';
            row.querySelector('.pos-pet-gender').value = petData.gender || 'Male';
            const ageInput = row.querySelector('.pos-pet-age');
            if (ageInput) ageInput.value = petData.age || '';
            row.querySelector('.pos-pet-remarks').value = petData.remarks || '';
            if (petData.birth_date) {
                let bd = '';
                if (typeof petData.birth_date === 'string') {
                    if (petData.birth_date.includes('T')) {
                        const d = new Date(petData.birth_date);
                        if (!isNaN(d.getTime())) {
                            const y = d.getFullYear();
                            const m = String(d.getMonth() + 1).padStart(2, '0');
                            const day = String(d.getDate()).padStart(2, '0');
                            bd = `${day}-${m}-${y}`;
                        } else {
                            bd = petData.birth_date.substring(0, 10);
                        }
                    } else if (/^\d{4}-\d{2}-\d{2}$/.test(petData.birth_date)) {
                        const parts = petData.birth_date.split('-');
                        bd = `${parts[2]}-${parts[1]}-${parts[0]}`;
                    } else {
                        bd = petData.birth_date;
                    }
                } else if (petData.birth_date && typeof petData.birth_date === 'object') {
                    bd = String(petData.birth_date.value || petData.birth_date);
                }
                const bdInput = row.querySelector('.pos-pet-birthdate');
                if (bdInput) bdInput.value = bd;
            }
        } else {
            const genderSelect = row.querySelector('.pos-pet-gender');
            if (genderSelect) genderSelect.value = 'Male';
        }

        const container = document.getElementById('pos-pet-rows');
        if (container) {
            container.appendChild(row);
            posPetIndex++;
        }
    }

    function initCustomerLogic() {
        const $custSelect = $('#posCustomerSelect');

        // Track search term on input
        $(document).on('input keyup', '.select2-search__field', function () {
            lastCustomerSearchTerm = $.trim($(this).val() || '');
        });

        // Top "+ New Customer" button in right pane
        $('#posHeaderNewCustBtn').on('click', function (e) {
            e.preventDefault();
            openAddCustomerModalWithTerm('');
        });

        // Initialize Select2 with AJAX customer search
        if ($custSelect.length) {
            $custSelect.select2({
                theme: 'bootstrap4',
                placeholder: '-- Search Customer by Name or Mobile --',
                allowClear: true,
                width: '100%',
                ajax: {
                    url: window.CUSTOMER_SEARCH_URL || `${window.APP_URL || ''}/sales/sales-bills/customer-search`,
                    dataType: 'json',
                    delay: 200,
                    data: function (params) {
                        lastCustomerSearchTerm = $.trim(params.term || '');
                        return { q: lastCustomerSearchTerm };
                    },
                    processResults: function (data) {
                        return { results: data.results || [] };
                    },
                    cache: true
                },
                templateResult: function (item) {
                    if (item.loading) return item.text;
                    if (!item.id) return item.text;
                    let mob = item.mobile ? `<span class="badge badge-light border text-muted ml-2"><i class="fas fa-phone mr-1 text-success"></i>${escapeHtml(item.mobile)}</span>` : '';
                    let outHtml = '';
                    /* Outstanding amount temporarily commented out
                    if (item.outstanding_formatted) {
                        if (item.is_pending) {
                            outHtml = `<span class="badge badge-danger ml-2 font-weight-bold" style="font-size: 0.75rem;"><i class="fas fa-exclamation-circle mr-1"></i>Due: ${escapeHtml(item.outstanding_formatted)}</span>`;
                        } else {
                            outHtml = `<span class="badge badge-success ml-2 font-weight-bold" style="font-size: 0.75rem;"><i class="fas fa-check-circle mr-1"></i>Due: ₹ 0.00</span>`;
                        }
                    }
                    */
                    return $(`<div class="d-flex justify-content-between align-items-center py-1">
                        <span><strong>${escapeHtml(item.name || item.text)}</strong>${mob}${outHtml}</span>
                        <small class="text-muted">${item.pets_summary ? '<i class="fas fa-paw text-warning mr-1"></i>' + escapeHtml(item.pets_summary) : ''}</small>
                    </div>`);
                },
                templateSelection: function (item) {
                    if (!item.id) return item.text || '-- Search Customer by Name or Mobile --';
                    return item.name ? (item.mobile ? `${item.name} (${item.mobile})` : item.name) : (item.text || '-- Search Customer by Name or Mobile --');
                },
                language: {
                    noResults: function () {
                        const term = lastCustomerSearchTerm || $('.select2-search__field').val() || '';
                        const safeTerm = escapeHtml(term).replace(/"/g, '&quot;');
                        return `
                            <div class="py-2 px-1 text-center select2-no-results-box">
                                <div class="small text-muted mb-1">Customer not found</div>
                                <button type="button" class="btn btn-xs btn-primary font-weight-bold btn-select2-quick-add" onmousedown="event.preventDefault(); event.stopPropagation(); window.posEngine.triggerCreateCustomer('${safeTerm}');" onclick="event.preventDefault(); event.stopPropagation(); window.posEngine.triggerCreateCustomer('${safeTerm}');">
                                    <i class="fas fa-user-plus mr-1"></i> + Add Customer
                                </button>
                            </div>
                        `;
                    }
                },
                escapeMarkup: function (markup) {
                    return markup;
                }
            });

            // Clear customer selection
            $custSelect.on('select2:clear', function (e) {
                if (state.edit_id && window.EDIT_BILL) {
                    if (e) e.preventDefault();
                    return false;
                }
                state.customer_id = null;
                state.customer = null;
                $('#posSelectedCustomerBox').hide();
                $('#posCustomerInvoicesSection').hide();
                $('#posLoyaltyBadge').hide();
            });

            // Auto-focus search input whenever select2 opens (no need to click field again)
            $custSelect.on('select2:open', function () {
                if (state.edit_id && window.EDIT_BILL) {
                    $custSelect.select2('close');
                    return;
                }
                setTimeout(function () {
                    const searchField = document.querySelector('.select2-container--open .select2-search__field');
                    if (searchField) {
                        searchField.focus();
                    }
                }, 50);
            });

            // Select customer
            $custSelect.on('select2:select change', function (e) {
                if (state.edit_id && window.EDIT_BILL && window.EDIT_BILL.customer_id) {
                    state.customer_id = window.EDIT_BILL.customer_id;
                    if (window.EDIT_BILL.customer) state.customer = window.EDIT_BILL.customer;
                    return;
                }
                const data = e.params ? e.params.data : null;
                const custId = $custSelect.val();
                if (custId) {
                    state.customer_id = custId;
                    if (data && data.name) {
                        const custPayload = {
                            id: custId,
                            name: data.name,
                            mobile: data.mobile || data.phone || '',
                            phone: data.phone || data.mobile || '',
                            sales_type: data.sales_type || 'Local',
                            purchase_type: data.purchase_type || data.sales_type || 'Local',
                            customer_category: data.customer_category || null,
                            shopping_category: data.shopping_category || null,
                            shopping_category_color: data.shopping_category_color || 'badge-secondary',
                            shopping_days_since: (data.shopping_days_since !== undefined ? data.shopping_days_since : null),
                            payment_mode: data.payment_mode || '',
                            is_credit_allowed: data.is_credit_allowed,
                            outstanding: data.outstanding,
                            outstanding_amount: data.outstanding_amount,
                            outstanding_formatted: data.outstanding_formatted,
                            is_pending: data.is_pending,
                            edit_url: data.edit_url || `${window.CUSTOMER_EDIT_BASE_URL || ''}/${custId}/edit`,
                            pets: data.pets || [],
                            pets_summary: data.pets_summary || '',
                            addresses: data.addresses || [],
                            address1: data.address1 || data.address || '',
                            city: data.city || '',
                            state: data.state || ''
                        };
                        state.customer = custPayload;
                        updateSelectedCustomerUI(custPayload);
                    } else {
                        fetchCustomerDetailsAndInvoices(custId);
                    }
                    loadCustomerLoyalty(custId);
                    loadCustomerInvoices(custId);
                }
            });

            // Enter key in Select2 search field when no results found -> close without auto-opening modal
            $(document).on('keydown', '.select2-search__field', function (e) {
                if (e.key === 'Enter') {
                    const hasResults = $('.select2-results__option:not(.select2-results__message)').length > 0;
                    if (!hasResults) {
                        e.preventDefault();
                        $custSelect.select2('close');
                    }
                }
            });

            // Delegated click / mousedown / touch for + Create Customer in Select2 dropdown
            $(document).on('mousedown pointerdown click', '.btn-select2-quick-add, #btnSelect2QuickAdd', function (e) {
                e.preventDefault();
                e.stopPropagation();
                const term = lastCustomerSearchTerm || $('.select2-search__field').val() || '';
                if ($custSelect.length) {
                    $custSelect.select2('close');
                }
                openAddCustomerModalWithTerm(term);
            });
        }

        // Add Pet button handler
        $('#pos-add-pet-detail').on('click', function () {
            addPetRow();
        });

        $(document).on('click', '.pos-remove-pet-btn', function () {
            const row = $(this).closest('.pos-pet-row');
            const deleteFlag = row.find('.pos-pet-delete-flag');
            const petId = row.find('.pos-pet-id').val();
            if (petId) {
                deleteFlag.val('1');
                row.hide();
            } else {
                row.remove();
            }
        });

        // Flexible Pet Birth Date input formatting (DD-MM-YYYY or MM-YYYY)
        $(document).on('input', '.pos-pet-birthdate', function () {
            let val = $(this).val();
            val = val.replace(/[\/\.]/g, '-');
            val = val.replace(/[^0-9\-]/g, '');
            $(this).val(val);
        });

        $(document).on('blur change', '.pos-pet-birthdate', function () {
            let val = $(this).val().trim().replace(/[\/\.]/g, '-');
            if (!val) return;

            // Raw digits without hyphens
            if (/^\d{6}$/.test(val)) {
                // e.g. 102024 -> 10-2024
                val = val.substring(0, 2) + '-' + val.substring(2);
            } else if (/^\d{8}$/.test(val)) {
                // e.g. 15102024 -> 15-10-2024
                val = val.substring(0, 2) + '-' + val.substring(2, 4) + '-' + val.substring(4);
            } else if (/^(\d{1,2})-(\d{4})$/.test(val)) {
                // Pad single digit month: 5-2024 -> 05-2024
                const parts = val.split('-');
                val = parts[0].padStart(2, '0') + '-' + parts[1];
            } else if (/^(\d{1,2})-(\d{1,2})-(\d{4})$/.test(val)) {
                // Pad single digit day or month: 5-8-2024 -> 05-08-2024
                const parts = val.split('-');
                val = parts[0].padStart(2, '0') + '-' + parts[1].padStart(2, '0') + '-' + parts[2];
            }
            $(this).val(val);
        });

        // Edit Customer Button Handler (Opens Edit modal in POS terminal)
        // Smart Collapsible Customer Details Toggle (collapsed by default; saves right-pane height)
        const CUST_COLLAPSE_KEY = 'pos_customer_details_collapsed';
        function setCustomerDetailsCollapsed(collapsed) {
            const $card = $('#posCustomerCard');
            const $icon = $('#posToggleCustomerDetailsIcon');
            const $txt = $('#posToggleCustomerDetailsText');
            if (collapsed) {
                syncCustomerCompactSummary();
                $card.addClass('pos-customer-collapsed');
                $icon.removeClass('fa-chevron-up').addClass('fa-chevron-down');
                $txt.text('Details');
            } else {
                $card.removeClass('pos-customer-collapsed');
                $icon.removeClass('fa-chevron-down').addClass('fa-chevron-up');
                $txt.text('Hide');
            }
            try { localStorage.setItem(CUST_COLLAPSE_KEY, collapsed ? '1' : '0'); } catch (_) {}
        }

        $('#posToggleCustomerDetailsBtn').on('click', function () {
            const isCurrentlyCollapsed = $('#posCustomerCard').hasClass('pos-customer-collapsed');
            setCustomerDetailsCollapsed(!isCurrentlyCollapsed);
        });

        try {
            const savedCollapse = localStorage.getItem(CUST_COLLAPSE_KEY);
            setCustomerDetailsCollapsed(savedCollapse !== '0');
        } catch (_) {
            setCustomerDetailsCollapsed(true);
        }

        // Collapsible POS Remarks Toggle (collapsed by default unless remarks exist)
        const REMARKS_COLLAPSE_KEY = 'pos_remarks_collapsed';
        function syncRemarksPreviewBadge() {
            const val = ($('#posRemarks').val() || '').trim();
            $('#posRemarksPreviewBadge').toggle(val.length > 0);
        }
        function setRemarksCollapsed(collapsed) {
            const $card = $('#posRemarksCard');
            const $icon = $('#posToggleRemarksIcon');
            const $txt = $('#posToggleRemarksText');
            if (!$card.length) return;
            if (collapsed) {
                $card.addClass('pos-remarks-collapsed');
                $icon.removeClass('fa-chevron-up').addClass('fa-chevron-down');
                $txt.text('Details');
            } else {
                $card.removeClass('pos-remarks-collapsed');
                $icon.removeClass('fa-chevron-down').addClass('fa-chevron-up');
                $txt.text('Hide');
            }
            syncRemarksPreviewBadge();
            try { localStorage.setItem(REMARKS_COLLAPSE_KEY, collapsed ? '1' : '0'); } catch (_) {}
        }

        $('#posRemarksHeader').on('click', function () {
            const isCurrentlyCollapsed = $('#posRemarksCard').hasClass('pos-remarks-collapsed');
            setRemarksCollapsed(!isCurrentlyCollapsed);
            if (isCurrentlyCollapsed) {
                setTimeout(() => $('#posRemarks').trigger('focus'), 30);
            }
        });

        $('#posRemarks').on('input change', syncRemarksPreviewBadge);

        try {
            const hasRemarks = ($('#posRemarks').val() || '').trim().length > 0;
            const savedRemarksCollapse = localStorage.getItem(REMARKS_COLLAPSE_KEY);
            setRemarksCollapsed(hasRemarks ? false : (savedRemarksCollapse !== '0'));
        } catch (_) {
            setRemarksCollapsed(true);
        }

        const custCardEl = document.getElementById('posCustomerCard');
        if (custCardEl && window.MutationObserver) {
            let summaryTimer = null;
            new MutationObserver(function () {
                if ($('#posCustomerCard').hasClass('pos-customer-collapsed')) {
                    clearTimeout(summaryTimer);
                    summaryTimer = setTimeout(syncCustomerCompactSummary, 50);
                }
            }).observe(custCardEl, { childList: true, subtree: true, characterData: true });
        }

        $('#posEditCustomerBtn').on('click', function (e) {
            e.preventDefault();
            if (!state.customer_id) return;
            openCustomerEditModal(state.customer_id);
        });

        // Customer Delivery / Address Selector change handler
        $('#posCustAddressSelect').on('change', function () {
            const addrId = $(this).val();
            state.customer_address_id = addrId ? parseInt(addrId, 10) : null;
            const $opt = $(this).find('option:selected');
            const type = $opt.data('type') || 'Home';
            const formatted = $opt.data('formatted') || '';
            const addrState = ($opt.data('state') || '').toString().trim();
            const mapLink = $opt.data('map-link') || state.customer?.google_map_link || '';

            $('#posCustAddressBadge').text(type);
            $('#posCustAddressPreview').html(`<i class="fas fa-map-marker-alt text-danger mr-1"></i> ${escapeHtml(formatted)}`);

            const $mapBtn = $('#posCustMapLinkBtn');
            if (mapLink) {
                const href = /^https?:\/\//i.test(mapLink) ? mapLink : ('https://' + mapLink);
                $mapBtn.attr('href', href).show();
            } else {
                $mapBtn.attr('href', '#').hide();
            }

            // If address state is outside Gujarat, update purchase_type to Interstate
            if (addrState && addrState.toLowerCase() !== 'gujarat') {
                setPurchaseType('Interstate');
            } else if (state.customer && (state.customer.sales_type === 'Local' || state.customer.purchase_type === 'Local')) {
                setPurchaseType('Local');
            }
        });

        // Google Map Link live preview toggle in POS Customer Modal
        $('#posCust_google_map_link').on('input change', function () {
            const val = $(this).val().trim();
            if (val) {
                const mapUrl = /^https?:\/\//i.test(val) ? val : ('https://' + val);
                $('#posCust_map_link_anchor').attr('href', mapUrl);
                $('#posCust_map_preview_btn').show();
            } else {
                $('#posCust_map_preview_btn').hide();
                $('#posCust_map_link_anchor').attr('href', '#');
            }
        });

        // Change customer button -> opens search and immediately focuses input cursor
        $('#posChangeCustomerBtn').on('click', function () {
            $('#posSelectedCustomerBox').hide();
            $('#posCustomerInvoicesSection').hide();
            $('#posCustomerSearchWrapper').show();
            if ($custSelect.length) {
                $custSelect.val(null).trigger('change.select2');
                $custSelect.select2('open');
                setTimeout(function () {
                    const searchField = document.querySelector('.select2-container--open .select2-search__field');
                    if (searchField) {
                        searchField.focus();
                    }
                }, 60);
            }
        });

        // View customer invoices button -> opens modal
        $('#posViewCustomerInvoicesBtn').on('click', function () {
            if (!state.customer_id) return;
            openCustomerInvoicesModal();
        });

        // Add / Edit Customer Form submission
        $('#posQuickCustomerForm').on('submit', function (e) {
            e.preventDefault();

            // Validate Pet Details (Ensure valid gender for any pet row with data)
            $('#pos-pet-rows .pos-pet-row').each(function () {
                if ($(this).find('.pos-pet-delete-flag').val() === '1') return;
                const name = $(this).find('.pos-pet-name').val()?.trim() || '';
                const breed = $(this).find('select[name*="[breed_id]"]').val() || '';
                const petType = $(this).find('select[name*="[pet_type_id]"]').val() || '';
                const gender = $(this).find('.pos-pet-gender').val() || '';
                const birthDate = $(this).find('.pos-pet-birthdate').val()?.trim() || '';
                const remarks = $(this).find('.pos-pet-remarks').val()?.trim() || '';

                const hasData = name || breed || petType || birthDate || remarks;
                if (hasData && (!gender || (gender !== 'Male' && gender !== 'Female'))) {
                    $(this).find('.pos-pet-gender').val('Male');
                }
            });

            const custId = $('#posCustId').val();
            const isEdit = Boolean(custId);

            const formData = $(this).serialize();
            const url = isEdit 
                ? `${window.CUSTOMER_QUICK_BASE_URL || (window.APP_URL + '/sales/sales-bills/quick-customer')}/${custId}`
                : `${window.CUSTOMER_QUICK_SAVE_URL || (window.APP_URL + '/sales/sales-bills/quick-customer')}`;

            const $submitBtn = $('#posSaveCustomerBtn');
            $submitBtn.prop('disabled', true).html('<i class="fas fa-spinner fa-spin mr-1"></i> Saving...');
            $('#posCustFormAlert').addClass('d-none');

            $.ajax({
                url: url,
                method: 'POST',
                headers: {
                    'X-CSRF-TOKEN': window.CSRF_TOKEN || $('meta[name="csrf-token"]').attr('content'),
                    'Accept': 'application/json'
                },
                data: formData,
                success: function (resp) {
                    $submitBtn.prop('disabled', false).html('<i class="fas fa-save mr-1"></i> Save Customer');
                    $('#posAddCustomerModal').modal('hide');

                    const customer = resp.customer || resp;
                    const newCustId = customer.id || custId;
                    const custName = customer.name || $('#posCust_name').val();
                    const custMobile = customer.mobile || $('#posCust_mobile').val();
                    const editUrl = `${window.CUSTOMER_EDIT_BASE_URL || ''}/${newCustId}/edit`;

                    // Update or append select2 option
                    const existingOpt = $('#posCustomerSelect').find(`option[value="${newCustId}"]`);
                    const optText = custMobile ? `${custName} (${custMobile})` : custName;
                    if (existingOpt.length) {
                        existingOpt.text(optText);
                    } else {
                        const newOption = new Option(optText, newCustId, true, true);
                        $('#posCustomerSelect').append(newOption);
                    }
                    $('#posCustomerSelect').val(newCustId).trigger('change.select2');

                    state.customer_id = newCustId;
                    updateSelectedCustomerUI({
                        id: newCustId,
                        name: custName,
                        mobile: custMobile,
                        sales_type: $('#posCust_sales_type').val() || 'Local',
                        edit_url: editUrl,
                        addresses: customer.addresses || [],
                        address1: customer.address1 || '',
                        city: customer.city || '',
                        state: customer.state || '',
                        google_map_link: customer.google_map_link || ''
                    });
                    loadCustomerLoyalty(newCustId);
                    loadCustomerInvoices(newCustId);
                    showNotification(`Customer "${custName}" ${isEdit ? 'updated' : 'created'} successfully!`, 'success');
                    if (typeof Swal !== 'undefined') {
                        Swal.fire({
                            icon: 'success',
                            title: isEdit ? 'Customer Updated' : 'Customer Created',
                            text: `Customer "${custName}" saved successfully!`,
                            timer: 2500,
                            showConfirmButton: false
                        });
                    }
                },
                error: function (xhr) {
                    $submitBtn.prop('disabled', false).html('<i class="fas fa-save mr-1"></i> Save Customer');
                    if (xhr.status === 422 && xhr.responseJSON && xhr.responseJSON.errors) {
                        const errors = xhr.responseJSON.errors;
                        let errorListHtml = '<ul class="mb-0 pl-3 text-left">';
                        let firstInvalidInput = null;
                        for (const [field, messages] of Object.entries(errors)) {
                            const fieldSelector = field.includes('.') 
                                ? `[name^="${field.split('.')[0]}"]` 
                                : `[name="${field}"]`;
                            
                            messages.forEach(msg => {
                                errorListHtml += `<li>${escapeHtml(msg)}</li>`;
                            });
                            if (!firstInvalidInput) {
                                firstInvalidInput = $(fieldSelector);
                            }
                        }
                        errorListHtml += '</ul>';
                        $('#posCustFormAlertText').html(errorListHtml);
                        $('#posCustFormAlert').removeClass('d-none');

                        if (typeof Swal !== 'undefined') {
                            Swal.fire({
                                icon: 'error',
                                title: 'Validation Error',
                                html: errorListHtml,
                                confirmButtonColor: '#d33'
                            });
                        }

                        // Switch to the tab containing the first invalid input
                        if (firstInvalidInput && firstInvalidInput.length) {
                            const pane = firstInvalidInput.closest('.tab-pane');
                            if (pane.length) {
                                const paneId = pane.attr('id');
                                $(`#posCustTabNav a[href="#${paneId}"]`).tab('show');
                            }
                            firstInvalidInput.focus();
                        }
                    } else {
                        const msg = (xhr.responseJSON && xhr.responseJSON.message) 
                            ? xhr.responseJSON.message 
                            : 'An error occurred while saving customer.';
                        $('#posCustFormAlertText').text(msg);
                        $('#posCustFormAlert').removeClass('d-none');

                        if (typeof Swal !== 'undefined') {
                            Swal.fire({
                                icon: 'error',
                                title: 'Save Failed',
                                text: msg,
                                confirmButtonColor: '#d33'
                            });
                        }
                    }
                }
            });
        });

        // Initialize with default customer if present
        if (window.INITIAL_CUSTOMER && window.INITIAL_CUSTOMER.id) {
            updateSelectedCustomerUI(window.INITIAL_CUSTOMER);
            loadCustomerLoyalty(window.INITIAL_CUSTOMER.id);
            loadCustomerInvoices(window.INITIAL_CUSTOMER.id);
        }
    }

    function getCustomerCategoryChipsHtml(customer) {
    const chips = [];
    const custCat = customer && customer.customer_category ? String(customer.customer_category).trim() : '';
    if (custCat) {
        const lower = custCat.toLowerCase();
        let cls = 'badge-secondary';
        if (lower.includes('diamond')) cls = 'badge-info';
        else if (lower.includes('platinum')) cls = 'badge-primary';
        else if (lower.includes('gold')) cls = 'badge-warning text-dark';
        else if (lower.includes('silver')) cls = 'badge-light border text-dark';
        else if (lower.includes('bronze')) cls = 'badge-secondary';
        chips.push(`<span class="badge ${cls} px-2 py-1" title="Customer Category"><i class="fas fa-crown mr-1"></i>${escapeHtml(custCat)}</span>`);
    }
    const shopCat = customer && customer.shopping_category ? String(customer.shopping_category).trim() : '';
    if (shopCat) {
        const colorCls = customer.shopping_category_color || 'badge-secondary';
        const daysText = (customer.shopping_days_since !== null && customer.shopping_days_since !== undefined) ? ` (${customer.shopping_days_since}d)` : '';
        chips.push(`<span class="badge ${escapeHtml(colorCls)} px-2 py-1" title="Shopping Category (Follow-Up)"><i class="fas fa-circle mr-1" style="font-size:0.55rem;"></i>${escapeHtml(shopCat)}${escapeHtml(daysText)}</span>`);
    }
    return chips;
    }

    function syncCustomerCompactSummary() {
    const $summary = $('#posCustomerCompactSummary');
    if (!$summary.length) return;
    const chips = getCustomerCategoryChipsHtml(state.customer);
    const balText = $.trim($('#posCustomerOutstandingBadge').text());
    if (balText) {
        const isPending = $('#posCustomerOutstandingBadge').hasClass('badge-danger');
        chips.push(`<span class="badge ${isPending ? 'badge-danger' : 'badge-light border text-success'} px-2 py-1">${escapeHtml(balText)}</span>`);
    }
    const petName = $.trim($('#posActiveTaggedPetName').text());
    if (petName && petName !== 'None') {
        chips.push(`<span class="badge badge-warning text-dark px-2 py-1"><i class="fas fa-paw mr-1"></i>${escapeHtml(petName)}</span>`);
    }
    const invText = $.trim($('#posCustomerTotalInvoicesCount').text());
    if (invText && invText !== '0') {
        chips.push(`<span class="badge badge-info px-2 py-1"><i class="fas fa-file-invoice mr-1"></i>${escapeHtml(invText)}</span>`);
    }
    $summary.html(chips.join(''));
    }

    function updateSelectedCustomerUI(customer) {
        if (!customer) return;
        state.customer = customer;
        if (!state.customer_id && customer.id) {
            state.customer_id = customer.id;
        }
        // Sales Bill Type is branch-wise (Retail, Spa, Home, etc.), customer sets purchase_type (Local/Interstate)
        if (customer.purchase_type || customer.sales_type) {
            setPurchaseType(customer.purchase_type || customer.sales_type);
        }
        $('#posCustomerSearchWrapper').show();
        $('#posSelectedCustomerBox').show();
        $('#posCustomerInvoicesSection').show();

        $('#posSelectedCustName').text(customer.name || 'Walk-in Customer');
        $('#posSelectedCustMobile span').text(customer.mobile || 'No mobile');
        $('#posCustomerCategoryBadges').html(getCustomerCategoryChipsHtml(customer).join(''));
        $('#posEditCustomerBtn').attr('data-id', customer.id);
        if (typeof syncCustomerCompactSummary === 'function') {
            syncCustomerCompactSummary();
        }

        if (customer.outstanding || typeof customer.outstanding_amount !== 'undefined') {
            updateCustomerOutstandingBadge(customer.outstanding || {
                amount: customer.outstanding_amount,
                formatted: customer.outstanding_formatted,
                is_pending: customer.is_pending
            });
        }

        if (typeof customer.is_credit_allowed !== 'undefined') {
            state.customer_is_credit_allowed = Boolean(customer.is_credit_allowed);
        } else if (customer.payment_mode) {
            const pm = customer.payment_mode.toLowerCase().trim();
            state.customer_is_credit_allowed = !['no credit', 'cash only'].includes(pm);
        } else {
            state.customer_is_credit_allowed = true;
        }
        state.customer_payment_mode = customer.payment_mode || '';

        if (state.customer_is_credit_allowed === false && state.tender_mode === 'Credit') {
            state.tender_mode = null;
            document.querySelectorAll('.pos-tender-btn').forEach(b => b.classList.remove('active'));
            toggleTenderControls();
        }

        // Update Pet Tagging & Selection Chips (F1 Shortcut)
        const pets = customer.pets || [];
        if (pets.length > 0) {
            $('#posSelectedCustPets').show();
            let chipsHtml = '';
            let dropdownHtml = '<option value="">-- Select Pet to Tag (or None) --</option>';

            // If only 1 pet exists and no pet currently tagged, auto-tag it!
            if (pets.length === 1 && !state.customer_pet_id) {
                state.customer_pet_id = pets[0].id;
                $('#posTaggedPetId').val(pets[0].id);
            }

            let taggedPetFound = false;

            pets.forEach(function (p) {
                const isTagged = (state.customer_pet_id && (parseInt(state.customer_pet_id, 10) === parseInt(p.id, 10)));
                if (isTagged) taggedPetFound = true;
                const petName = p.name || 'Pet';
                const breed = p.breed ? `(${p.breed})` : (p.type ? `(${p.type})` : '');
                const activeClass = isTagged ? 'active btn-success text-white' : 'btn-outline-primary';

                chipsHtml += `<button type="button" 
                    class="btn btn-xs ${activeClass} pos-pet-chip mr-1 mb-1 font-weight-bold" 
                    data-id="${p.id}" 
                    data-name="${escapeHtml(petName)}" 
                    data-breed="${escapeHtml(breed)}"
                    style="border-radius: 12px; font-size: 0.75rem;">
                    🐾 ${escapeHtml(petName)} ${escapeHtml(breed)}
                </button>`;

                dropdownHtml += `<option value="${p.id}" ${isTagged ? 'selected' : ''}>
                    ${escapeHtml(petName)} ${escapeHtml(breed)}
                </option>`;
            });

            $('#posCustPetChips').html(chipsHtml);
            $('#posPetSelectDropdown').html(dropdownHtml);

            if (state.customer_pet_id && taggedPetFound) {
                const curPet = pets.find(p => parseInt(p.id, 10) === parseInt(state.customer_pet_id, 10));
                const petDesc = curPet ? `${curPet.name || 'Pet'} ${curPet.breed ? '('+curPet.breed+')' : ''}` : 'Tagged';
                $('#posActiveTaggedPetName').text(petDesc);
                $('#posActiveTaggedPetBox').show();
                $('#posCustPetChips').toggle(pets.length > 1);
            } else {
                state.customer_pet_id = null;
                $('#posTaggedPetId').val('');
                $('#posActiveTaggedPetName').text('None');
                $('#posActiveTaggedPetBox').hide();
                $('#posCustPetChips').show();
            }
        } else {
            state.customer_pet_id = null;
            $('#posTaggedPetId').val('');
            $('#posSelectedCustPets').hide();
            $('#posCustPetChips').empty();
            $('#posPetSelectDropdown').empty();
        }

        // Update Customer Delivery / Multiple Addresses Selector
        const addresses = customer.addresses || [];
        const $addrBox = $('#posSelectedCustAddresses');
        const $addrSelect = $('#posCustAddressSelect');
        const $addrPreview = $('#posCustAddressPreview');
        const $addrBadge = $('#posCustAddressBadge');
        const $mapBtn = $('#posCustMapLinkBtn');

        function updateMapButton(link) {
            const trimmed = (link || '').toString().trim();
            if (trimmed) {
                const href = /^https?:\/\//i.test(trimmed) ? trimmed : ('https://' + trimmed);
                $mapBtn.attr('href', href).show();
            } else {
                $mapBtn.attr('href', '#').hide();
            }
        }

        if ($addrBox.length) {
            if (addresses.length > 0) {
                $addrBox[0].style.setProperty('display', 'block', 'important');
                $addrSelect.show();
                let addrOptsHtml = '';
                addresses.forEach(function (a) {
                    const isPrim = Boolean(a.is_primary);
                    const typeLabel = a.type || a.address_type || 'Home';
                    const lineText = a.line || a.address_line || '';
                    const areaName = a.area || a.area_name || '';
                    const formattedText = a.formatted || a.formatted_address || lineText;
                    const areaPart = areaName ? ` - ${areaName}` : '';
                    const defaultTag = isPrim ? ' (Default)' : '';
                    const mapLink = a.google_map_link || customer.google_map_link || '';
                    addrOptsHtml += `<option value="${a.id}" data-type="${escapeHtml(typeLabel)}" data-formatted="${escapeHtml(formattedText)}" data-state="${escapeHtml(a.state || 'Gujarat')}" data-map-link="${escapeHtml(mapLink)}" ${isPrim ? 'selected' : ''}>
                        [${escapeHtml(typeLabel)}] ${escapeHtml(lineText || areaName || 'Address')}${escapeHtml(areaPart)}${defaultTag}
                    </option>`;
                });
                $addrSelect.html(addrOptsHtml);

                const editAddrId = (window.EDIT_BILL && window.EDIT_BILL.customer_address_id) ? parseInt(window.EDIT_BILL.customer_address_id, 10) : null;
                const activeAddr = (editAddrId ? addresses.find(a => parseInt(a.id, 10) === editAddrId) : null) || addresses.find(a => a.is_primary) || addresses[0];
                state.customer_address_id = activeAddr ? activeAddr.id : null;
                if (activeAddr) {
                    $addrSelect.val(activeAddr.id);
                    $addrBadge.text(activeAddr.type || activeAddr.address_type || 'Home');
                    $addrPreview.html(`<i class="fas fa-map-marker-alt text-danger mr-1"></i> ${escapeHtml(activeAddr.formatted || activeAddr.formatted_address || activeAddr.line || activeAddr.address_line || '')}`);
                    updateMapButton(activeAddr.google_map_link || customer.google_map_link);
                } else {
                    updateMapButton(customer.google_map_link);
                }
            } else if (customer.address1 || customer.address || customer.formatted_address) {
                $addrBox[0].style.setProperty('display', 'block', 'important');
                $addrSelect.show();
                state.customer_address_id = null;
                const singleAddr = customer.formatted_address || [customer.address1, customer.city || 'Ahmedabad', customer.state || 'Gujarat'].filter(Boolean).join(', ');
                $addrSelect.html(`<option value="" selected>[Home] ${escapeHtml(singleAddr)}</option>`);
                $addrBadge.text('Home');
                $addrPreview.html(`<i class="fas fa-map-marker-alt text-danger mr-1"></i> ${escapeHtml(singleAddr)}`);
                updateMapButton(customer.google_map_link);
            } else {
                state.customer_address_id = null;
                $addrBox[0].style.setProperty('display', 'none', 'important');
                $addrSelect.empty();
                $addrPreview.empty();
                updateMapButton(null);
            }
        }

        // Load Customer Favorites
        if (customer.id) {
            loadCustomerFavorites(customer.id);
        }
    }

    // POS Pet Tagging Engine (F1 Shortcut)
    window.posTagPet = function(petId = null) {
        if (!state.customer_id) {
            showNotification('Please select a customer first before tagging a pet.', 'warning');
            const $custSelect = $('#posCustomerSelect');
            if ($custSelect.length) $custSelect.select2('open');
            return;
        }
        const chips = document.querySelectorAll('.pos-pet-chip');
        if (!chips || chips.length === 0) {
            showNotification('This customer does not have any registered pets.', 'info');
            return;
        }

        if (petId) {
            state.customer_pet_id = parseInt(petId, 10);
        } else {
            const petIds = Array.from(chips).map(c => parseInt(c.getAttribute('data-id'), 10));
            if (!state.customer_pet_id) {
                state.customer_pet_id = petIds[0];
            } else {
                const curIdx = petIds.indexOf(parseInt(state.customer_pet_id, 10));
                if (curIdx >= 0 && curIdx < petIds.length - 1) {
                    state.customer_pet_id = petIds[curIdx + 1];
                } else {
                    state.customer_pet_id = petIds[0];
                }
            }
        }

        $('#posTaggedPetId').val(state.customer_pet_id || '');

        chips.forEach(chip => {
            const cid = parseInt(chip.getAttribute('data-id'), 10);
            if (cid === state.customer_pet_id) {
                chip.className = 'btn btn-xs active btn-success text-white pos-pet-chip mr-1 mb-1 font-weight-bold';
                const pName = chip.getAttribute('data-name');
                const pBreed = chip.getAttribute('data-breed');
                $('#posActiveTaggedPetName').text(`${pName} ${pBreed}`);
                $('#posActiveTaggedPetBox').show();
                showNotification(`🐾 Tagged Pet: ${pName} ${pBreed}`, 'success');
            } else {
                chip.className = 'btn btn-xs btn-outline-primary pos-pet-chip mr-1 mb-1 font-weight-bold';
            }
        });
        $('#posPetSelectDropdown').val(state.customer_pet_id || '');
    };

    $(document).on('click', '.pos-pet-chip', function (e) {
        e.preventDefault();
        const pId = $(this).attr('data-id');
        if (state.customer_pet_id && parseInt(state.customer_pet_id, 10) === parseInt(pId, 10)) {
            state.customer_pet_id = null;
            $('#posTaggedPetId').val('');
            $('.pos-pet-chip').removeClass('active btn-success text-white').addClass('btn-outline-primary');
            $('#posActiveTaggedPetBox').hide();
            $('#posCustPetChips').show();
            $('#posPetSelectDropdown').val('');
            showNotification('Pet untagged from sale.', 'info');
        } else {
            window.posTagPet(pId);
        }
    });

    $(document).on('click', '#posClearTaggedPetBtn', function (e) {
        e.preventDefault();
        state.customer_pet_id = null;
        $('#posTaggedPetId').val('');
        $('.pos-pet-chip').removeClass('active btn-success text-white').addClass('btn-outline-primary');
        $('#posActiveTaggedPetBox').hide();
        $('#posCustPetChips').show();
        $('#posPetSelectDropdown').val('');
        showNotification('Pet untagged from sale.', 'info');
    });

    $(document).on('change', '#posPetSelectDropdown', function () {
        const val = $(this).val();
        if (val) {
            window.posTagPet(val);
        } else {
            $('#posClearTaggedPetBtn').trigger('click');
        }
    });

    function openAddCustomerModalWithTerm(term) {
        const form = document.getElementById('posQuickCustomerForm');
        if (form) form.reset();

        $('#posCustId').val('');
        $('#posCustFormMethod').val('POST');
        $('#posCustomerModalTitle').html('<i class="fas fa-user-plus mr-2"></i> Add Customer');
        $('#posCustFormAlert').addClass('d-none');
        $('#pos-pet-rows').empty();
        posPetIndex = 0;
        $('#pos-cust-address-rows').empty();
        posAddressIndex = 0;
        addPosAddressRow({ address_type: 'Home', state: 'Gujarat', city: 'Ahmedabad', is_primary: true });

        // Set default values
        $('#posCust_title').val('Mr');
        $('#posCust_sales_type').val('Local');
        $('#posCust_payment_mode').val('Cash Only');
        $('#posCust_credit_limit').val('1000000');
        $('#posCust_credit_balance').val('0');
        $('#posCust_monthly_credit_balance').val('0');
        $('#posCust_credit_days').val('1000');
        $('#posCust_status').val('1');
        $('#posCust_gst_type').val('Un Register');
        $('#posCust_sms_consent').val('1');
        $('#posCust_country').val('India');
        $('#posCust_customer_type').val('RETAIL INVOICE');
        $('#posCust_google_map_link').val('');
        $('#posCust_map_preview_btn').hide();
        $('#posCust_map_link_anchor').attr('href', '#');

        const activeBranch = state.branch_id || window.CURRENT_USER_BRANCH_ID || '';
        if (activeBranch) {
            $('#posCust_branch_id').val(activeBranch);
        }
        if (!window.IS_GLOBAL_ADMIN && window.CURRENT_USER_BRANCH_ID) {
            $('#posCust_branch_id').val(window.CURRENT_USER_BRANCH_ID);
        }

        const cleanMob = (term || '').replace(/[^0-9]/g, '');
        if (cleanMob.length >= 5) {
            $('#posCust_mobile').val(cleanMob);
            $('#posCust_name').val('');
        } else {
            $('#posCust_name').val(term || '');
            $('#posCust_mobile').val('');
        }

        $('#pos-tab-general-link').tab('show');
        $('#posAddCustomerModal').modal('show');

        setTimeout(() => {
            if (cleanMob.length >= 5) {
                $('#posCust_name').focus();
            } else {
                $('#posCust_mobile').focus();
            }
        }, 350);
    }

    function openCustomerEditModal(custId) {
        if (!custId) return;
        const form = document.getElementById('posQuickCustomerForm');
        if (form) form.reset();

        $('#posCustId').val(custId);
        $('#posCustFormMethod').val('PUT');
        $('#posCustomerModalTitle').html('<i class="fas fa-user-edit mr-2"></i> Edit Customer');
        $('#posCustFormAlert').addClass('d-none');
        $('#pos-pet-rows').empty();
        posPetIndex = 0;
        $('#pos-cust-address-rows').empty();
        posAddressIndex = 0;

        $.ajax({
            url: `${window.CUSTOMER_QUICK_BASE_URL || (window.APP_URL + '/sales/sales-bills/quick-customer')}/${custId}`,
            method: 'GET',
            headers: {
                'Accept': 'application/json'
            },
            success: function (resp) {
                const c = resp.customer || resp;
                $('#posCust_title').val(c.title || 'Mr');
                $('#posCust_name').val(c.name || '');
                $('#posCust_mobile').val(c.mobile || '');
                $('#posCust_customer_category_id').val(c.customer_category_id || c.category_id || '');
                $('#posCust_customer_code').val(c.customer_code || '');
                $('#posCust_sales_type').val(c.sales_type || 'Local');
                $('#posCust_payment_mode').val(c.payment_mode || 'Cash Only');
                $('#posCust_credit_limit').val(c.credit_limit !== undefined && c.credit_limit !== null ? c.credit_limit : 0);
                $('#posCust_credit_balance').val(c.credit_balance !== undefined && c.credit_balance !== null ? c.credit_balance : 0);
                $('#posCust_monthly_credit_balance').val(c.monthly_credit_balance !== undefined && c.monthly_credit_balance !== null ? c.monthly_credit_balance : 0);
                $('#posCust_credit_days').val(c.credit_days !== undefined && c.credit_days !== null ? c.credit_days : 0);
                $('#posCust_branch_id').val(c.branch_id || '');
                if (!window.IS_GLOBAL_ADMIN && window.CURRENT_USER_BRANCH_ID) {
                    $('#posCust_branch_id').val(window.CURRENT_USER_BRANCH_ID);
                }
                $('#posCust_status').val(c.status ? '1' : '0');
                $('#posCust_sales_formula').val(c.sales_formula || '');
                $('#posCust_gst_type').val(c.gst_type || 'Un Register');
                $('#posCust_sms_consent').val(c.sms_consent ? '1' : '0');

                $('#posCust_address1').val(c.address1 || '');
                $('#posCust_area_id').val(c.area_id || '');
                $('#posCust_city').val(c.city || '');
                $('#posCust_state').val(c.state || '');
                $('#posCust_country').val(c.country || 'India');
                $('#posCust_postal_code').val(c.postal_code || '');
                $('#posCust_std_code').val(c.std_code || '');
                $('#posCust_phone').val(c.phone || '');
                $('#posCust_email').val(c.email || '');
                $('#posCust_google_map_link').val(c.google_map_link || '');
                if (c.google_map_link) {
                    $('#posCust_map_preview_btn').show();
                    $('#posCust_map_link_anchor').attr('href', c.google_map_link);
                } else {
                    $('#posCust_map_preview_btn').hide();
                    $('#posCust_map_link_anchor').attr('href', '#');
                }
                $('#posCust_remarks').val(c.remarks || '');
                $('#posCust_gst_no').val(c.gst_no || '');
                $('#posCust_aadhar_no').val(c.aadhar_no || '');
                $('#posCust_pan_no').val(c.pan_no || '');

                $('#posCust_gender').val(c.gender || '');
                $('#posCust_exempted_reason').val(c.exempted_reason || '');
                $('#posCust_customer_type').val(c.customer_type || 'RETAIL INVOICE');

                // Pets population
                const pets = resp.pets || c.pets || [];
                if (pets.length > 0) {
                    pets.forEach(pet => addPetRow(pet));
                }

                // Multiple Addresses population
                $('#pos-cust-address-rows').empty();
                posAddressIndex = 0;
                const addresses = resp.addresses || c.addresses || [];
                if (addresses.length > 0) {
                    addresses.forEach(addr => addPosAddressRow(addr));
                } else {
                    addPosAddressRow({
                        address_type: 'Home',
                        address_line: c.address1 || '',
                        area_id: c.area_id || '',
                        state: c.state || 'Gujarat',
                        city: c.city || 'Ahmedabad',
                        postal_code: c.postal_code || '',
                        google_map_link: c.google_map_link || '',
                        is_primary: true
                    });
                }

                $('#pos-tab-general-link').tab('show');
                $('#posAddCustomerModal').modal('show');
            },
            error: function (err) {
                showNotification('Could not load customer details. Please try again.', 'danger');
            }
        });
    }

    async function fetchCustomerDetailsAndInvoices(custId) {
        if (!custId) return;
        try {
            const brId = getActiveBranchId();
            const url = `${window.CUSTOMER_INVOICES_URL || (window.APP_URL + '/sales/sales-bills/customer-invoices')}/${custId}${brId ? `?branch_id=${brId}` : ''}`;
            const resp = await fetch(url);
            const data = await resp.json();
            if (data) {
                updateSelectedCustomerUI({
                    id: custId,
                    name: data.customer_name,
                    mobile: data.customer_mobile || data.customer_phone || '',
                    phone: data.customer_phone || data.customer_mobile || '',
                    sales_type: data.sales_type || 'Local',
                    purchase_type: data.purchase_type || data.sales_type || 'Local',
                    customer_category: data.customer_category || null,
                    shopping_category: data.shopping_category || null,
                    shopping_category_color: data.shopping_category_color || 'badge-secondary',
                    shopping_days_since: (data.shopping_days_since !== undefined ? data.shopping_days_since : null),
                    payment_mode: data.payment_mode || '',
                    is_credit_allowed: data.is_credit_allowed,
                    outstanding: data.outstanding,
                    outstanding_amount: data.outstanding_amount,
                    outstanding_formatted: data.outstanding_formatted,
                    is_pending: data.is_pending,
                    edit_url: data.customer_edit_url || `${window.CUSTOMER_EDIT_BASE_URL || ''}/${custId}/edit`,
                    pets: data.pets || [],
                    pets_summary: data.pets_summary || '',
                    addresses: data.addresses || [],
                    address1: data.address1 || '',
                    city: data.city || '',
                    state: data.state || ''
                });
                currentCustomerInvoices = data.invoices || [];
                filteredCustomerInvoices = [...currentCustomerInvoices];
                const count = currentCustomerInvoices.length;
                $('#posCustomerTotalInvoicesCount').text(`${count} ${count === 1 ? 'Invoice' : 'Invoices'}`);
                const petSub = data.pets_summary ? ` • 🐾 ${data.pets_summary}` : '';
                $('#cimSubtitle').text(`${data.customer_name || 'Customer'} / ${data.customer_mobile || 'No mobile'}${petSub}`);
            }
        } catch (e) {
            console.error('Failed to fetch customer details', e);
        }
    }

    async function loadCustomerInvoices(custId) {
        if (!custId) return;
        try {
            const brId = getActiveBranchId();
            const url = `${window.CUSTOMER_INVOICES_URL || (window.APP_URL + '/sales/sales-bills/customer-invoices')}/${custId}${brId ? `?branch_id=${brId}` : ''}`;
            const resp = await fetch(url);
            const data = await resp.json();
            if (data) {
                currentCustomerInvoices = data.invoices || [];
                filteredCustomerInvoices = [...currentCustomerInvoices];
                const count = currentCustomerInvoices.length;
                $('#posCustomerTotalInvoicesCount').text(`${count} ${count === 1 ? 'Invoice' : 'Invoices'}`);
                const petSub = data.pets_summary ? ` • 🐾 ${data.pets_summary}` : '';
                $('#cimSubtitle').text(`${data.customer_name || 'Customer'} / ${data.customer_mobile || 'No mobile'}${petSub}`);
                if (data.pets_summary) {
                    $('#posSelectedCustPetsText').text(data.pets_summary);
                    $('#posSelectedCustPets').show();
                } else if (!data.pets || data.pets.length === 0) {
                    $('#posSelectedCustPets').hide();
                }
                if (data.outstanding || typeof data.outstanding_amount !== 'undefined') {
                    updateCustomerOutstandingBadge(data.outstanding || {
                        amount: data.outstanding_amount,
                        formatted: data.outstanding_formatted,
                        is_pending: data.is_pending
                    });
                }
                if (state.customer && String(state.customer.id) === String(custId)) {
                    if (data.customer_category !== undefined) state.customer.customer_category = data.customer_category;
                    if (data.shopping_category !== undefined) state.customer.shopping_category = data.shopping_category;
                    if (data.shopping_category_color !== undefined) state.customer.shopping_category_color = data.shopping_category_color;
                    if (data.shopping_days_since !== undefined) state.customer.shopping_days_since = data.shopping_days_since;
                    $('#posCustomerCategoryBadges').html(getCustomerCategoryChipsHtml(state.customer).join(''));
                    if (typeof syncCustomerCompactSummary === 'function') {
                        syncCustomerCompactSummary();
                    }
                }
            }
        } catch (e) {
            console.error('Failed to load customer invoices', e);
        }
    }

    function updateCustomerOutstandingBadge(outstanding) {
        const $wrapper = $('#posCustomerOutstandingWrapper');
        const $badge = $('#posCustomerOutstandingBadge');
        if (!$wrapper.length || !$badge.length) return;

        if (!outstanding) {
            $wrapper.hide();
            return;
        }

        $wrapper.removeClass('d-none').show();
        const amt = typeof outstanding.amount === 'number'
            ? outstanding.amount
            : (parseFloat(outstanding.outstanding_amount) || 0);

        const status = outstanding.status || (amt > 0.01 ? 'pending' : (amt < -0.01 ? 'advance' : 'cleared'));
        const formatted = outstanding.formatted || outstanding.outstanding_formatted || ('₹ ' + Math.abs(amt).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 }));

        if (status === 'pending') {
            $badge.removeClass('badge-success badge-info').addClass('badge-danger')
                .css({ 'font-size': '0.88rem', 'padding': '4px 8px', 'border-radius': '6px' })
                .html(`<i class="fas fa-exclamation-circle mr-1"></i> Pending: ${formatted}`);
        } else if (status === 'advance') {
            $badge.removeClass('badge-success badge-danger').addClass('badge-info')
                .css({ 'font-size': '0.85rem', 'padding': '4px 8px', 'border-radius': '6px' })
                .html(`<i class="fas fa-info-circle mr-1"></i> Advance: ${formatted}`);
        } else {
            $badge.removeClass('badge-danger badge-info').addClass('badge-success')
                .css({ 'font-size': '0.82rem', 'padding': '3px 6px', 'border-radius': '6px' })
                .html(`<i class="fas fa-check-circle mr-1"></i> Pending: ₹ 0.00`);
        }

        if (outstanding.ledger_url) {
            $('#posCustomerOutstandingBadgeContainer').attr('data-ledger-url', outstanding.ledger_url).css('cursor', 'pointer');
        } else {
            $('#posCustomerOutstandingBadgeContainer').removeAttr('data-ledger-url');
        }
    }
    window.posUpdateCustomerOutstandingBadge = updateCustomerOutstandingBadge;

    $(document).on('click', '#posCustomerOutstandingBadgeContainer', function () {
        const ledgerUrl = $(this).attr('data-ledger-url');
        if (ledgerUrl) {
            window.open(ledgerUrl, '_blank');
        } else {
            openCustomerInvoicesModal();
        }
    });

    function openCustomerInvoicesModal() {
        $('#cimSearchInput').val('');
        filteredCustomerInvoices = [...currentCustomerInvoices];
        cimCurrentPage = 1;
        renderCustomerInvoicesTable();
        $('#posCustomerInvoicesModal').modal('show');
    }

    function renderCustomerInvoicesTable() {
        const total = filteredCustomerInvoices.length;
        $('#cimInvoiceCountLabel').text(`${total} invoice${total === 1 ? '' : 's'}`);

        if (total === 0) {
            $('#cimEmptyState').removeClass('d-none');
            $('#cimTableContainer').addClass('d-none');
            $('#cimPrevBtn').prop('disabled', true);
            $('#cimNextBtn').prop('disabled', true);
            return;
        }

        $('#cimEmptyState').addClass('d-none');
        $('#cimTableContainer').removeClass('d-none');

        const totalPages = Math.ceil(total / CIM_PAGE_SIZE) || 1;
        if (cimCurrentPage > totalPages) cimCurrentPage = totalPages;
        if (cimCurrentPage < 1) cimCurrentPage = 1;

        const start = (cimCurrentPage - 1) * CIM_PAGE_SIZE;
        const end = Math.min(start + CIM_PAGE_SIZE, total);
        const pageItems = filteredCustomerInvoices.slice(start, end);

        let rowsHtml = '';
        pageItems.forEach(inv => {
            rowsHtml += `
                <tr>
                    <td class="text-nowrap"><i class="far fa-calendar-alt text-muted mr-1"></i> ${inv.bill_date || ''}</td>
                    <td class="cim-invoice-num font-weight-bold text-dark">${inv.bill_number || ''}</td>
                    <td>${inv.items || 1}</td>
                    <td class="cim-invoice-total font-weight-bold text-dark">₹${inv.total || '0.00'}</td>
                    <td class="text-center text-nowrap">
                        <a href="${inv.view_url}" target="_blank" class="cim-action-btn" title="View Bill Receipt (Opens in new tab)">
                            <i class="far fa-eye"></i>
                        </a>
                        <a href="${inv.print_url}" target="_blank" class="cim-action-btn" title="Print Bill (Opens in new tab)">
                            <i class="fas fa-print"></i>
                        </a>
                    </td>
                </tr>
            `;
        });

        $('#cimTableBody').html(rowsHtml);
        $('#cimPrevBtn').prop('disabled', cimCurrentPage <= 1);
        $('#cimNextBtn').prop('disabled', cimCurrentPage >= totalPages);
    }

    // Modal Search Filter listener
    $(document).on('input', '#cimSearchInput', function () {
        const q = $.trim($(this).val()).toLowerCase();
        if (!q) {
            filteredCustomerInvoices = [...currentCustomerInvoices];
        } else {
            filteredCustomerInvoices = currentCustomerInvoices.filter(inv => {
                return (inv.bill_number && inv.bill_number.toLowerCase().includes(q)) ||
                       (inv.bill_date && inv.bill_date.toLowerCase().includes(q)) ||
                       (inv.total && inv.total.toString().toLowerCase().includes(q));
            });
        }
        cimCurrentPage = 1;
        renderCustomerInvoicesTable();
    });

    // Pagination buttons click
    $(document).on('click', '#cimPrevBtn', function () {
        if (cimCurrentPage > 1) {
            cimCurrentPage--;
            renderCustomerInvoicesTable();
        }
    });

    $(document).on('click', '#cimNextBtn', function () {
        const totalPages = Math.ceil(filteredCustomerInvoices.length / CIM_PAGE_SIZE) || 1;
        if (cimCurrentPage < totalPages) {
            cimCurrentPage++;
            renderCustomerInvoicesTable();
        }
    });

    // =========================================================================
    // Customer Favorite Products (Top Purchased Items)
    // =========================================================================
    let currentCustomerFavorites = [];
    let filteredCustomerFavorites = [];

    async function loadCustomerFavorites(custId) {
        if (!custId) return;
        try {
            const resp = await fetch(`${window.APP_URL || ''}/pos/customer-favorites/${custId}`);
            const data = await resp.json();
            if (data && data.success) {
                currentCustomerFavorites = data.items || [];
                filteredCustomerFavorites = [...currentCustomerFavorites];
                $('#posCustomerFavoritesCount').text(currentCustomerFavorites.length ? `⭐ ${currentCustomerFavorites.length}` : '⭐ 0');
            }
        } catch (e) {
            console.error('Failed to load customer favorites', e);
        }
    }

    function openCustomerFavoritesModal() {
        const custId = $('#posCustomerSelect').val() || $('#posCustId').val();
        if (!custId) {
            showNotification('Please select a customer first.', 'warning');
            return;
        }

        $('#cfmSearchInput').val('');
        $('#cfmLoadingState').removeClass('d-none');
        $('#cfmEmptyState').addClass('d-none');
        $('#cfmTableContainer').addClass('d-none');
        $('#posCustomerFavoritesModal').modal('show');

        fetch(`${window.APP_URL || ''}/pos/customer-favorites/${custId}`)
            .then(res => res.json())
            .then(data => {
                $('#cfmLoadingState').addClass('d-none');
                currentCustomerFavorites = (data && data.items) ? data.items : [];
                filteredCustomerFavorites = [...currentCustomerFavorites];
                $('#posCustomerFavoritesCount').text(currentCustomerFavorites.length ? `⭐ ${currentCustomerFavorites.length}` : '⭐ 0');
                renderCustomerFavoritesTable();
            })
            .catch(err => {
                $('#cfmLoadingState').addClass('d-none');
                $('#cfmEmptyState').removeClass('d-none');
                console.error(err);
            });
    }

    function renderCustomerFavoritesTable() {
        const $tbody = $('#cfmTableBody');
        $tbody.empty();

        if (filteredCustomerFavorites.length === 0) {
            $('#cfmEmptyState').removeClass('d-none');
            $('#cfmTableContainer').addClass('d-none');
            return;
        }

        $('#cfmEmptyState').addClass('d-none');
        $('#cfmTableContainer').removeClass('d-none');

        filteredCustomerFavorites.forEach(function (itm, idx) {
            const stockVal = parseFloat(itm.stock || 0);
            const stockBadge = stockVal > 0 
                ? `<span class="badge badge-success px-2 py-1">${stockVal.toFixed(0)}</span>`
                : `<span class="badge badge-danger px-2 py-1">0</span>`;

            const itemJson = JSON.stringify(itm).replace(/"/g, '&quot;');
            const totalQty = parseFloat(itm.total_qty || 0);
            const totalAmount = parseFloat(itm.total_amount || 0);

            const rowHtml = `<tr>
                <td class="text-center align-middle">${idx + 1}</td>
                <td class="align-middle">
                    <div class="font-weight-bold text-dark" style="font-size: 0.95rem;">${escapeHtml(itm.name)}</div>
                    <div class="text-muted small mt-1">
                        <span class="text-success font-weight-bold mr-2">₹${totalAmount.toFixed(2)} total</span>
                        <span class="badge badge-warning text-dark font-weight-bold">${totalQty.toFixed(0)} pcs</span>
                        ${itm.bills_count ? `<span class="ml-1 text-muted">(${itm.bills_count} bills)</span>` : ''}
                    </div>
                </td>
                <td class="text-center align-middle font-weight-bold text-monospace">${escapeHtml(itm.item_code || itm.ean_upc_code || '—')}</td>
                <td class="text-right align-middle font-weight-bold text-primary">₹${parseFloat(itm.sell_price || 0).toFixed(2)}</td>
                <td class="text-center align-middle">${stockBadge}</td>
                <td class="text-center align-middle">
                    <div class="font-weight-bold text-dark">${totalQty.toFixed(0)} pcs</div>
                    <div class="small font-weight-bold text-success">₹${totalAmount.toFixed(2)} total</div>
                </td>
                <td class="text-center align-middle">
                    <button type="button" class="btn btn-primary btn-sm px-2 py-1 btn-add-fav-to-cart font-weight-bold" data-item="${itemJson}">
                        <i class="fas fa-plus mr-1"></i> Add
                    </button>
                </td>
            </tr>`;
            $tbody.append(rowHtml);
        });
    }

    $(document).on('click', '#posViewCustomerFavoritesBtn', function (e) {
        e.preventDefault();
        openCustomerFavoritesModal();
    });

    $(document).on('input', '#cfmSearchInput', function () {
        const q = String($(this).val() || '').toLowerCase().trim();
        filteredCustomerFavorites = currentCustomerFavorites.filter(item => {
            return (item.name && String(item.name).toLowerCase().includes(q)) ||
                   (item.item_code && String(item.item_code).toLowerCase().includes(q)) ||
                   (item.ean_upc_code && String(item.ean_upc_code).toLowerCase().includes(q));
        });
        renderCustomerFavoritesTable();
    });

    $(document).on('click', '.btn-add-fav-to-cart', function (e) {
        e.preventDefault();
        const raw = $(this).attr('data-item');
        if (raw) {
            try {
                const itemData = JSON.parse(raw);
                if (addItemToCart(itemData)) {
                    const $btn = $(this);
                    $btn.removeClass('btn-primary').addClass('btn-success').html('<i class="fas fa-check mr-1"></i> Added');
                    setTimeout(() => {
                        $btn.removeClass('btn-success').addClass('btn-primary').html('<i class="fas fa-plus mr-1"></i> Add');
                    }, 1200);
                }
            } catch (err) {
                console.error('Error parsing item data', err);
            }
        }
    });

    function clearAppliedCoupon(silent = true) {
        state.customer_coupon_id = null;
        state.coupon_discount = 0;
        state.coupon_code = '';
        $('#posCouponSelect').val('');
        $('#posCouponAppliedBadge').hide();
        $('#posClearCouponBtn').hide();
        $('#posCouponStatusMsg').hide().text('').removeClass('text-success text-danger');
        if (!silent) {
            updateSummaryUI(computeTotals());
            showNotification('Coupon removed from bill', 'info');
        }
    }

    // Customer Loyalty & Available Coupons Load
    async function loadCustomerLoyalty(custId) {
        scheduleConsumptionCycleRefresh();
        const badge = document.getElementById('posLoyaltyBadge');
        const couponsBox = document.getElementById('posCouponsBox');
        clearAppliedCoupon(true);
        if (!custId) {
            if (badge) badge.style.display = 'none';
            if (couponsBox) couponsBox.style.display = 'none';
            return;
        }

        try {
            const channel = String(state.invoice_type || '').toLowerCase().includes('spa') ? 'spa' : 'retail';
            const resp = await fetch(`${window.APP_URL || ''}/sales/sales-bills/customer-loyalty/${custId}?channel=${encodeURIComponent(channel)}&branch_id=${encodeURIComponent(state.branch_id || '')}`);
            const data = await resp.json();
            if (badge) {
                if (data && data.points > 0) {
                    badge.innerHTML = `<i class="fas fa-coins text-warning mr-1"></i> Loyalty: <strong>${data.points} pts</strong> (≈ ₹${data.value})`;
                    badge.style.display = 'inline-block';
                } else {
                    badge.style.display = 'none';
                }
            }

            if (couponsBox) {
                const coupons = Array.isArray(data?.available_coupons) ? data.available_coupons : [];
                const $sel = $('#posCouponSelect');
                $sel.empty().append('<option value="">-- Select Coupon --</option>');
                if (coupons.length > 0 && !state.edit_id) {
                    coupons.forEach(c => {
                        const minTxt = c.min_bill > 0 ? ` | Min ₹${c.min_bill}` : '';
                        const expTxt = c.expires_at ? ` | Exp ${c.expires_at}` : '';
                        $sel.append($('<option>', {
                            value: c.id,
                            text: `${c.code} (${c.discount_label}${minTxt}${expTxt})`
                        }));
                    });
                    $('#posCouponCount').text(coupons.length);
                    couponsBox.style.display = 'block';
                } else {
                    $('#posCouponCount').text('0');
                    couponsBox.style.display = 'none';
                }
            }
        } catch (e) {
            if (badge) badge.style.display = 'none';
            if (couponsBox) couponsBox.style.display = 'none';
        }
    }

    // Hold & Recall Bills
    function holdCurrentBill() {
        if (state.cart.length === 0) {
            showNotification('Cart is empty. Nothing to park.', 'warning');
            return;
        }

        const bill = {
            id: Date.now(),
            time: new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }),
            customer_id: state.customer_id,
            fulfillment: state.fulfillment,
            delivery_type: state.delivery_type || state.fulfillment,
            sales_type: state.sales_type,
            purchase_type: state.purchase_type || 'Local',
            bill_discount: state.bill_discount || 0,
            remarks: document.getElementById('posRemarks')?.value || '',
            cart: JSON.parse(JSON.stringify(state.cart)),
            total: computeTotals().grandTotal
        };

        state.held_bills.push(bill);
        saveHeldBills();
        state.cart = [];
        state.bill_discount = 0;
        if ($('#posBillDiscount').length) $('#posBillDiscount').val('');
        if ($('#posRemarks').length) $('#posRemarks').val('');
        renderCart();
        sound.beep(1200, 0.1);
        showNotification('Bill placed on Hold successfully', 'info');
        focusScanner();
    }

    function recallHeldBill() {
        if (state.held_bills.length === 0) {
            showNotification('No held bills in queue.', 'info');
            return;
        }

        const bill = state.held_bills.pop();
        saveHeldBills();
        state.cart = bill.cart;
        state.bill_discount = bill.bill_discount || 0;
        if ($('#posBillDiscount').length) $('#posBillDiscount').val(state.bill_discount > 0 ? state.bill_discount : '');
        if ($('#posRemarks').length) $('#posRemarks').val(bill.remarks || '');
        state.fulfillment = bill.fulfillment || bill.delivery_type || '';
        state.delivery_type = state.fulfillment;
        if ($('#posFulfillmentSelect').length) {
            $('#posFulfillmentSelect').val(state.fulfillment);
        }
        if (bill.sales_type) {
            setSalesType(bill.sales_type);
        } else {
            setSalesType('');
        }
        if (bill.purchase_type) {
            setPurchaseType(bill.purchase_type);
        }
        if (bill.customer_id) {
            state.customer_id = bill.customer_id;
            fetchCustomerDetailsAndInvoices(bill.customer_id);
            loadCustomerLoyalty(bill.customer_id);
        }
        renderCart();
        sound.beep(1600, 0.08);
        showNotification('Held bill recalled to cart', 'success');
        focusScanner();
    }

    function loadHeldBills() {
        try {
            const data = localStorage.getItem('urbanpos_held_bills');
            if (data) state.held_bills = JSON.parse(data);
            updateHeldBadge();
        } catch (e) {
            state.held_bills = [];
        }
    }

    function saveHeldBills() {
        try {
            localStorage.setItem('urbanpos_held_bills', JSON.stringify(state.held_bills));
            updateHeldBadge();
        } catch (e) {}
    }

    function updateHeldBadge() {
        const badge = document.getElementById('posHeldCountBadge');
        if (badge) {
            badge.textContent = state.held_bills.length;
            badge.style.display = state.held_bills.length > 0 ? 'inline-block' : 'none';
        }
    }

    // Submit Sale to Backend (Task 5: save, whatsapp, print)
    async function submitSale(action = 'print') {
        if (window.IS_VIEW_ONLY) {
            showNotification('Terminal is in View-Only Mode.', 'info');
            return;
        }

        if (state.cart.length === 0) {
            showNotification('Please add at least one item to cart.', 'warning');
            return;
        }

        const invalidItem = state.cart.find(item => item.qty === '' || item.qty === null || item.qty === undefined || isNaN(parseFloat(item.qty)) || parseFloat(item.qty) <= 0);
        if (invalidItem) {
            const badIdx = state.cart.indexOf(invalidItem);
            const msg = `Please enter quantity for "${invalidItem.name}" (Quantity must be greater than 0).`;
            showNotification(msg, 'danger');
            alert(msg);
            openQuantityInput(badIdx);
            const badInput = cartTableBody ? cartTableBody.querySelector(`input.pos-qty-input[data-idx="${badIdx}"]`) : null;
            if (badInput) {
                badInput.classList.add('is-invalid', 'border-danger');
                badInput.focus();
                badInput.select();
            }
            if (typeof sound !== 'undefined' && sound.error) sound.error();
            return;
        }

        for (let i = 0; i < state.cart.length; i++) {
            const it = state.cart[i];
            if (isItemStockExceeded(it, it.qty, i)) {
                const stock = getItemStock(it);
                const otherRowsQty = getTotalCartQtyForItem(it, i, it.batch_no || null, it.exp_date || null, it.mrp || null);
                const availRemaining = Math.max(0, stock - otherRowsQty);
                const availDisp = (availRemaining === parseInt(availRemaining, 10)) ? parseInt(availRemaining, 10) : availRemaining;
                const msg = `Stock Limit Exceeded: Only ${availDisp} units available for "${it.name}" (entered: ${it.qty}). Please correct quantity.`;
                showNotification(msg, 'danger');
                alert(msg);
                openQuantityInput(i);
                if (typeof sound !== 'undefined' && sound.error) sound.error();
                return;
            }
        }

        if (!state.customer_id) {
            showNotification('Please select a customer for this bill.', 'warning');
            return;
        }

        // Validate Fulfillment is compulsory
        const currentFulfillment = state.fulfillment || $('#posFulfillmentSelect').val();
        if (!currentFulfillment || !String(currentFulfillment).trim()) {
            const fMsg = 'Fulfillment is required. Please select Fulfillment (Delivery, Pick Up, or Other).';
            showNotification(fMsg, 'warning');
            $('#posFulfillmentSelect').addClass('is-invalid border-danger').focus();
            alert(fMsg);
            return;
        }
        $('#posFulfillmentSelect').removeClass('is-invalid border-danger');
        state.fulfillment = String(currentFulfillment).trim();
        state.delivery_type = state.fulfillment;

        // Validate Sales Bill Type is compulsory (Point 4: sales bill type compulsory form validation)
        const currentSalesType = state.sales_type || $('#posSalesTypeSelect').val();
        if (!currentSalesType || !String(currentSalesType).trim()) {
            const stMsg = 'Sales Bill Type is required. Please select a Sales Bill Type.';
            showNotification(stMsg, 'warning');
            $('#posSalesTypeSelect').addClass('is-invalid border-danger').focus();
            alert(stMsg);
            return;
        }
        $('#posSalesTypeSelect').removeClass('is-invalid border-danger');
        state.sales_type = String(currentSalesType).trim();

        // Validate Payment Mode selected (Point 3)
        if (!state.tender_mode) {
            const payMsg = 'Please select a payment mode first.';
            showNotification(payMsg, 'warning');
            if (typeof toastr !== 'undefined') toastr.warning(payMsg, 'Payment Mode Required');
            alert(payMsg);
            if (typeof sound !== 'undefined' && sound.error) sound.error();
            document.querySelector('.pos-tender-btn')?.focus();
            return;
        }

        // Validate customer mobile when Save & WhatsApp is clicked
        if (action === 'whatsapp') {
            let custMobile = '';
            if (state.customer && (state.customer.mobile || state.customer.phone)) {
                custMobile = state.customer.mobile || state.customer.phone;
            } else if (window.INITIAL_CUSTOMER && (window.INITIAL_CUSTOMER.mobile || window.INITIAL_CUSTOMER.phone)) {
                custMobile = window.INITIAL_CUSTOMER.mobile || window.INITIAL_CUSTOMER.phone;
            } else if (window.EDIT_BILL && window.EDIT_BILL.customer && (window.EDIT_BILL.customer.mobile || window.EDIT_BILL.customer.phone)) {
                custMobile = window.EDIT_BILL.customer.mobile || window.EDIT_BILL.customer.phone;
            } else {
                const domMob = $('#posSelectedCustMobile span').text().trim();
                if (domMob && domMob !== 'No mobile') {
                    custMobile = domMob;
                }
            }
            custMobile = (custMobile || '').replace(/\D/g, '');
            if (!custMobile || custMobile.length < 10) {
                showNotification('Customer mobile number is required to send WhatsApp invoice. Please select or add a customer with a valid 10-digit number.', 'warning');
                if (typeof sound !== 'undefined' && sound.error) sound.error();
                $('#posCustomerSelect').select2('open');
                return;
            }
        }
        for (let i = 0; i < state.cart.length; i++) {
            const itm = state.cart[i];
            const base = (itm.qty || 1) * (itm.sell_price || 0);
            if (itm.disc_percent > 100) {
                alert(`Discount on "${itm.name}" cannot exceed 100%!`);
                return;
            }
            if (base > 0 && itm.disc_amount > (base + 0.01)) {
                alert(`Discount amount on "${itm.name}" cannot exceed 100% of line total!`);
                return;
            }
        }

        // Validate stock locally before checkout
        for (let i = 0; i < state.cart.length; i++) {
            const cItem = state.cart[i];
            if (cItem.qty === '' || cItem.qty === null || isNaN(parseFloat(cItem.qty)) || parseFloat(cItem.qty) <= 0) {
                showNotification(`Please enter quantity for "${cItem.name}".`, 'warning');
                openQuantityInput(i);
                return;
            }
            if (isItemStockExceeded(cItem, cItem.qty, i)) {
                const stock = getItemStock(cItem);
                const otherQty = getTotalCartQtyForItem(cItem, i, cItem.batch_no || null, cItem.exp_date || null, cItem.mrp || null);
                const availRemaining = Math.max(0, stock - otherQty);
                const availDisp = (availRemaining === parseInt(availRemaining, 10)) ? parseInt(availRemaining, 10) : availRemaining;
                const errMsg = availRemaining <= 0
                    ? `Cannot checkout. "${cItem.name || 'Item'}" is out of stock (${availDisp} available).`
                    : `Insufficient stock for "${cItem.name || 'Item'}". Only ${availDisp} units are available.`;
                showNotification(errMsg, 'danger');
                if (typeof sound !== 'undefined' && sound.error) sound.error();
                openQuantityInput(i);
                const badInput = cartTableBody ? cartTableBody.querySelector(`input.pos-qty-input[data-idx="${i}"]`) : null;
                if (badInput) {
                    badInput.classList.add('is-invalid', 'border-danger');
                    badInput.focus();
                    badInput.select();
                }
                return;
            }
        }

        const btnSaveOnly = document.getElementById('posBtnSaveOnly');
        const btnSaveWhatsApp = document.getElementById('posBtnSaveWhatsApp');

        if (payBtn) {
            payBtn.disabled = true;
            payBtn.innerHTML = '<i class="fas fa-spinner fa-spin mr-2"></i> Processing...';
        }
        if (btnSaveOnly) btnSaveOnly.disabled = true;
        if (btnSaveWhatsApp) {
            btnSaveWhatsApp.disabled = true;
            if (action === 'whatsapp') {
                btnSaveWhatsApp.innerHTML = '<i class="fas fa-spinner fa-spin mr-1"></i> Sending...';
            }
        }

        // Re-check latest stock from backend/database right before checkout/payment
        try {
            const stockCheckResp = await fetch(`${window.APP_URL || ''}/sales/sales-bills/verify-stock`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || window.CSRF_TOKEN
                },
                body: JSON.stringify({
                    branch_id: state.branch_id,
                    edit_id: state.edit_id,
                    items: state.cart.map(c => ({ item_id: c.id, qty: c.qty }))
                })
            });

            if (!stockCheckResp.ok) {
                const stockErr = await stockCheckResp.json();
                const availDisp = stockErr.available !== undefined ? ((stockErr.available === parseInt(stockErr.available, 10)) ? parseInt(stockErr.available, 10) : stockErr.available) : 0;
                const errMsg = stockErr.message || `Stock changed. Only ${availDisp} units are currently available.`;
                showNotification(errMsg, 'danger');
                if (typeof sound !== 'undefined' && sound.error) sound.error();

                if (stockErr.item_id) {
                    state.cart.forEach((c, idx) => {
                        if (c.id === stockErr.item_id) {
                            c.stock = stockErr.available;
                            openQuantityInput(idx);
                            const input = cartTableBody ? cartTableBody.querySelector(`input.pos-qty-input[data-idx="${idx}"]`) : null;
                            if (input) {
                                input.classList.add('is-invalid', 'border-danger');
                                input.focus();
                                input.select();
                            }
                        }
                    });
                }

                if (payBtn) {
                    payBtn.disabled = false;
                    payBtn.innerHTML = '<i class="fas fa-print mr-2"></i> Save & Print (F6)';
                }
                if (btnSaveOnly) btnSaveOnly.disabled = false;
                if (btnSaveWhatsApp) {
                    btnSaveWhatsApp.disabled = false;
                    btnSaveWhatsApp.innerHTML = '<i class="fab fa-whatsapp mr-1"></i> Save & WhatsApp';
                }
                return;
            }
        } catch (stockCheckEx) {
            console.warn('Stock verification check skipped or failed:', stockCheckEx);
        }

        const totals = computeTotals();

        const isUsingCredit = (state.tender_mode === 'Credit') || (state.tender_mode === 'Split' && parseFloat(state.split_payments?.credit || 0) > 0);
        if (isUsingCredit && state.customer_is_credit_allowed === false) {
            const custName = $('#posSelectedCustName').text().trim() || 'Selected Customer';
            const mode = state.customer_payment_mode || 'No Credit';
            if (typeof Swal !== 'undefined') {
                Swal.fire({
                    icon: 'warning',
                    title: 'Credit Not Allowed',
                    text: `Credit sale is not allowed for customer "${custName}" (Payment Mode: ${mode}).`,
                    confirmButtonColor: '#3085d6'
                });
            } else {
                alert(`Credit sale is not allowed for customer "${custName}" (Payment Mode: ${mode}).`);
            }
            if (payBtn) {
                payBtn.disabled = false;
                payBtn.innerHTML = '<i class="fas fa-print mr-2"></i> Save & Print (F6)';
            }
            if (btnSaveOnly) btnSaveOnly.disabled = false;
            if (btnSaveWhatsApp) btnSaveWhatsApp.disabled = false;
            return;
        }

        // Build payments array matching backend expectations
        let payments = [];
        const tenderTypes = window.TENDER_TYPES || [];
        const cashTender = tenderTypes.find(t => (t.name && t.name.toLowerCase() === 'cash') || t.type === 'Cash') || tenderTypes[0] || { id: 1 };
        const cardTender = tenderTypes.find(t => (t.name && t.name.toLowerCase() === 'card') || t.type === 'Card') || cashTender;
        const upiTender = tenderTypes.find(t => t.name && t.name.toLowerCase() === 'upi') || tenderTypes.find(t => (t.name && (t.name.toLowerCase() === 'wallet' || t.name.toLowerCase() === 'upi')) || t.type === 'Wallet') || cashTender;
        const walletTender = tenderTypes.find(t => (t.name && (t.name.toLowerCase() === 'wallet' || t.name.toLowerCase() === 'upi')) || t.type === 'Wallet') || upiTender;
        const creditTender = tenderTypes.find(t => (t.name && t.name.toLowerCase() === 'credit') || t.type === 'Credit') || cashTender;

        if (state.tender_mode === 'Split') {
            const sp = state.split_payments || {};
            const cashAmt = parseFloat(sp.cash) || 0;
            const cardAmt = parseFloat(sp.card) || 0;
            const walletAmt = parseFloat(sp.wallet) || 0;
            const creditAmt = parseFloat(sp.credit) || 0;
            const splitSum = Math.round((cashAmt + cardAmt + walletAmt + creditAmt) * 100) / 100;

            if (splitSum <= 0 || Math.abs(splitSum - totals.grandTotal) > 0.05) {
                openSplitPaymentModal();
                showNotification('Please configure and balance split payment amounts before submitting.', 'warning');
                payBtn.disabled = false;
                payBtn.innerHTML = '<i class="fas fa-check-circle mr-2"></i> Pay & Print (F6)';
                return;
            }

            let walletValueId = null;
            if (walletTender && walletTender.values && walletTender.values.length) {
                const matchedVal = walletTender.values.find(v => v.name.toUpperCase() === (sp.wallet_type || 'GPAY').toUpperCase());
                if (matchedVal) walletValueId = matchedVal.id;
            }

            if (cashAmt > 0) payments.push({ tender_type_id: cashTender.id, amount: cashAmt });
            if (cardAmt > 0) payments.push({ tender_type_id: cardTender.id, amount: cardAmt });
            if (walletAmt > 0) {
                const wPayload = { tender_type_id: (upiTender ? upiTender.id : walletTender.id), amount: walletAmt };
                if (walletValueId) wPayload.tender_type_value_id = walletValueId;
                payments.push(wPayload);
            }
            if (creditAmt > 0) payments.push({ tender_type_id: creditTender.id, amount: creditAmt });

            // Balance out rounding difference if any
            let sumP = payments.reduce((acc, p) => acc + p.amount, 0);
            sumP = Math.round(sumP * 100) / 100;
            let diff = Math.round((totals.grandTotal - sumP) * 100) / 100;
            if (Math.abs(diff) <= 0.05 && diff !== 0 && payments.length > 0) {
                payments[0].amount = Math.round((payments[0].amount + diff) * 100) / 100;
            }
        } else if (state.tender_mode === 'Card') {
            payments.push({ tender_type_id: cardTender.id, amount: totals.grandTotal });
        } else if (state.tender_mode === 'Credit') {
            payments.push({ tender_type_id: creditTender.id, amount: totals.grandTotal });
        } else if (state.tender_mode === 'UPI') {
            let walletValueId = null;
            if (walletTender && walletTender.values && walletTender.values.length) {
                const gpay = walletTender.values.find(v => v.name.toUpperCase() === 'GPAY');
                if (gpay) walletValueId = gpay.id;
            }
            const p = { tender_type_id: (upiTender ? upiTender.id : walletTender.id), amount: totals.grandTotal };
            if (walletValueId) p.tender_type_value_id = walletValueId;
            payments.push(p);
        } else if (state.tender_mode === 'Cash') {
            // Cash validation (Task 3: Bill cannot be saved if Cash Received is less than Total Payable)
            const enteredCashStr = cashReceivedInput ? $.trim(cashReceivedInput.value) : '';
            if (enteredCashStr !== '') {
                const cashVal = parseFloat(enteredCashStr);
                if (isNaN(cashVal) || cashVal < (totals.grandTotal - 0.05)) {
                    const validCash = isNaN(cashVal) ? 0 : cashVal;
                    const shortAmt = (totals.grandTotal - validCash).toFixed(2);
                    const errMsg = `Cash Received (₹${validCash.toFixed(2)}) is less than bill amount (₹${totals.grandTotal.toFixed(2)})! Shortage: ₹${shortAmt}. Please collect full payment or select Credit / Split mode.`;
                    showNotification(errMsg, 'danger');
                    if (typeof toastr !== 'undefined') toastr.error(errMsg, 'Underpayment Error');
                    alert(errMsg);
                    if (typeof sound !== 'undefined' && sound.error) sound.error();
                    if (cashReceivedInput) {
                        cashReceivedInput.classList.add('is-invalid', 'border-danger');
                        cashReceivedInput.focus();
                        cashReceivedInput.select();
                    }
                    if (payBtn) {
                        payBtn.disabled = false;
                        payBtn.innerHTML = '<i class="fas fa-check-circle mr-2"></i> Pay & Print (F6)';
                    }
                    if (btnSaveOnly) btnSaveOnly.disabled = false;
                    if (btnSaveWhatsApp) btnSaveWhatsApp.disabled = false;
                    return;
                }
            }
            payments.push({ tender_type_id: cashTender.id, amount: totals.grandTotal });
        } else {
            alert('Please select a Payment Mode first!');
            return;
        }

        // Build Payload matching backend expectations
        const payload = {
            _token: document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || window.CSRF_TOKEN,
            posting_key: state.edit_id ? (window.EDIT_BILL?.posting_key || null) : ('pos_' + Date.now() + '_' + Math.random().toString(36).substr(2, 9)),
            bill_number: state.edit_id ? (window.EDIT_BILL?.bill_number || null) : (window.NEXT_BILL_NUMBER || null),
            bill_date: (state.edit_id && window.EDIT_BILL?.bill_date)
                ? (new Date(window.EDIT_BILL.bill_date).toLocaleString('sv-SE', { timeZone: 'Asia/Kolkata' }))
                : new Date().toLocaleString('sv-SE', { timeZone: 'Asia/Kolkata' }),
            customer_id: (state.edit_id && window.EDIT_BILL && window.EDIT_BILL.customer_id) ? window.EDIT_BILL.customer_id : state.customer_id,
            customer_address_id: state.customer_address_id || null,
            customer_pet_id: state.customer_pet_id || null,
            branch_id: state.branch_id,
            user_id: document.getElementById('posBillerSelect')?.value || null,
            invoice_type: state.invoice_type,
            sales_type: state.sales_type,
            purchase_type: state.purchase_type || 'Local',
            delivery_type: state.delivery_type || state.fulfillment,
            fulfillment: state.fulfillment || state.delivery_type,
            payment_type: state.tender_mode,
            save_action: action,
            send_whatsapp: action === 'whatsapp' ? 1 : 0,
            round_off: totals.roundOff,
            bill_discount: parseFloat(state.bill_discount) || 0,
            customer_coupon_id: state.customer_coupon_id || null,
            remarks: document.getElementById('posRemarks')?.value || '',
            items: state.cart.map(item => ({
                item_id: item.id,
                batch_no: item.batch_no || null,
                exp_date: item.exp_date || null,
                qty: parseInt(item.qty, 10) || 1,
                sell_price: item.sell_price,
                mrp: item.mrp,
                disc_percent: item.disc_percent,
                disc_amount: item.disc_amount,
                override_cycle_days: item.override_cycle_days ? parseInt(item.override_cycle_days, 10) : null
            })),
            payments: payments,
            tenders: payments
        };

        if (state.edit_id) {
            payload._method = 'PUT';
        }

        try {
            const url = state.edit_id ? `${window.APP_URL || ''}/sales/sales-bills/${state.edit_id}` : `${window.APP_URL || ''}/sales/sales-bills`;
            const resp = await fetch(url, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': payload._token
                },
                body: JSON.stringify(payload)
            });

            const result = await resp.json();

            if (resp.ok && (result.success || result.id)) {
                sound.success();
                const billId = result.id;
                showNotification(`Bill #${result.bill_number || ''} completed successfully!`, 'success');

                // Action Handling: Print, WhatsApp, or Save
                if (action === 'print' && billId) {
                    window.open(`${window.APP_URL || ''}/sales/sales-bills/${billId}/receipt?from=pos`, '_blank');
                } else if (action === 'whatsapp' && billId) {
                    // WhatsApp invoice is dispatched directly from backend via ChatOnClick API
                    if (result.whatsapp_sent === false && result.whatsapp_error) {
                        showNotification(`Bill #${result.bill_number || billId} saved! WhatsApp: ${result.whatsapp_error}`, 'warning');
                        if (result.auto_whatsapp_url) {
                            window.open(result.auto_whatsapp_url, '_blank');
                        }
                    } else {
                        const successText = result.message || `Bill #${result.bill_number || billId} saved and WhatsApp invoice sent!`;
                        showNotification(successText, 'success');
                    }
                }

                // Reset for next sale
                state.cart = [];
                state.cash_received = 0;
                state.split_payments = { cash: 0, card: 0, wallet: 0, credit: 0, wallet_type: 'GPAY' };
                state.customer_id = null;
                state.customer = null;
                setSalesType('');
                $('#posCustomerSelect').val(null).trigger('change.select2');
                $('#posSelectedCustomerBox').hide();
                $('#posCustomerInvoicesSection').hide();
                $('#posLoyaltyBadge').hide();
                $('#posSplitRowCash, #posSplitRowCard, #posSplitRowWallet, #posSplitRowCredit').hide();
                $('#posSplitDispTotal').text('₹ 0.00');
                
                if (state.edit_id) {
                    window.location.href = `${window.APP_URL || ''}/pos`;
                    return;
                }
                
                if (cashReceivedInput) cashReceivedInput.value = '';
                renderCart();
            } else {
                sound.error();
                const errMsg = result.message || (result.errors ? Object.values(result.errors).flat().join(', ') : 'Error saving bill');
                showNotification(errMsg, 'danger');
            }
        } catch (e) {
            sound.error();
            showNotification('Network / Server communication error', 'danger');
        } finally {
            if (payBtn) {
                payBtn.disabled = state.cart.length === 0;
                payBtn.innerHTML = '<i class="fas fa-print mr-2"></i> Save & Print (F6)';
            }
            if (btnSaveOnly) btnSaveOnly.disabled = state.cart.length === 0;
            if (btnSaveWhatsApp) {
                btnSaveWhatsApp.disabled = state.cart.length === 0;
                btnSaveWhatsApp.innerHTML = '<i class="fab fa-whatsapp mr-1"></i> Save & WhatsApp';
            }
            focusScanner();
        }
    }

    // Keyboard Shortcuts (Capture phase for 100% reliable interception in all browsers)
    function setupKeyboardShortcuts() {
        window.addEventListener('keydown', (e) => {
            // ALT+H: Hold bill
            if (e.altKey && !e.ctrlKey && !e.metaKey && (e.code === 'KeyH' || e.key === 'h' || e.key === 'H' || e.keyCode === 72)) {
                e.preventDefault();
                e.stopPropagation();
                e.stopImmediatePropagation();
                holdCurrentBill();
            }
            // ALT+R: Recall bill
            else if (e.altKey && !e.ctrlKey && !e.metaKey && (e.code === 'KeyR' || e.key === 'r' || e.key === 'R' || e.keyCode === 82)) {
                e.preventDefault();
                e.stopPropagation();
                e.stopImmediatePropagation();
                recallHeldBill();
            }
            // ALT+C: Cash
            else if (e.altKey && !e.ctrlKey && !e.metaKey && (e.code === 'KeyC' || e.key === 'c' || e.key === 'C' || e.keyCode === 67)) {
                e.preventDefault();
                e.stopPropagation();
                e.stopImmediatePropagation();
                document.querySelector('[data-mode="Cash"]')?.click();
            }
            // ALT+U: UPI
            else if (e.altKey && !e.ctrlKey && !e.metaKey && (e.code === 'KeyU' || e.key === 'u' || e.key === 'U' || e.keyCode === 85)) {
                e.preventDefault();
                e.stopPropagation();
                e.stopImmediatePropagation();
                document.querySelector('[data-mode="UPI"]')?.click();
            }
            // ALT+D: Card (Interception in capture phase overrides browser address bar shortcut)
            else if (e.altKey && !e.ctrlKey && !e.metaKey && (e.code === 'KeyD' || e.key === 'd' || e.key === 'D' || e.keyCode === 68)) {
                e.preventDefault();
                e.stopPropagation();
                e.stopImmediatePropagation();
                document.querySelector('[data-mode="Card"]')?.click();
            }
            // ALT+E: Credit
            else if (e.altKey && !e.ctrlKey && !e.metaKey && (e.code === 'KeyE' || e.key === 'e' || e.key === 'E' || e.keyCode === 69)) {
                e.preventDefault();
                e.stopPropagation();
                e.stopImmediatePropagation();
                document.querySelector('[data-mode="Credit"]')?.click();
            }
            // ALT+S: Split
            else if (e.altKey && !e.ctrlKey && !e.metaKey && (e.code === 'KeyS' || e.key === 's' || e.key === 'S' || e.keyCode === 83)) {
                e.preventDefault();
                e.stopPropagation();
                e.stopImmediatePropagation();
                document.querySelector('[data-mode="Split"]')?.click();
            }
            // F2: Open Item Search Modal
            else if (e.key === 'F2' || e.code === 'F2' || e.keyCode === 113) {
                e.preventDefault();
                e.stopPropagation();
                e.stopImmediatePropagation();
                if (typeof window.openPosItemSearchModal === 'function') {
                    window.openPosItemSearchModal();
                }
            }
            // F9: Reset Terminal (Items, Customer, Discounts, Tender mode)
            else if (e.key === 'F9' || e.code === 'F9' || e.keyCode === 120) {
                e.preventDefault();
                e.stopPropagation();
                e.stopImmediatePropagation();
                resetTerminalAll();
            }
        }, true);

        // Global Scroll-Wheel Guard on Number Inputs in POS
        document.addEventListener('wheel', (e) => {
            if (e.target && e.target.tagName === 'INPUT' && e.target.type === 'number') {
                e.preventDefault();
                e.target.blur();
            } else if (document.activeElement && document.activeElement.tagName === 'INPUT' && document.activeElement.type === 'number') {
                document.activeElement.blur();
            }
        }, { passive: false });
    }

    function focusScanner() {
        if (scanInput) {
            scanInput.focus();
            scanInput.select();
        }
    }

    function showNotification(msg, type = 'info') {
        const toast = document.createElement('div');
        toast.className = `alert alert-${type} shadow`;
        toast.style.position = 'fixed';
        toast.style.bottom = '20px';
        toast.style.left = '50%';
        toast.style.transform = 'translateX(-50%)';
        toast.style.zIndex = '99999';
        toast.style.minWidth = '300px';
        toast.style.textAlign = 'center';
        toast.style.fontWeight = 'bold';
        toast.textContent = msg;
        document.body.appendChild(toast);
        setTimeout(() => {
            toast.remove();
        }, 3000);
    }

    function escapeHtml(str) {
        if (!str) return '';
        return String(str).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    // POS Item Search Modal (F2) Engine
    function initPosItemSearchModal() {
        const $modal = $('#pos-item-search-modal');
        if (!$modal.length) return;

        let debounceTimer = null;
        let itemCache = {};

        function openModal() {
            if (typeof checkAndEnforceUnfilledQty === 'function' && !checkAndEnforceUnfilledQty()) {
                return;
            }
            $modal.data('is-selecting', false);
            $('#pos-isl-filter-name').val('');
            $('#pos-isl-filter-code').val('');
            $('#pos-isl-filter-all-products').prop('checked', false);
            $modal.modal('show');
            $modal.one('shown.bs.modal', function () {
                $('#pos-isl-filter-name').focus().select();
            });
            fetchItems();
        }

        $modal.off('hidden.bs.modal.islFocus').on('hidden.bs.modal.islFocus', function () {
            $modal.data('is-selecting', false);
            if (!$('#pos-batch-modal').is(':visible') && !$('#pos-batch-modal').hasClass('show')) {
                const targetIdx = state.last_added_idx >= 0 ? state.last_added_idx : (state.cart.length - 1);
                if (targetIdx >= 0 && state.cart[targetIdx]) {
                    focusRowQty(targetIdx);
                    setTimeout(() => focusRowQty(targetIdx), 50);
                    setTimeout(() => focusRowQty(targetIdx), 150);
                    setTimeout(() => focusRowQty(targetIdx), 300);
                }
            }
        });

        window.openPosItemSearchModal = openModal;

        // Filter inputs with debouncing
        $('#pos-isl-filter-name, #pos-isl-filter-code').on('input', function () {
            clearTimeout(debounceTimer);
            debounceTimer = setTimeout(fetchItems, 300);
        });

        // Show All Products (Zero Stock Bhi) checkbox toggle
        $('#pos-isl-filter-all-products').on('change', function () {
            fetchItems();
        });

        $('#pos-isl-btn-clear').on('click', function () {
            $('#pos-isl-filter-name, #pos-isl-filter-code').val('');
            $('#pos-isl-filter-all-products').prop('checked', false);
            fetchItems();
            $('#pos-isl-filter-name').focus();
        });

        // Keyboard navigation inside modal
        $modal.on('keydown', function (e) {
            let $rows = $('#pos-isl-items-body tr.isl-item-row:not(.isl-item-disabled)');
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
            } else if (e.key === 'Enter' || (e.key === 'Tab' && !e.shiftKey)) {
                e.preventDefault();
                let $target = $current.length ? $current : $rows.first();
                if ($target.length) {
                    $target.trigger('click');
                }
            }
        });

        function fetchItems() {
            let branchId = state.branch_id || (document.getElementById('posBranchSelect')?.value ? parseInt(document.getElementById('posBranchSelect').value, 10) : null) || window.CURRENT_USER_BRANCH_ID || '';
            let srch = ($('#pos-isl-filter-name').val() || '').trim();
            let code = ($('#pos-isl-filter-code').val() || '').trim();
            let showAll = $('#pos-isl-filter-all-products').is(':checked') ? 1 : 0;

            let cacheKey = branchId + '|' + srch + '|' + code + '|' + showAll;

            if (itemCache[cacheKey]) {
                renderItems(itemCache[cacheKey]);
                return;
            }

            $('#pos-isl-loading').removeClass('d-none');
            $('#pos-isl-no-results').addClass('d-none');
            $('#pos-isl-table-wrap').addClass('d-none');

            let url = window.ISL_URL || '/sales/sales-bills/item-list';
            let params = { branch_id: branchId, search: srch, code: code, show_all: showAll };
            if (state.edit_id) { params.sales_bill_id = state.edit_id; }

            $.getJSON(url, params, function (res) {
                $('#pos-isl-loading').addClass('d-none');
                let items = res.items || [];
                itemCache[cacheKey] = items;
                setTimeout(() => { delete itemCache[cacheKey]; }, 60000);
                renderItems(items);
            }).fail(function () {
                $('#pos-isl-loading').addClass('d-none');
                $('#pos-isl-no-results').removeClass('d-none').html(
                    '<i class="fas fa-exclamation-triangle fa-2x text-warning"></i>' +
                    '<p class="mt-2 text-muted">Error loading items from server.</p>'
                );
            });
        }

        function renderItems(items) {
            let $tbody = $('#pos-isl-items-body');
            $tbody.empty();

            if (!items || items.length === 0) {
                $('#pos-isl-no-results').removeClass('d-none').html(
                    '<i class="fas fa-inbox fa-2x text-muted"></i>' +
                    '<p class="mt-2 text-muted">No items found matching criteria.</p>'
                );
                $('#pos-isl-table-wrap').addClass('d-none');
                $('#pos-isl-count-label').text('');
                return;
            }

            $('#pos-isl-no-results').addClass('d-none');
            $('#pos-isl-table-wrap').removeClass('d-none');
            $('#pos-isl-count-label').text(`Showing ${items.length} item(s)`);

            let html = '';
            const todayStr = new Date().toISOString().substring(0, 10);
            items.forEach(function (it, idx) {
                let itExpStr = it.exp_date ? it.exp_date.toString().substring(0, 10) : '';
                let isExpired = itExpStr && (itExpStr < todayStr);

                let codeBadge = it.code
                    ? `<span class="badge badge-secondary px-2 py-1">${escapeHtml(it.code)}</span>`
                    : `<span class="text-muted">—</span>`;
                let stockNum = parseFloat(it.qty !== undefined ? it.qty : (it.stock !== undefined ? it.stock : 0));
                let isOutOfStock = stockNum <= 0;
                let qtyBadge = isOutOfStock
                    ? `<span class="badge badge-danger px-2 py-1">0 (Out)</span>`
                    : (stockNum <= 0 && isAllowNeg
                        ? `<span class="badge badge-warning px-2 py-1 font-weight-bold">0</span>`
                        : `<span class="badge badge-success px-2 py-1 font-weight-bold">${stockNum}</span>`);

                let otherStocksBadges = '';
                let availableInOtherBranches = [];
                if (Array.isArray(it.other_stocks) && it.other_stocks.length > 0) {
                    it.other_stocks.forEach(function (ost) {
                        let ostQty = parseFloat(ost.stock || 0);
                        let ostBadgeClass = ostQty > 0 ? 'badge-info text-white' : 'badge-light text-muted border';
                        otherStocksBadges += `<div class="mt-1" style="font-size: 0.72rem; line-height: 1.2;">
                            <span class="badge ${ostBadgeClass} px-1 py-0 shadow-xs" title="Stock at ${escapeHtml(ost.branch_name)}">
                                <i class="fas fa-store mr-1"></i>${escapeHtml(ost.branch_name)}: <strong>${ostQty}</strong>
                            </span>
                        </div>`;
                        if (ostQty > 0) {
                            availableInOtherBranches.push(`${escapeHtml(ost.branch_name)} (${ostQty})`);
                        }
                    });
                }

                let isBlocked = isOutOfStock || isExpired;
                let rowClass = isBlocked ? 'isl-item-row isl-item-disabled text-muted bg-light' : 'isl-item-row';
                let rowStyle = isBlocked ? 'cursor: not-allowed; opacity: 0.6;' : 'cursor: pointer;';
                let actionBtn = isExpired
                    ? `<button type="button" class="btn btn-danger btn-xs px-2" disabled title="Expired Item - Cannot sell">
                        <i class="fas fa-ban mr-1"></i>Expired
                       </button>`
                    : (isOutOfStock
                        ? `<button type="button" class="btn btn-secondary btn-xs px-2" disabled title="Out of Stock">
                            <i class="fas fa-ban mr-1"></i>Out
                           </button>`
                        : `<button type="button" class="btn btn-success btn-xs px-2 isl-btn-select font-weight-bold">
                            <i class="fas fa-cart-plus mr-1"></i>Add
                           </button>`);

                let otherAvailNotice = (isOutOfStock && availableInOtherBranches.length > 0)
                    ? `<div class="small text-info font-weight-bold mt-1"><i class="fas fa-truck mr-1"></i>Available in other branch: ${availableInOtherBranches.join(', ')}</div>`
                    : '';

                html += `
                    <tr class="${rowClass} ${idx === 0 && !isBlocked ? 'table-primary' : ''}" style="${rowStyle}"
                        data-item='${JSON.stringify(it).replace(/'/g, "&#39;")}'>
                        <td data-col-key="seq" class="align-middle text-center font-weight-bold text-muted">${idx + 1}</td>
                        <td data-col-key="code" class="align-middle text-center">${codeBadge}</td>
                        <td data-col-key="name" class="align-middle font-weight-bold text-dark">
                            ${escapeHtml(it.name)}
                            ${it.part_number ? `<span class="badge badge-warning text-dark ml-1 font-weight-normal"><i class="fas fa-cog mr-1"></i>${escapeHtml(it.part_number)}</span>` : ''}
                            ${it.car_compatibility ? `<span class="badge badge-secondary ml-1 font-weight-normal"><i class="fas fa-car mr-1"></i>${escapeHtml(it.car_compatibility)}</span>` : ''}
                            ${it.warranty_months ? `<span class="badge badge-info ml-1 font-weight-normal"><i class="fas fa-shield-alt mr-1"></i>${it.warranty_months}M</span>` : ''}
                            ${isExpired ? '<span class="badge badge-danger ml-1 small">EXPIRED</span>' : (isOutOfStock ? '<span class="badge badge-secondary ml-1 small">Out of Stock</span>' : getNearExpiryBadgeHtml(itExpStr))}
                            ${otherAvailNotice}
                        </td>
                        <td data-col-key="qty" class="align-middle text-right">${qtyBadge}${otherStocksBadges}</td>
                        <td data-col-key="sell_price" class="align-middle text-right font-weight-bold text-primary">₹${parseFloat(it.sell_price || 0).toFixed(2)}</td>
                        <td data-col-key="mrp" class="align-middle text-right text-muted">₹${parseFloat(it.mrp || 0).toFixed(2)}</td>
                        <td data-col-key="action" class="align-middle text-center">${actionBtn}</td>
                    </tr>
                `;
            });

            $tbody.html(html);
            if (window.applyTablePreferences) {
                window.applyTablePreferences('pos-isl-items-table');
            }

            // Click row or Add button to select item
            $tbody.off('click', '.isl-item-row').on('click', '.isl-item-row', async function (e) {
                if ($(this).hasClass('isl-item-disabled')) {
                    e.preventDefault();
                    e.stopPropagation();
                    let itData = $(this).data('item') || {};
                    let otherInfo = '';
                    if (Array.isArray(itData.other_stocks) && itData.other_stocks.length > 0) {
                        let avail = itData.other_stocks.filter(s => parseFloat(s.stock || 0) > 0);
                        if (avail.length > 0) {
                            otherInfo = ' | Available in other branch: ' + avail.map(s => s.branch_name + ' (' + parseFloat(s.stock) + ')').join(', ');
                        }
                    }
                    showNotification('This product is out of stock (0 quantity) in this branch.' + otherInfo, 'warning');
                    if (typeof sound !== 'undefined' && sound.error) sound.error();
                    return;
                }
                e.preventDefault();
                if (typeof checkAndEnforceUnfilledQty === 'function' && !checkAndEnforceUnfilledQty()) {
                    $modal.modal('hide');
                    return;
                }
                if ($modal.data('is-selecting')) return;
                $modal.data('is-selecting', true);

                let rawItem = $(this).attr('data-item');
                if (rawItem) {
                    window._posLastItemSelectTime = Date.now();
                    const bsData = $modal.data('bs.modal');
                    if (bsData) bsData._triggerElement = null;

                    let it = JSON.parse(rawItem);
                    const executeAdd = async () => {
                        await resolveAndAddItem(it);
                        if (!$('#pos-batch-modal').is(':visible') && !$('#pos-batch-modal').hasClass('show')) {
                            const targetIdx = state.last_added_idx >= 0 ? state.last_added_idx : (state.cart.length - 1);
                            if (targetIdx >= 0) {
                                focusRowQty(targetIdx);
                                setTimeout(() => focusRowQty(targetIdx), 50);
                                setTimeout(() => focusRowQty(targetIdx), 150);
                                setTimeout(() => focusRowQty(targetIdx), 300);
                                setTimeout(() => focusRowQty(targetIdx), 500);
                            }
                        }
                    };

                    if ($modal.is(':visible') || $modal.hasClass('show')) {
                        $modal.one('hidden.bs.modal.islAdd', function () {
                            executeAdd();
                        });
                        $modal.modal('hide');
                    } else {
                        executeAdd();
                    }
                }
            });
        }
    }

    // ==========================================
    // POS QUICK LOCK SCREEN & INACTIVITY ENGINE
    // ==========================================
    let isPosLocked = false;
    let enteredPosPin = '';
    let posInactivityTimeout = null;
    const POS_INACTIVITY_LIMIT = 3 * 60 * 1000; // 3 minutes

    function isLockFeatureEnabled() {
        return window.POS_LOCK_ENABLED !== false && window.POS_LOCK_ENABLED !== 0 && window.POS_LOCK_ENABLED !== '0';
    }

    function resetPosInactivityTimer() {
        if (!isLockFeatureEnabled()) {
            if (posInactivityTimeout) clearTimeout(posInactivityTimeout);
            return;
        }
        if (isPosLocked) return;
        if (posInactivityTimeout) clearTimeout(posInactivityTimeout);
        posInactivityTimeout = setTimeout(() => {
            lockPosScreen();
        }, POS_INACTIVITY_LIMIT);
    }

    ['mousemove', 'keydown', 'click', 'touchstart'].forEach(evt => {
        window.addEventListener(evt, resetPosInactivityTimer, { passive: true });
    });
    resetPosInactivityTimer();

    function lockPosScreen() {
        if (!isLockFeatureEnabled()) {
            return;
        }
        isPosLocked = true;
        enteredPosPin = '';
        updatePinDots();
        $('#posPinError').hide().text('');
        $('#posLockOverlay').css('display', 'flex');
        sound.pop();
    }

    function unlockPosScreen() {
        if (enteredPosPin.length !== 4) return;

        const $err = $('#posPinError');
        $err.hide().text('');

        $.ajax({
            url: window.POS_LOCK_VERIFY_URL || (window.APP_URL + '/pos/verify-pin'),
            method: 'POST',
            data: {
                pin: enteredPosPin,
                _token: window.CSRF_TOKEN
            },
            success: function (resp) {
                if (resp && resp.success) {
                    isPosLocked = false;
                    enteredPosPin = '';
                    updatePinDots();
                    $('#posLockOverlay').fadeOut(200);
                    sound.success();
                    showNotification('Terminal unlocked successfully!', 'success');
                    resetPosInactivityTimer();
                    setTimeout(focusScanner, 300);
                } else {
                    handlePinError(resp.message || 'Invalid PIN.');
                }
            },
            error: function (xhr) {
                let msg = 'Invalid PIN.';
                if (xhr.responseJSON && xhr.responseJSON.message) {
                    msg = xhr.responseJSON.message;
                }
                handlePinError(msg);
            }
        });
    }

    function handlePinError(msg) {
        sound.error();
        enteredPosPin = '';
        updatePinDots();
        $('#posPinError').text(msg).show();
        const $card = $('#posLockOverlay .card');
        $card.addClass('animate__animated animate__shakeX');
        setTimeout(() => $card.removeClass('animate__animated animate__shakeX'), 600);
    }

    function updatePinDots() {
        const dots = document.querySelectorAll('#posPinDotsContainer .pos-pin-dot');
        dots.forEach((dot, idx) => {
            if (idx < enteredPosPin.length) {
                dot.style.background = '#3b82f6';
                dot.style.borderColor = '#2563eb';
            } else {
                dot.style.background = 'transparent';
                dot.style.borderColor = '#94a3b8';
            }
        });
    }

    function handlePinInputDigit(digit) {
        if (!isPosLocked) return;
        if (enteredPosPin.length < 4) {
            enteredPosPin += digit;
            updatePinDots();
            if (enteredPosPin.length === 4) {
                setTimeout(unlockPosScreen, 100);
            }
        }
    }

    function handlePinBackspace() {
        if (!isPosLocked) return;
        if (enteredPosPin.length > 0) {
            enteredPosPin = enteredPosPin.slice(0, -1);
            updatePinDots();
        }
    }

    function handlePinClear() {
        if (!isPosLocked) return;
        enteredPosPin = '';
        updatePinDots();
        $('#posPinError').hide();
    }

    $(document).on('click', '.pos-pin-btn', function () {
        const d = $(this).attr('data-digit');
        if (d !== undefined) handlePinInputDigit(d);
    });
    $('#posPinClearBtn').on('click', handlePinClear);
    $('#posPinBackspaceBtn').on('click', handlePinBackspace);

    window.addEventListener('keydown', function (e) {
        if (e.ctrlKey && (e.key === 'l' || e.key === 'L')) {
            e.preventDefault();
            if (isLockFeatureEnabled()) {
                lockPosScreen();
            }
            return;
        }

        if (isPosLocked) {
            e.stopPropagation();
            if (e.key >= '0' && e.key <= '9') {
                e.preventDefault();
                handlePinInputDigit(e.key);
            } else if (e.key === 'Backspace') {
                e.preventDefault();
                handlePinBackspace();
            } else if (e.key === 'Escape') {
                e.preventDefault();
                handlePinClear();
            } else if (e.key === 'Enter') {
                e.preventDefault();
                if (enteredPosPin.length === 4) unlockPosScreen();
            }
        }
    }, true);

    // Multi-modal backdrop and scroll preservation guard
    $(document).on('hidden.bs.modal', function () {
        if ($('.modal.show:visible').length > 0) {
            $('body').addClass('modal-open');
        }
    });

    // Expose methods to window for inline onclick handlers
    function buildCycleBadgeHtml(idx, item) {
        if (!item || !item.cycle_days) return '';
        const cls = item.override_cycle_days ? 'btn-warning text-dark' : 'btn-info text-white';
        const src = escapeHtml(item.cycle_source || 'auto');
        return `<button type="button" tabindex="-1" class="btn btn-xs ${cls} ml-1 px-2 py-0 font-weight-bold text-nowrap shadow-xs" style="font-size: 0.72rem; line-height: 1.35;" onclick="window.posEngine.editCycleForRow(${idx})" title="Predicted cycle (${src}): Click to adjust days">📅 Cycle: ${parseInt(item.cycle_days, 10)}d</button>`;
    }

    function updateCycleSlotInDom(idx) {
        const slot = cartTableBody ? cartTableBody.querySelector(`.pos-cycle-slot[data-idx="${idx}"]`) : null;
        if (slot && state.cart[idx]) {
            slot.innerHTML = buildCycleBadgeHtml(idx, state.cart[idx]);
        }
    }

    let _cycleRefreshTimer = null;
    function scheduleConsumptionCycleRefresh() {
        clearTimeout(_cycleRefreshTimer);
        _cycleRefreshTimer = setTimeout(refreshConsumptionCycles, 150);
    }

    async function refreshConsumptionCycles() {
        const hasTaggedItems = state.cart.some(it => !!it.consumption_category || !!it.override_cycle_days);
        if (!hasTaggedItems || state.cart.length === 0) return;

        try {
            const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
            const resp = await fetch(`${window.APP_URL || ''}/sales/sales-bills/preview-consumption-cycles`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrf
                },
                body: JSON.stringify({
                    customer_id: state.customer_id || null,
                    items: state.cart.map(c => ({
                        item_id: c.id,
                        qty: parseFloat(c.qty) > 0 ? parseFloat(c.qty) : 1,
                        override_cycle_days: c.override_cycle_days || null
                    }))
                })
            });
            if (!resp.ok) return;
            const data = await resp.json();
            if (!data.success || !Array.isArray(data.cycles)) return;

            data.cycles.forEach((res, idx) => {
                if (!state.cart[idx] || !res || !res.applicable) return;
                if (state.cart[idx].cycle_days !== res.cycle_days || state.cart[idx].cycle_source !== res.source) {
                    state.cart[idx].cycle_days = res.cycle_days;
                    state.cart[idx].cycle_source = res.source;
                    updateCycleSlotInDom(idx);
                }
            });
        } catch (err) {
            // Silent fail — cycle preview never interrupts billing
        }
    }

    function editCycleForRow(idx) {
        const item = state.cart[idx];
        if (!item) return;

        const currentVal = item.override_cycle_days || item.cycle_days || '';
        const input = window.prompt(
            `Adjust consumption cycle (days) for "${item.name}":\n(Enter number of days like 6 or 14, or leave blank to reset to auto)`,
            currentVal
        );
        if (input === null) return;

        const trimmed = String(input).trim();
        if (trimmed === '') {
            item.override_cycle_days = null;
            item.cycle_source = 'auto';
            refreshConsumptionCycles();
            return;
        }

        const parsed = parseInt(trimmed, 10);
        if (isNaN(parsed) || parsed < 1 || parsed > 365) {
            showNotification('Please enter a valid number of days between 1 and 365.', 'warning');
            return;
        }

        item.override_cycle_days = parsed;
        item.cycle_days = parsed;
        item.cycle_source = 'staff_override';
        updateCycleSlotInDom(idx);
    }

    window.lockPosScreen = lockPosScreen;
    window.unlockPosScreen = unlockPosScreen;
    window.posAddItemToCart = addItemToCart;
    window.posEngine = {
        updateQty: updateItemQty,
        setQty: setItemQty,
        removeRow: removeItem,
        splitRow: splitRow,
        setSalesType: setSalesType,
        setPurchaseType: setPurchaseType,
        chooseBatchForRow: chooseBatchForRow,
        editCycleForRow: editCycleForRow,
        openAddCustomer: openAddCustomerModalWithTerm,
        focusQty: focusRowQty,
        triggerCreateCustomer: function (term) {
            const t = term !== undefined ? term : (lastCustomerSearchTerm || $('.select2-search__field').val() || '');
            const $custSelect = $('#posCustomerSelect');
            if ($custSelect.length) {
                $custSelect.select2('close');
            }
            openAddCustomerModalWithTerm(t);
        }
    };

})();
