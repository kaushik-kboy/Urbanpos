<?php

namespace App\Console\Commands;

use App\Services\Consumption\ConsumptionReminderDispatcher;
use Illuminate\Console\Command;

class SendConsumptionRemindersCommand extends Command
{
    protected $signature = 'consumption:send-reminders
        {--dry-run : Stage dry-run preview logs without sending WhatsApp}
        {--live : Dispatch live WhatsApp messages (overrides dry-run setting)}
        {--force-window : Bypass 10:30 AM - 6:30 PM IST strict time window for manual runs}';

    protected $description = 'Dispatch smart anti-spam WhatsApp care & replenishment reminders for Food, Acute Medicine, Preventive Care & Supplements';

    public function handle(ConsumptionReminderDispatcher $dispatcher): int
    {
        $forceDryRun = null;
        if ($this->option('dry-run')) {
            $forceDryRun = true;
        } elseif ($this->option('live')) {
            $forceDryRun = false;
        }

        $stats = $dispatcher->dispatchDue(
            now(),
            $forceDryRun,
            (bool) $this->option('force-window')
        );

        if ($stats['skipped_window']) {
            $this->info('Skipped outside strict WhatsApp window (10:30 AM - 6:30 PM IST).');

            return self::SUCCESS;
        }

        $this->info(sprintf(
            'Mode=%s | Customers=%d | Sent=%d | DryRun=%d | Consolidated=%d | AutoCancelled=%d | CooldownSkipped=%d | Failed=%d',
            $stats['mode'],
            $stats['processed_customers'],
            $stats['sent'],
            $stats['dry_run'],
            $stats['consolidated'],
            $stats['auto_cancelled'],
            $stats['skipped_cooldown'],
            $stats['failed']
        ));

        return self::SUCCESS;
    }
}
