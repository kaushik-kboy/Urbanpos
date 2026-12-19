<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockTransferItem extends Model
{
    use HasFactory;

    protected $fillable = [
        'stock_transfer_id', 'item_id', 'batch_no', 'exp_date', 'qty', 'requested_qty', 'unit_cost', 'sell_price', 'mrp', 'received_qty',
        'gst_percent', 'taxable_value', 'gst_tax_amount', 'cgst_amount', 'sgst_amount', 'igst_amount',
    ];

    protected $casts = [
        'exp_date' => 'date:Y-m-d',
    ];

    public function stockTransfer(): BelongsTo
    {
        return $this->belongsTo(StockTransfer::class);
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }
}
