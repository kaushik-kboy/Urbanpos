import { describe, it, expect, beforeEach } from 'vitest';

describe('Purchase Invoice Batch/Expiry Focus & Requirement Rules', () => {
    let row;

    function buildRow() {
        document.body.innerHTML = `
            <table>
                <tbody>
                    <tr id="row-0">
                        <td><input type="text" class="pinv-item-code" value=""></td>
                        <td>
                            <input type="hidden" class="pinv-item-select" data-batch-expiry="Not Required" data-shelf-life="0" value="">
                        </td>
                        <td><input type="text" class="pinv-batch-no" value=""></td>
                        <td>
                            <input type="date" class="pinv-exp-date" value="">
                            <small class="pinv-exp-badge d-none"></small>
                        </td>
                        <td><input type="number" class="pinv-qty" value=""></td>
                    </tr>
                </tbody>
            </table>
        `;
        return document.getElementById('row-0');
    }

    function updateExpiryRequirement($row, batchExpiry) {
        const sel = $row.querySelector('.pinv-item-select');
        const batchInput = $row.querySelector('.pinv-batch-no');
        const expInput = $row.querySelector('.pinv-exp-date');
        const expBadge = $row.querySelector('.pinv-exp-badge');

        const mode = (batchExpiry || sel.getAttribute('data-batch-expiry') || 'Not Required');
        sel.setAttribute('data-batch-expiry', mode);

        if (['Mandatory', 'Days', 'Month'].includes(mode)) {
            batchInput.removeAttribute('tabindex');
            batchInput.classList.remove('bg-light');
            expInput.removeAttribute('tabindex');
            expInput.classList.remove('bg-light');
            expInput.required = true;
            expInput.classList.add('border-danger');
            if (!expInput.value) {
                expBadge.classList.remove('d-none');
            } else {
                expBadge.classList.add('d-none');
            }
        } else if (mode === 'Optional') {
            batchInput.removeAttribute('tabindex');
            batchInput.classList.remove('bg-light');
            expInput.removeAttribute('tabindex');
            expInput.classList.remove('bg-light');
            expInput.required = false;
            expInput.classList.remove('border-danger');
            expBadge.classList.add('d-none');
        } else {
            batchInput.setAttribute('tabindex', '-1');
            batchInput.classList.add('bg-light');
            expInput.setAttribute('tabindex', '-1');
            expInput.classList.add('bg-light');
            expInput.required = false;
            expInput.classList.remove('border-danger');
            expBadge.classList.add('d-none');
        }
    }

    function focusExpDateField($row) {
        const sel = $row.querySelector('.pinv-item-select');
        const mode = sel.getAttribute('data-batch-expiry') || 'Not Required';
        const isExpMandatory = ['Mandatory', 'Days', 'Month'].includes(mode) || $row.querySelector('.pinv-exp-date').required;
        const batch = $row.querySelector('.pinv-batch-no');
        const exp = $row.querySelector('.pinv-exp-date');

        if (isExpMandatory) {
            if (batch && !batch.value) {
                batch.focus();
                return;
            }
            if (exp) {
                exp.focus();
                return;
            }
        }

        $row.querySelector('.pinv-qty').focus();
    }

    beforeEach(() => {
        row = buildRow();
    });

    it('skips Batch and Exp Date and focuses Qty directly for Not Required items (e.g. 12335)', () => {
        updateExpiryRequirement(row, 'Not Required');
        focusExpDateField(row);

        expect(document.activeElement).toBe(row.querySelector('.pinv-qty'));
        expect(row.querySelector('.pinv-exp-date').required).toBe(false);
        expect(row.querySelector('.pinv-exp-date').getAttribute('tabindex')).toBe('-1');
        expect(row.querySelector('.pinv-batch-no').getAttribute('tabindex')).toBe('-1');
        expect(row.querySelector('.pinv-exp-badge').classList.contains('d-none')).toBe(true);
    });

    it('keeps Batch/Exp accessible on Optional items without forcing cursor onto Exp Date', () => {
        updateExpiryRequirement(row, 'Optional');
        focusExpDateField(row);

        expect(document.activeElement).toBe(row.querySelector('.pinv-qty'));
        expect(row.querySelector('.pinv-exp-date').required).toBe(false);
        expect(row.querySelector('.pinv-exp-date').getAttribute('tabindex')).toBeNull();
    });

    it('focuses Batch/Exp Date and marks Exp Date required for Mandatory items', () => {
        updateExpiryRequirement(row, 'Mandatory');
        focusExpDateField(row);

        expect(document.activeElement).toBe(row.querySelector('.pinv-batch-no'));
        expect(row.querySelector('.pinv-exp-date').required).toBe(true);
        expect(row.querySelector('.pinv-exp-badge').classList.contains('d-none')).toBe(false);

        row.querySelector('.pinv-batch-no').value = 'B-01';
        focusExpDateField(row);
        expect(document.activeElement).toBe(row.querySelector('.pinv-exp-date'));
    });
});
