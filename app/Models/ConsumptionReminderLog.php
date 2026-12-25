<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ConsumptionReminderLog extends Model
{
    use HasFactory;

    protected $fillable = [
        'customer_id',
        'branch_id',
        'consumption_reminder_id',
        'channel',
        'template_name',
        'pet_name',
        'message_preview',
        'status',
        'error_message',
        'sent_date',
        'dispatched_at',
    ];

    protected $casts = [
        'sent_date' => 'date',
        'dispatched_at' => 'datetime',
    ];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function reminder(): BelongsTo
    {
        return $this->belongsTo(ConsumptionReminder::class, 'consumption_reminder_id');
    }
}
