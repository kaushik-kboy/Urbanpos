<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CouponTarget extends Model
{
    protected $fillable = [
        'coupon_id',
        'target_type',
        'target_id',
        'is_excluded',
    ];

    protected $casts = [
        'target_id' => 'integer',
        'is_excluded' => 'boolean',
    ];

    public function coupon(): BelongsTo
    {
        return $this->belongsTo(Coupon::class);
    }
}
