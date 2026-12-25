<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ConsumptionReminder extends Model
{
    use HasFactory;

    public const CAT_FOOD = 'food';
    public const CAT_ACUTE_MEDICINE = 'acute_medicine';
    public const CAT_PREVENTIVE_CARE = 'preventive_care';
    public const CAT_SUPPLEMENT = 'supplement';

    public const CATEGORY_LABELS = [
        self::CAT_FOOD => 'Food & Daily Nutrition',
        self::CAT_ACUTE_MEDICINE => 'Acute / Illness Medicine (5–10d)',
        self::CAT_PREVENTIVE_CARE => 'Preventive Care (Tick / Flea / Deworm)',
        self::CAT_SUPPLEMENT => 'Chronic / Supplements',
    ];

    public const STAGE_FOOD_DUE = 'food_due';
    public const STAGE_ACUTE_HEALTH_CHECK = 'acute_health_check';
    public const STAGE_ACUTE_VET_FOLLOWUP = 'acute_vet_followup';
    public const STAGE_PREVENTIVE_DUE = 'preventive_due';
    public const STAGE_SUPPLEMENT_DUE = 'supplement_due';

    public const STAGE_LABELS = [
        self::STAGE_FOOD_DUE => 'Food Replenishment Due',
        self::STAGE_ACUTE_HEALTH_CHECK => 'Day 6 Health Check-in',
        self::STAGE_ACUTE_VET_FOLLOWUP => 'Day 9 Vet / Course Follow-up',
        self::STAGE_PREVENTIVE_DUE => 'Tick / Flea / Preventive Dose Due',
        self::STAGE_SUPPLEMENT_DUE => 'Supplement Refill Due',
    ];

    public const STATUS_PENDING = 'pending';
    public const STATUS_DRY_RUN_READY = 'dry_run_ready';
    public const STATUS_SENT = 'sent';
    public const STATUS_CONSOLIDATED = 'consolidated';
    public const STATUS_CALLED = 'called';
    public const STATUS_SNOOZED = 'snoozed';
    public const STATUS_CANCELLED_EARLY = 'cancelled_early_purchase';
    public const STATUS_CANCELLED_RETURNED = 'cancelled_returned';
    public const STATUS_CANCELLED_BILL_DELETED = 'cancelled_bill_deleted';
    public const STATUS_DECLINED = 'declined';

    public const ACTIVE_QUEUE_STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_DRY_RUN_READY,
        self::STATUS_SNOOZED,
    ];

    public const CONVERTIBLE_STATUSES = [
        self::STATUS_SENT,
        self::STATUS_CONSOLIDATED,
        self::STATUS_CALLED,
        self::STATUS_DRY_RUN_READY,
        self::STATUS_SNOOZED,
    ];

    protected $fillable = [
        'customer_id',
        'customer_pet_id',
        'sales_bill_id',
        'sales_bill_item_id',
        'item_id',
        'branch_id',
        'consumption_category',
        'pet_species',
        'reminder_stage',
        'cycle_days',
        'cycle_source',
        'due_date',
        'scheduled_for',
        'escalation_date',
        'status',
        'sent_at',
        'whatsapp_status',
        'whatsapp_message',
        'called_by_user_id',
        'called_at',
        'call_outcome',
        'call_notes',
        'cancelled_by_bill_id',
        'cancelled_reason',
        'converted_sales_bill_id',
        'converted_amount',
        'converted_at',
    ];

    protected $casts = [
        'cycle_days' => 'integer',
        'due_date' => 'date',
        'scheduled_for' => 'date',
        'escalation_date' => 'date',
        'sent_at' => 'datetime',
        'called_at' => 'datetime',
        'converted_amount' => 'decimal:2',
        'converted_at' => 'datetime',
    ];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function pet(): BelongsTo
    {
        return $this->belongsTo(CustomerPet::class, 'customer_pet_id');
    }

    public function salesBill(): BelongsTo
    {
        return $this->belongsTo(SalesBill::class, 'sales_bill_id');
    }

    public function salesBillItem(): BelongsTo
    {
        return $this->belongsTo(SalesBillItem::class, 'sales_bill_item_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function calledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'called_by_user_id');
    }

    public function convertedBill(): BelongsTo
    {
        return $this->belongsTo(SalesBill::class, 'converted_sales_bill_id');
    }

    public function logs(): HasMany
    {
        return $this->hasMany(ConsumptionReminderLog::class);
    }

    public function isHealthCategory(): bool
    {
        return $this->consumption_category === self::CAT_ACUTE_MEDICINE;
    }

    public function priorityScore(): int
    {
        return match ($this->consumption_category) {
            self::CAT_ACUTE_MEDICINE => 40,
            self::CAT_PREVENTIVE_CARE => 30,
            self::CAT_SUPPLEMENT => 20,
            self::CAT_FOOD => 10,
            default => 0,
        };
    }
}
