<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Branch extends Model
{
    use HasFactory, \App\Traits\HasCustomFields;

    protected $fillable = [
        'name', 'address_line1', 'address_line2', 'city', 'postal_code', 'state', 'country',
        'contact_person', 'phone', 'email', 'mobile', 'language', 'area_code', 'circle_code',
        'business_type', 'webstore', 'erp_code', 'country_code', 'license_id', 'cst',
        'website_link', 'social_media_link', 'enable_thirdparty_loyalty',
        'gst_no', 'pan_no', 'gst_type', 'gst_filing', 'gst_billing_enabled', 'status',
        'upi_id', 'upi_payee_name',
    ];

    protected $casts = [
        'webstore' => 'boolean',
        'enable_thirdparty_loyalty' => 'boolean',
        'gst_billing_enabled' => 'boolean',
        'status' => 'boolean',
    ];

    public function isGstBillingEnabled(): bool
    {
        return $this->gst_billing_enabled ?? true;
    }

    public function stocks(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(ItemStock::class);
    }

    public function salesBills(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(SalesBill::class);
    }
}
