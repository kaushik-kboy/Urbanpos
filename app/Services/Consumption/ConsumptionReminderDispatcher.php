<?php

namespace App\Services\Consumption;

use App\Models\ConsumptionReminder;
use App\Models\ConsumptionReminderLog;
use App\Models\Customer;
use App\Models\CustomerPet;
use App\Models\PosSetting;
use App\Services\WhatsApp\ChatOnClickWhatsAppService;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ConsumptionReminderDispatcher
{
    public const WINDOW_START = '10:30';
    public const WINDOW_END = '18:30';
    public const COOLDOWN_DAYS = 3;

    public function __construct(
        private readonly ChatOnClickWhatsAppService $whatsApp
    ) {
    }

    public function isWithinAllowedWindow(?Carbon $at = null): bool
    {
        $ist = ($at ? $at->copy() : now())->setTimezone('Asia/Kolkata');
        $hhmm = $ist->format('H:i');

        return $hhmm >= self::WINDOW_START && $hhmm <= self::WINDOW_END;
    }

    /**
     * Scan due reminders and either stage dry-run previews or dispatch ChatOnClick WhatsApp messages.
     *
     * @return array{
     *     skipped_window: bool,
     *     mode: string,
     *     processed_customers: int,
     *     sent: int,
     *     dry_run: int,
     *     consolidated: int,
     *     auto_cancelled: int,
     *     skipped_cooldown: int,
     *     failed: int
     * }
     */
    public function dispatchDue(
        ?Carbon $now = null,
        ?bool $forceDryRun = null,
        bool $ignoreTimeWindow = false
    ): array {
        $istNow = ($now ? $now->copy() : now())->setTimezone('Asia/Kolkata');

        $modeSetting = strtolower((string) PosSetting::get('consumption_reminders_mode', 'dry_run'));
        $isDryRun = $forceDryRun ?? ($modeSetting !== 'live');

        $stats = [
            'skipped_window' => false,
            'mode' => $isDryRun ? 'dry_run' : 'live',
            'processed_customers' => 0,
            'sent' => 0,
            'dry_run' => 0,
            'consolidated' => 0,
            'auto_cancelled' => 0,
            'skipped_cooldown' => 0,
            'failed' => 0,
        ];

        if (! $ignoreTimeWindow && ! $this->isWithinAllowedWindow($istNow)) {
            $stats['skipped_window'] = true;

            return $stats;
        }

        $todayStr = $istNow->toDateString();

        $dueStatuses = $isDryRun
            ? [ConsumptionReminder::STATUS_PENDING]
            : [ConsumptionReminder::STATUS_PENDING, ConsumptionReminder::STATUS_DRY_RUN_READY];

        $dueReminders = ConsumptionReminder::with(['customer.pets.petType', 'pet', 'item', 'salesBill'])
            ->whereIn('status', $dueStatuses)
            ->whereDate('scheduled_for', '<=', $todayStr)
            ->orderBy('scheduled_for')
            ->get();

        if ($dueReminders->isEmpty()) {
            return $stats;
        }

        // Group strictly by customer_id -> enforces 1-message-per-day consolidation
        $byCustomer = $dueReminders->groupBy('customer_id');

        foreach ($byCustomer as $customerId => $customerReminders) {
            /** @var Customer|null $customer */
            $customer = $customerReminders->first()?->customer;
            if (! $customer || ! $customer->status) {
                continue;
            }

            // Live double-check: auto-cancel any item/category already repurchased since the source bill
            $stillValid = collect();
            foreach ($customerReminders as $rem) {
                if ($this->hasRepurchasedSinceBill($rem)) {
                    $rem->update([
                        'status' => ConsumptionReminder::STATUS_CANCELLED_EARLY,
                        'cancelled_reason' => 'Auto-cancelled before dispatch (later purchase found)',
                    ]);
                    $stats['auto_cancelled']++;
                    continue;
                }
                $stillValid->push($rem);
            }

            if ($stillValid->isEmpty()) {
                continue;
            }

            // Anti-Spam Rule: Strict 1-message-per-day check
            $alreadySentToday = ConsumptionReminderLog::where('customer_id', $customerId)
                ->whereDate('sent_date', $todayStr)
                ->whereIn('status', ['sent', 'dry_run'])
                ->exists();

            if ($alreadySentToday) {
                $stats['skipped_cooldown']++;
                continue;
            }

            // Prioritize: Acute Medicine > Preventive Care > Supplement > Food
            /** @var Collection<int, ConsumptionReminder> $sorted */
            $sorted = $stillValid->sortByDesc(fn (ConsumptionReminder $r) => $r->priorityScore())->values();
            /** @var ConsumptionReminder $primary */
            $primary = $sorted->first();
            $secondaries = $sorted->slice(1);

            // Opt-out / Exclude-from-rewards check for non-acute commercial messages
            if ($customer->exclude_from_rewards && ! $primary->isHealthCategory()) {
                $stats['skipped_cooldown']++;
                continue;
            }

            // 3-Day Cooldown check (Acute health checks are urgent care, exempt from cooldown)
            if (! $primary->isHealthCategory()) {
                $recentNonUrgent = ConsumptionReminderLog::where('customer_id', $customerId)
                    ->whereDate('sent_date', '>=', $istNow->copy()->subDays(self::COOLDOWN_DAYS)->toDateString())
                    ->whereIn('status', ['sent', 'dry_run'])
                    ->exists();
                if ($recentNonUrgent) {
                    $stats['skipped_cooldown']++;
                    continue;
                }
            }

            $petName = $this->resolvePetName($primary, $customer);
            $message = $this->composeMessage($primary, $secondaries, $customer, $petName);
            $templateName = $this->resolveConfiguredTemplate($primary->reminder_stage);

            $stats['processed_customers']++;

            if ($isDryRun) {
                ConsumptionReminderLog::create([
                    'customer_id' => $customerId,
                    'branch_id' => $primary->branch_id,
                    'consumption_reminder_id' => $primary->id,
                    'channel' => 'dry_run',
                    'template_name' => $templateName,
                    'pet_name' => $petName,
                    'message_preview' => $message,
                    'status' => 'dry_run',
                    'sent_date' => $todayStr,
                    'dispatched_at' => $istNow,
                ]);

                $primary->update([
                    'status' => ConsumptionReminder::STATUS_DRY_RUN_READY,
                    'whatsapp_status' => 'dry_run',
                    'whatsapp_message' => $message,
                ]);
                $stats['dry_run']++;

                foreach ($secondaries as $sec) {
                    $sec->update([
                        'status' => ConsumptionReminder::STATUS_CONSOLIDATED,
                        'whatsapp_status' => 'dry_run_consolidated',
                        'whatsapp_message' => $message,
                    ]);
                    $stats['consolidated']++;
                }

                continue;
            }

            // Live WhatsApp dispatch via ChatOnClick
            $phone = trim((string) ($customer->mobile ?: $customer->phone ?: ''));
            $result = $this->sendViaChatOnClick($phone, $templateName, $customer, $petName, $primary, $message);

            if ($result['success'] ?? false) {
                ConsumptionReminderLog::create([
                    'customer_id' => $customerId,
                    'branch_id' => $primary->branch_id,
                    'consumption_reminder_id' => $primary->id,
                    'channel' => 'whatsapp',
                    'template_name' => $templateName,
                    'pet_name' => $petName,
                    'message_preview' => $message,
                    'status' => 'sent',
                    'sent_date' => $todayStr,
                    'dispatched_at' => $istNow,
                ]);

                $primary->update([
                    'status' => ConsumptionReminder::STATUS_SENT,
                    'sent_at' => $istNow,
                    'whatsapp_status' => 'sent',
                    'whatsapp_message' => $message,
                ]);
                $stats['sent']++;

                foreach ($secondaries as $sec) {
                    $sec->update([
                        'status' => ConsumptionReminder::STATUS_CONSOLIDATED,
                        'sent_at' => $istNow,
                        'whatsapp_status' => 'consolidated',
                        'whatsapp_message' => $message,
                    ]);
                    $stats['consolidated']++;
                }
            } else {
                ConsumptionReminderLog::create([
                    'customer_id' => $customerId,
                    'branch_id' => $primary->branch_id,
                    'consumption_reminder_id' => $primary->id,
                    'channel' => 'whatsapp',
                    'template_name' => $templateName,
                    'pet_name' => $petName,
                    'message_preview' => $message,
                    'status' => 'failed',
                    'error_message' => (string) ($result['error'] ?? 'Unknown ChatOnClick error'),
                    'sent_date' => $todayStr,
                    'dispatched_at' => $istNow,
                ]);

                $primary->update([
                    'whatsapp_status' => 'failed',
                    'whatsapp_message' => $message,
                ]);
                $stats['failed']++;
            }
        }

        return $stats;
    }

    public function sendManualWhatsApp(ConsumptionReminder $reminder): array
    {
        $reminder->loadMissing(['customer.pets.petType', 'pet', 'item', 'salesBill']);
        $customer = $reminder->customer;
        if (! $customer) {
            return ['success' => false, 'error' => 'Customer record missing.'];
        }

        $phone = trim((string) ($customer->mobile ?: $customer->phone ?: ''));
        $petName = $this->resolvePetName($reminder, $customer);
        $message = $this->composeMessage($reminder, collect(), $customer, $petName);
        $templateName = $this->resolveConfiguredTemplate($reminder->reminder_stage);
        $istNow = now('Asia/Kolkata');

        $result = $this->sendViaChatOnClick($phone, $templateName, $customer, $petName, $reminder, $message);

        if ($result['success'] ?? false) {
            ConsumptionReminderLog::create([
                'customer_id' => $customer->id,
                'branch_id' => $reminder->branch_id,
                'consumption_reminder_id' => $reminder->id,
                'channel' => 'whatsapp',
                'template_name' => $templateName,
                'pet_name' => $petName,
                'message_preview' => $message,
                'status' => 'sent',
                'sent_date' => $istNow->toDateString(),
                'dispatched_at' => $istNow,
            ]);

            $reminder->update([
                'status' => ConsumptionReminder::STATUS_SENT,
                'sent_at' => $istNow,
                'whatsapp_status' => 'sent',
                'whatsapp_message' => $message,
            ]);
        }

        return $result;
    }

    protected function hasRepurchasedSinceBill(ConsumptionReminder $reminder): bool
    {
        $sourceBillDate = $reminder->salesBill?->bill_date
            ? Carbon::parse($reminder->salesBill->bill_date)->toDateString()
            : $reminder->created_at?->toDateString();

        $query = DB::table('sales_bill_items as sbi')
            ->join('sales_bills as sb', 'sbi.sales_bill_id', '=', 'sb.id')
            ->join('items as i', 'sbi.item_id', '=', 'i.id')
            ->where('sb.customer_id', $reminder->customer_id)
            ->where('sb.id', '>', $reminder->sales_bill_id)
            ->whereDate('sb.bill_date', '>=', $sourceBillDate)
            ->where(function ($q) {
                $q->whereNull('sb.status')->orWhere('sb.status', '!=', 'Cancelled');
            });

        if ($reminder->consumption_category === ConsumptionReminder::CAT_ACUTE_MEDICINE) {
            $query->where('sbi.item_id', $reminder->item_id);
        } else {
            $query->where('i.consumption_category', $reminder->consumption_category);
            if ($reminder->pet_species && $reminder->pet_species !== 'All') {
                $query->where(function ($sq) use ($reminder) {
                    $sq->whereNull('i.pet_species')
                        ->orWhere('i.pet_species', 'All')
                        ->orWhere('i.pet_species', $reminder->pet_species);
                });
            }
        }

        return $query->exists();
    }

    public function resolvePetName(ConsumptionReminder $reminder, Customer $customer): string
    {
        if ($reminder->pet && filled($reminder->pet->name)) {
            return trim($reminder->pet->name);
        }

        $pets = $customer->pets ?? collect();
        if ($reminder->pet_species && $reminder->pet_species !== 'All') {
            $match = $pets->first(fn (CustomerPet $p) => filled($p->name) && strcasecmp((string) $p->petType?->name, $reminder->pet_species) === 0);
            if ($match) {
                return trim($match->name);
            }
        }

        $firstNamed = $pets->first(fn (CustomerPet $p) => filled($p->name));

        return $firstNamed ? trim($firstNamed->name) : 'your pet';
    }

    public function composeMessage(
        ConsumptionReminder $primary,
        Collection $secondaries,
        Customer $customer,
        string $petName
    ): string {
        $custName = trim((string) ($customer->name ?: 'Pet Parent'));
        $itemName = trim((string) ($primary->item?->name ?: 'Pet Care Item'));

        $body = match ($primary->reminder_stage) {
            ConsumptionReminder::STAGE_ACUTE_HEALTH_CHECK =>
                "Hi {$custName}! Checking in on {$petName}'s health after picking up {$itemName} 6 days ago. Tabiyat kaisi hai ab? Please let us know if you need any help or vet guidance.",
            ConsumptionReminder::STAGE_ACUTE_VET_FOLLOWUP =>
                "Hi {$custName}! {$petName}'s course for {$itemName} is nearing completion (Day 9). If symptoms persist, we recommend a quick Vet follow-up. Wishing {$petName} a speedy recovery!",
            ConsumptionReminder::STAGE_PREVENTIVE_DUE =>
                "Hi {$custName}! {$petName}'s Tick & Flea protection ({$itemName}) is due for its next dose. Nayee dose order karne ya store pickup ke liye reply karein — Indian Pet Company.",
            ConsumptionReminder::STAGE_SUPPLEMENT_DUE =>
                "Hi {$custName}! {$petName}'s supplement ({$itemName}) bottle khatam hone wali hai. Repeat delivery ya pickup reserve karne ke liye reply karein — Indian Pet Company.",
            default =>
                "Hi {$custName}! Time to restock {$petName}'s favourite {$itemName} before it runs out. Express Home Delivery ya store pickup ke liye reply karein — Indian Pet Company.",
        };

        if ($secondaries->isNotEmpty()) {
            $extraItems = $secondaries->map(fn (ConsumptionReminder $r) => $r->item?->name)->filter()->unique()->implode(', ');
            if ($extraItems !== '') {
                $body .= "\nAlso due soon: {$extraItems}.";
            }
        }

        return $body;
    }

    protected function resolveConfiguredTemplate(string $stage): ?string
    {
        $map = [
            ConsumptionReminder::STAGE_FOOD_DUE => 'consumption_tpl_food',
            ConsumptionReminder::STAGE_ACUTE_HEALTH_CHECK => 'consumption_tpl_acute_health',
            ConsumptionReminder::STAGE_ACUTE_VET_FOLLOWUP => 'consumption_tpl_acute_vet',
            ConsumptionReminder::STAGE_PREVENTIVE_DUE => 'consumption_tpl_preventive',
            ConsumptionReminder::STAGE_SUPPLEMENT_DUE => 'consumption_tpl_supplement',
        ];

        $key = $map[$stage] ?? null;
        if (! $key) {
            return null;
        }

        $val = trim((string) PosSetting::get($key, ''));

        return $val !== '' ? $val : null;
    }

    protected function sendViaChatOnClick(
        string $phone,
        ?string $templateName,
        Customer $customer,
        string $petName,
        ConsumptionReminder $primary,
        string $textMessage
    ): array {
        if ($templateName) {
            $custName = trim((string) ($customer->name ?: 'Pet Parent'));
            $itemName = trim((string) ($primary->item?->name ?: 'Item'));
            $dueStr = $primary->due_date ? $primary->due_date->format('d M Y') : now()->format('d M Y');

            return $this->whatsApp->sendTemplateMessage(
                $phone,
                $templateName,
                [$custName, $petName, $itemName, $dueStr],
                null,
                $primary->branch_id
            );
        }

        return $this->whatsApp->sendTextMessage($phone, $textMessage, $primary->branch_id);
    }
}
