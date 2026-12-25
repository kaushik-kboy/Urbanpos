<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Coupon extends Model
{
    use HasFactory;

    protected $fillable = [
        'branch_id',
        'name',
        'code_prefix',
        'scope',
        'discount_type',
        'discount_value',
        'max_discount_cap',
        'min_bill_amount',
        'channel',
        'trigger_type',
        'trigger_min_bill',
        'target_followup_days',
        'target_shopping_categories',
        'valid_days',
        'starts_at',
        'ends_at',
        'allow_with_loyalty',
        'whatsapp_template',
        'whatsapp_template_name',
        'is_active',
        'created_by',
    ];

    protected $casts = [
        'discount_value' => 'decimal:2',
        'max_discount_cap' => 'decimal:2',
        'min_bill_amount' => 'decimal:2',
        'trigger_min_bill' => 'decimal:2',
        'target_followup_days' => 'integer',
        'target_shopping_categories' => 'array',
        'valid_days' => 'integer',
        'starts_at' => 'date',
        'ends_at' => 'date',
        'allow_with_loyalty' => 'boolean',
        'is_active' => 'boolean',
    ];

    public function branch(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function targets(): HasMany
    {
        return $this->hasMany(CouponTarget::class);
    }

    public function customerCoupons(): HasMany
    {
        return $this->hasMany(CustomerCoupon::class);
    }

    public function scopeActive($query)
    {
        $today = now()->toDateString();

        return $query->where('is_active', true)
            ->where(function ($q) use ($today) {
                $q->whereNull('starts_at')->orWhereDate('starts_at', '<=', $today);
            })
            ->where(function ($q) use ($today) {
                $q->whereNull('ends_at')->orWhereDate('ends_at', '>=', $today);
            });
    }

    public function formattedDiscount(): string
    {
        $val = (float) $this->discount_value;
        $clean = ($val == (int) $val) ? (string) (int) $val : number_format($val, 2);

        return $this->discount_type === 'percent' ? "{$clean}%" : "Rs. {$clean}";
    }
}
