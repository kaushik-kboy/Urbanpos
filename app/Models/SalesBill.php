<?php

namespace App\Models;

use App\Concerns\HasPostingLifecycle;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

class SalesBill extends Model
{
    use \App\Traits\HasCustomFields, HasFactory, HasPostingLifecycle;

    protected $fillable = [
        'bill_number', 'bill_date', 'customer_id', 'customer_address_id', 'customer_pet_id', 'customer_gstin', 'branch_id', 'user_id', 'sales_delivery_note_id', 'till_session_id', 'invoice_type', 'delivery_type', 'fulfillment',
        'delivery_time', 'sales_type', 'purchase_type', 'payment_type', 'item_disc_amount', 'disc_percent',
        'bill_discount', 'customer_coupon_id', 'coupon_code', 'coupon_discount', 'disc_amount', 'round_off', 'total_gst', 'total_cgst', 'total_sgst', 'total_igst',
        'total_extra_cess', 'gst_calamity_cess',
        'total_qty', 'total_weight', 'total', 'remarks', 'message',
        'status', 'posting_key',
        'eway_bill_no', 'eway_bill_date', 'eway_valid_until',
        'transporter_id', 'transporter_name', 'transport_mode',
        'transport_doc_no', 'transport_doc_date',
        'vehicle_no', 'vehicle_model', 'odometer_km', 'mechanic_name', 'service_charge', 'vehicle_type', 'transport_distance', 'eway_status',
        'irn', 'ack_no', 'ack_date', 'signed_qr_code', 'signed_invoice',
        'einvoice_status', 'einvoice_error', 'einvoice_synced_at',
    ];

    protected $casts = [
        'bill_date' => 'datetime',
        'eway_bill_date' => 'datetime',
        'eway_valid_until' => 'datetime',
        'transport_doc_date' => 'date',
        'ack_date' => 'datetime',
        'einvoice_synced_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function ($bill) {
            if (empty($bill->bill_date)) {
                $bill->bill_date = Carbon::now('Asia/Kolkata');
            } elseif ($bill->bill_date instanceof \DateTimeInterface) {
                $bill->bill_date = Carbon::instance($bill->bill_date)->setTimezone('Asia/Kolkata');
            } else {
                $bill->bill_date = Carbon::parse($bill->bill_date, 'Asia/Kolkata')->setTimezone('Asia/Kolkata');
            }
        });

        static::updating(function ($bill) {
            if ($bill->isDirty('bill_date') && ! empty($bill->bill_date)) {
                if ($bill->bill_date instanceof \DateTimeInterface) {
                    $bill->bill_date = Carbon::instance($bill->bill_date)->setTimezone('Asia/Kolkata');
                } else {
                    $bill->bill_date = Carbon::parse($bill->bill_date, 'Asia/Kolkata')->setTimezone('Asia/Kolkata');
                }
            }
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function customerCoupon(): BelongsTo
    {
        return $this->belongsTo(CustomerCoupon::class, 'customer_coupon_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function customerAddress(): BelongsTo
    {
        return $this->belongsTo(CustomerAddress::class, 'customer_address_id');
    }

    public function pet(): BelongsTo
    {
        return $this->belongsTo(CustomerPet::class, 'customer_pet_id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function deliveryNote(): BelongsTo
    {
        return $this->belongsTo(SalesDeliveryNote::class, 'sales_delivery_note_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(SalesBillItem::class);
    }

    /**
     * Get line items for the bill.
     */
    public function getResolvedItemsAttribute()
    {
        return $this->items ?? collect();
    }

    public function salesReturns(): HasMany
    {
        return $this->hasMany(SalesReturn::class);
    }

    public function tillSession(): BelongsTo
    {
        return $this->belongsTo(TillSession::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(SalesBillPayment::class);
    }

    public function settlementItems(): MorphMany
    {
        return $this->morphMany(BillSettlementItem::class, 'billable');
    }

    public function loyaltyTransactions(): HasMany
    {
        return $this->hasMany(CustomerLoyaltyPoint::class);
    }

    public function pointsEarned(): float
    {
        return (float) $this->loyaltyTransactions()->where('type', 'Earned')->sum('points');
    }

    public function pointsRedeemed(): float
    {
        return (float) $this->loyaltyTransactions()->where('type', 'Redeemed')->sum('points');
    }

    public function hasEwayBill(): bool
    {
        return ! empty($this->eway_bill_no);
    }

    public function requiresEwayBill(): bool
    {
        // E-Way Bill is typically mandatory for consignment value > ₹50,000 or interstate deliveries
        return (float) $this->total >= 50000 || ! empty($this->vehicle_no) || ! empty($this->transporter_name);
    }

    public function hasIrn(): bool
    {
        return ! empty($this->irn);
    }

    public function isEinvoiceCompleted(): bool
    {
        return $this->einvoice_status === 'Completed' && ! empty($this->irn);
    }

    public function isEinvoiceFailed(): bool
    {
        return $this->einvoice_status === 'Failed';
    }

    public function requiresEinvoice(): bool
    {
        // Eligible if total >= ₹50,000 or Customer is registered (B2B with GSTIN)
        return (float) $this->total >= 50000 || ! empty($this->customer_gstin) || ! empty($this->customer?->gst_no);
    }

    public function isEinvoiceCancelled(): bool
    {
        return $this->einvoice_status === 'Cancelled';
    }

    public function getEinvoiceQrUrl(): string
    {
        $payload = $this->signed_qr_code ?: $this->irn;
        if (empty($payload)) {
            $payload = $this->bill_number;
        } elseif (strlen($payload) > 800) {
            $payload = $this->irn ?: $payload;
        }

        return 'https://api.qrserver.com/v1/create-qr-code/?size=120x120&margin=2&data='.urlencode($payload);
    }
}
