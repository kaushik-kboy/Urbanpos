<?php

namespace App\Services\Consumption;

use App\Models\ConsumptionReminder;
use App\Models\CustomerPet;
use App\Models\SalesBill;
use App\Models\SalesBillItem;
use App\Models\SalesReturn;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class ConsumptionScheduleEngine
{
    public function __construct(
        private readonly ConsumptionCycleService $cycleService
    ) {
    }

    /**
     * Persist item-level cycles, cancel obsolete earlier reminders, attribute conversions,
     * and schedule upcoming Health / Preventive / Supplement / Food checkpoints.
     *
     * @param  array<int|string, int>  $itemCycleOverrides  Map of index/item_id => staff_override_days
     */
    public function syncForBill(SalesBill $bill, array $itemCycleOverrides = []): void
    {
        $bill->loadMissing(['items.item', 'customer.pets.petType']);

        if ($bill->status === 'Cancelled' || ! $bill->customer_id) {
            $this->cancelForBill($bill, ConsumptionReminder::STATUS_CANCELLED_BILL_DELETED, 'Bill cancelled or missing customer');

            return;
        }

        $billDate = $bill->bill_date
            ? Carbon::parse($bill->bill_date, 'Asia/Kolkata')->startOfDay()
            : now('Asia/Kolkata')->startOfDay();

        // Replace existing un-sent pending reminders created by THIS bill (handles SalesBill@update cleanly)
        ConsumptionReminder::where('sales_bill_id', $bill->id)
            ->whereIn('status', ConsumptionReminder::ACTIVE_QUEUE_STATUSES)
            ->delete();

        $billItems = $bill->items->values();
        if ($billItems->isEmpty()) {
            return;
        }

        DB::transaction(function () use ($bill, $billDate, $billItems, $itemCycleOverrides): void {
            foreach ($billItems as $idx => $billItem) {
                /** @var \App\Models\Item|null $item */
                $item = $billItem->item;
                if (! $item) {
                    continue;
                }

                $overrideDays = $this->resolveOverrideForBillItem($billItem, $idx, $itemCycleOverrides);
                $resolved = $this->cycleService->resolveCycle(
                    $item,
                    (int) $bill->customer_id,
                    (float) $billItem->qty,
                    $overrideDays,
                    $bill->id,
                    $billDate->toDateString()
                );

                if (! $resolved['applicable']) {
                    $billItem->update([
                        'cycle_days' => null,
                        'consumption_due_date' => null,
                        'cycle_source' => null,
                    ]);
                    continue;
                }

                $billItem->update([
                    'cycle_days' => $resolved['cycle_days'],
                    'consumption_due_date' => $resolved['due_date'],
                    'cycle_source' => $resolved['source'],
                ]);

                $category = (string) $resolved['category'];
                $species = $resolved['pet_species'];

                // 1. Attribute revenue to any recent sent/called reminder converted by this purchase (7-day window)
                $this->attributeRecentReminderConversion($bill, $billItem, $billDate, $category, $species);

                // 2. Smart Anti-Spam Auto-Cancellation: cancel earlier active reminders covered by this purchase
                $this->cancelCoveredEarlierReminders($bill, $billItem, $category, $species);

                // 3. Determine pet attribution (bill pet -> species-matched pet -> first pet)
                $pet = $this->resolveTargetPet($bill, $species);

                // 4. Create new reminder checkpoints
                $this->createCheckpointsForItem($bill, $billItem, $billDate, $resolved, $pet);
            }
        });
    }

    public function cancelForBill(
        SalesBill $bill,
        string $status = ConsumptionReminder::STATUS_CANCELLED_BILL_DELETED,
        ?string $reason = null
    ): int {
        return ConsumptionReminder::where('sales_bill_id', $bill->id)
            ->whereIn('status', ConsumptionReminder::ACTIVE_QUEUE_STATUSES)
            ->update([
                'status' => $status,
                'cancelled_reason' => $reason ?: "Bill #{$bill->bill_number} cancelled/deleted",
                'updated_at' => now(),
            ]);
    }

    public function cancelForSalesReturn(SalesReturn $salesReturn): int
    {
        $salesReturn->loadMissing('items');

        $billIds = collect([$salesReturn->sales_bill_id])
            ->merge($salesReturn->items->pluck('sales_bill_id'))
            ->filter()
            ->unique()
            ->values()
            ->all();

        $itemIds = $salesReturn->items->pluck('item_id')->filter()->unique()->values()->all();

        if ($billIds === [] || $itemIds === []) {
            return 0;
        }

        return ConsumptionReminder::whereIn('sales_bill_id', $billIds)
            ->whereIn('item_id', $itemIds)
            ->whereIn('status', ConsumptionReminder::ACTIVE_QUEUE_STATUSES)
            ->update([
                'status' => ConsumptionReminder::STATUS_CANCELLED_RETURNED,
                'cancelled_reason' => "Returned on Sales Return #{$salesReturn->return_number}",
                'updated_at' => now(),
            ]);
    }

    protected function resolveOverrideForBillItem(SalesBillItem $billItem, int $idx, array $overrides): ?int
    {
        if (isset($overrides['by_line'][$idx]) && (int) $overrides['by_line'][$idx] > 0) {
            return (int) $overrides['by_line'][$idx];
        }
        if (isset($overrides['by_item'][$billItem->item_id]) && (int) $overrides['by_item'][$billItem->item_id] > 0) {
            return (int) $overrides['by_item'][$billItem->item_id];
        }
        if ($billItem->cycle_source === 'staff_override' && $billItem->cycle_days > 0) {
            return (int) $billItem->cycle_days;
        }

        return null;
    }

    protected function attributeRecentReminderConversion(
        SalesBill $bill,
        SalesBillItem $billItem,
        Carbon $billDate,
        string $category,
        ?string $species
    ): void {
        $windowStart = $billDate->copy()->subDays(7)->toDateString();

        $query = ConsumptionReminder::where('customer_id', $bill->customer_id)
            ->where('sales_bill_id', '!=', $bill->id)
            ->whereIn('status', ConsumptionReminder::CONVERTIBLE_STATUSES)
            ->where('scheduled_for', '<=', $billDate->toDateString())
            ->where('scheduled_for', '>=', $windowStart)
            ->where(function ($q) use ($bill) {
                $q->whereNull('converted_sales_bill_id')
                    ->orWhere('converted_sales_bill_id', $bill->id);
            });

        $this->scopeCategoryAndSpeciesMatch($query, $billItem->item_id, $category, $species);

        $reminder = $query->orderByDesc('scheduled_for')->first();
        if ($reminder) {
            $currentAmt = $reminder->converted_sales_bill_id === $bill->id ? (float) $reminder->converted_amount : 0.0;
            $reminder->update([
                'converted_sales_bill_id' => $bill->id,
                'converted_amount' => round($currentAmt + (float) $billItem->net_amount, 2),
                'converted_at' => $reminder->converted_at ?: now(),
            ]);
        }
    }

    protected function cancelCoveredEarlierReminders(
        SalesBill $bill,
        SalesBillItem $billItem,
        string $category,
        ?string $species
    ): void {
        $query = ConsumptionReminder::where('customer_id', $bill->customer_id)
            ->where('sales_bill_id', '!=', $bill->id)
            ->whereIn('status', ConsumptionReminder::ACTIVE_QUEUE_STATUSES);

        $this->scopeCategoryAndSpeciesMatch($query, $billItem->item_id, $category, $species);

        $query->update([
            'status' => ConsumptionReminder::STATUS_CANCELLED_EARLY,
            'cancelled_by_bill_id' => $bill->id,
            'cancelled_reason' => "Already purchased on Bill #{$bill->bill_number}",
            'updated_at' => now(),
        ]);
    }

    protected function scopeCategoryAndSpeciesMatch($query, int $itemId, string $category, ?string $species): void
    {
        if ($category === ConsumptionReminder::CAT_ACUTE_MEDICINE) {
            // Only cancel exact medicine re-purchase (never cancel an unrelated illness check-in)
            $query->where('item_id', $itemId);

            return;
        }

        $query->where('consumption_category', $category);

        if ($species && $species !== 'All') {
            $query->where(function ($sq) use ($species) {
                $sq->whereNull('pet_species')
                    ->orWhere('pet_species', 'All')
                    ->orWhere('pet_species', $species);
            });
        }
    }

    protected function resolveTargetPet(SalesBill $bill, ?string $species): ?CustomerPet
    {
        if ($bill->customer_pet_id) {
            $billPet = $bill->customer?->pets?->firstWhere('id', $bill->customer_pet_id)
                ?? CustomerPet::find($bill->customer_pet_id);
            if ($billPet) {
                return $billPet;
            }
        }

        $pets = $bill->customer?->pets ?? collect();
        if ($pets->isEmpty()) {
            return null;
        }

        if ($species && $species !== 'All') {
            $matched = $pets->first(fn (CustomerPet $p) => strcasecmp((string) $p->petType?->name, $species) === 0);
            if ($matched) {
                return $matched;
            }
        }

        return $pets->first();
    }

    protected function createCheckpointsForItem(
        SalesBill $bill,
        SalesBillItem $billItem,
        Carbon $billDate,
        array $resolved,
        ?CustomerPet $pet
    ): void {
        $category = (string) $resolved['category'];
        $cycleDays = (int) $resolved['cycle_days'];
        $dueDate = Carbon::parse($resolved['due_date']);

        $baseAttributes = [
            'customer_id' => $bill->customer_id,
            'customer_pet_id' => $pet?->id,
            'sales_bill_id' => $bill->id,
            'sales_bill_item_id' => $billItem->id,
            'item_id' => $billItem->item_id,
            'branch_id' => $bill->branch_id,
            'consumption_category' => $category,
            'pet_species' => $resolved['pet_species'] ?? $pet?->petType?->name,
            'cycle_days' => $cycleDays,
            'cycle_source' => $resolved['source'] ?? 'master',
            'due_date' => $dueDate->toDateString(),
            'status' => ConsumptionReminder::STATUS_PENDING,
        ];

        if ($category === ConsumptionReminder::CAT_ACUTE_MEDICINE) {
            // Checkpoint 1: Day 6 Health Check-in ("Tabiyat kaisi hai?")
            $day6 = $billDate->copy()->addDays(6);
            ConsumptionReminder::create(array_merge($baseAttributes, [
                'reminder_stage' => ConsumptionReminder::STAGE_ACUTE_HEALTH_CHECK,
                'scheduled_for' => $day6->toDateString(),
                'escalation_date' => $day6->copy()->addDays(1)->toDateString(),
            ]));

            // Checkpoint 2: Day 9 Course Complete / Next Vet Visit
            $dayEnd = $billDate->copy()->addDays(min(max(7, $cycleDays), 10));
            ConsumptionReminder::create(array_merge($baseAttributes, [
                'reminder_stage' => ConsumptionReminder::STAGE_ACUTE_VET_FOLLOWUP,
                'scheduled_for' => $dayEnd->toDateString(),
                'escalation_date' => $dayEnd->copy()->addDays(2)->toDateString(),
            ]));

            return;
        }

        if ($category === ConsumptionReminder::CAT_PREVENTIVE_CARE) {
            $leadDays = $cycleDays >= 60 ? 5 : 2;
            $schedDate = $billDate->copy()->addDays(max(1, $cycleDays - $leadDays));

            ConsumptionReminder::create(array_merge($baseAttributes, [
                'reminder_stage' => ConsumptionReminder::STAGE_PREVENTIVE_DUE,
                'scheduled_for' => $schedDate->toDateString(),
                'escalation_date' => $dueDate->copy()->addDays(3)->toDateString(),
            ]));

            return;
        }

        if ($category === ConsumptionReminder::CAT_SUPPLEMENT) {
            $leadDays = $cycleDays >= 20 ? 4 : 2;
            $schedDate = $billDate->copy()->addDays(max(1, $cycleDays - $leadDays));

            ConsumptionReminder::create(array_merge($baseAttributes, [
                'reminder_stage' => ConsumptionReminder::STAGE_SUPPLEMENT_DUE,
                'scheduled_for' => $schedDate->toDateString(),
                'escalation_date' => $dueDate->copy()->addDays(2)->toDateString(),
            ]));

            return;
        }

        // Food & Daily Nutrition: remind 2 days before bag finishes; escalate 2 days after due date if unbought
        $schedDate = $billDate->copy()->addDays(max(1, $cycleDays - 2));
        ConsumptionReminder::create(array_merge($baseAttributes, [
            'reminder_stage' => ConsumptionReminder::STAGE_FOOD_DUE,
            'scheduled_for' => $schedDate->toDateString(),
            'escalation_date' => $dueDate->copy()->addDays(2)->toDateString(),
        ]));
    }
}
