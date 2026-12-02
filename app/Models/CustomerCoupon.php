<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CustomerCoupon extends Model
{
    protected $fillable = [
        'coupon_id',
        'customer_id',
        'branch_id',
        'unique_code',
        'status',
        'issued_at',
        'expires_at',
        'used_at',
        'used_sales_bill_id',
        'issued_for_bill_id',
        'whatsapp_sent_at',
        'whatsapp_error',
    ];

    protected $casts = [
        'issued_at' => 'datetime',
        'expires_at' => 'date',
        'used_at' => 'datetime',
        'whatsapp_sent_at' => 'datetime',
    ];

    public function coupon(): BelongsTo
    {
        return $this->belongsTo(Coupon::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function usedSalesBill(): BelongsTo
    {
        return $this->belongsTo(SalesBill::class, 'used_sales_bill_id');
    }

    public function scopeAvailableForCustomer($query, int $customerId)
    {
        $today = now()->toDateString();

        return $query->where('customer_id', $customerId)
            ->where('status', 'active')
            ->where(function ($q) use ($today) {
                $q->whereNull('expires_at')->orWhereDate('expires_at', '>=', $today);
            })
            ->whereHas('coupon', fn ($q) => $q->active());
    }
}
