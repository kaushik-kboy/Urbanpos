<?php

namespace App\Services\Inventory;

use App\Models\PurchaseReceiptNote;
use App\Models\SalesDeliveryNote;
use Illuminate\Validation\ValidationException;

final class InvoiceSourceGuard
{
    // Both source documents have a single invoice link. Lock before reading its balance.
    public static function check(array $header, array $lines, bool $sale): void
    {
        $key = $sale ? 'sales_delivery_note_id' : 'purchase_receipt_note_id';
        if (empty($header[$key])) {
            return;
        }

        $party = $sale ? 'customer_id' : 'supplier_id';
        $source = ($sale ? SalesDeliveryNote::query() : PurchaseReceiptNote::query())
            ->lockForUpdate()->findOrFail($header[$key]);
        $valid = $source->status === ($sale ? 'Dispatched' : 'Received')
            && ! $source->{$sale ? 'sales_bill_id' : 'purchase_invoice_id'}
            && (int) $source->branch_id === (int) $header['branch_id']
            && (int) $source->$party === (int) $header[$party];

        $expected = [];
        $actual = [];
        foreach ($source->items()->lockForUpdate()->get() as $row) {
            $qty = (float) ($sale ? $row->dispatched_qty : $row->accepted_qty);
            if ($qty > 0) {
                self::add($expected, $row, $qty);
            }
        }
        foreach ($lines as $row) {
            self::add($actual, (object) $row, (float) $row['qty'] + (float) ($row['free_qty'] ?? 0));
        }
        if (! $valid || ! $expected || $actual != $expected) {
            throw ValidationException::withMessages([$key => 'Source note is unavailable or its party, branch, items, batches or quantities differ.']);
        }
    }

    private static function add(array &$totals, object $line, float $qty): void
    {
        $date = empty($line->exp_date) ? '' : \Carbon\Carbon::parse($line->exp_date)->toDateString();
        $key = json_encode([(int) $line->item_id, trim($line->batch_no ?? ''), $date], JSON_THROW_ON_ERROR);
        $totals[$key] = ($totals[$key] ?? 0) + (int) round($qty * 10000);
    }
}
