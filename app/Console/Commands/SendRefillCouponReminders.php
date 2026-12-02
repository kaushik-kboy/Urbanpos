<?php

namespace App\Console\Commands;

use App\Models\Coupon;
use App\Models\Customer;
use App\Models\CustomerCoupon;
use App\Models\SalesBill;
use App\Services\Coupons\CouponService;
use Illuminate\Console\Command;

class SendRefillCouponReminders extends Command
{
    protected $signature = 'coupons:send-refill-reminders';
    protected $description = 'Send automated WhatsApp refill coupons for 30-day and 45-day purchase cycle customers';

    public function handle(CouponService $couponService): int
    {
        $coupons = Coupon::active()
            ->where('trigger_type', 'followup_cycle')
            ->whereNotNull('target_followup_days')
            ->get();

        $totalSent = 0;

        foreach ($coupons as $coupon) {
            $days = (int) $coupon->target_followup_days;
            if ($days <= 0) {
                continue;
            }

            $windowStart = now()->subDays($days)->toDateString();
            $windowEnd = now()->subDays(max(1, $days - 4))->toDateString();

            $customerIds = SalesBill::query()
                ->where('status', '!=', 'Cancelled')
                ->selectRaw('customer_id, MAX(DATE(bill_date)) as last_bill_date')
                ->groupBy('customer_id')
                ->havingRaw('last_bill_date BETWEEN ? AND ?', [$windowStart, $windowEnd])
                ->pluck('customer_id');

            if ($customerIds->isEmpty()) {
                continue;
            }

            $customers = Customer::with('category')
                ->whereIn('id', $customerIds)
                ->where('status', true)
                ->where('exclude_from_rewards', false)
                ->get();

            foreach ($customers as $customer) {
                $catName = strtolower((string) ($customer->category?->name ?? ''));
                if ($catName !== '' && str_contains($catName, 'day') && ! str_contains($catName, (string) $days)) {
                    continue;
                }

                $recentlySent = CustomerCoupon::where('coupon_id', $coupon->id)
                    ->where('customer_id', $customer->id)
                    ->where('issued_at', '>=', now()->subDays($days))
                    ->exists();
                if ($recentlySent) {
                    continue;
                }

                $cc = $couponService->issueToCustomer($coupon, $customer);
                $res = $couponService->sendCouponWhatsApp($cc);
                if ($res['success'] ?? false) {
                    $totalSent++;
                }
            }
        }

        $this->info("Refill coupon reminders sent: {$totalSent}");

        return self::SUCCESS;
    }
}
