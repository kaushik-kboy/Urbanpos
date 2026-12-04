<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('pos:heartbeat')->hourly();

// Hourly recalculation of Smart Replenishment demand velocity & stock metrics
Schedule::command('replenishment:calculate')
    ->hourly()
    ->withoutOverlapping();

// Nightly Automated Database Backup at 11:00 PM IST (23:00)
Schedule::command('pos:backup --type=nightly')
    ->dailyAt('23:00')
    ->timezone('Asia/Kolkata');

Schedule::command('db:backup --clean')
    ->dailyAt('23:00')
    ->timezone('Asia/Kolkata');

// Daily 10:00 AM IST: 30-day & 45-day refill WhatsApp coupon reminders
Schedule::command('coupons:send-refill-reminders')
    ->dailyAt('10:00')
    ->timezone('Asia/Kolkata')
    ->withoutOverlapping();

// Smart Anti-Spam Consumption & Health Reminders (strict 10:30 AM - 6:30 PM IST window)
Schedule::command('consumption:send-reminders')
    ->everyFifteenMinutes()
    ->between('10:30', '18:30')
    ->timezone('Asia/Kolkata')
    ->withoutOverlapping();
