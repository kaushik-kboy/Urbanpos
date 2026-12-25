<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SalesBillItem extends Model
{
    use HasFactory;

    protected $fillable = [
        'sales_bill_id', 'item_id', 'batch_no', 'exp_date', 'qty', 'sell_price', 'cost_at_sale', 'mrp',
        'disc_percent', 'disc_amount', 'gst_percent', 'gst_tax_amount',
        'cgst_amount', 'sgst_amount', 'igst_amount', 'net_amount',
        'cycle_days', 'consumption_due_date', 'cycle_source',
    ];

    protected $casts = [
        'exp_date' => 'date:Y-m-d',
        'cycle_days' => 'integer',
        'consumption_due_date' => 'date:Y-m-d',
    ];

    public function salesBill(): BelongsTo
    {
        return $this->belongsTo(SalesBill::class);
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }
}
