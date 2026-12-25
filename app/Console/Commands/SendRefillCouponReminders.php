<?php

namespace App\Console\Commands;

use App\Models\Coupon;
use App\Models\Customer;
use App\Models\CustomerCoupon;
use App\Models\CustomerPet;
use App\Models\SalesBill;
use App\Services\Coupons\CouponService;
use App\Services\Coupons\ShoppingCategoryService;
use Illuminate\Console\Command;

class SendRefillCouponReminders extends Command
{
    protected $signature = 'coupons:send-refill-reminders';
    protected $description = 'Send automated WhatsApp coupons for Follow-Up Shopping Categories, 30/45-day refill cycles, 60-day inactive win-back, and pet birthdays';

    public function handle(CouponService $couponService, ShoppingCategoryService $shoppingCategoryService): int
    {
        $totalSent = 0;

        $totalSent += $this->processShoppingCategories($couponService, $shoppingCategoryService);
        $totalSent += $this->processFollowupCycles($couponService);
        $totalSent += $this->processInactiveWinbacks($couponService);
        $totalSent += $this->processPetBirthdays($couponService);

        $this->info("Automated WhatsApp coupon reminders sent: {$totalSent}");

        return self::SUCCESS;
    }

    private function processShoppingCategories(CouponService $couponService, ShoppingCategoryService $shoppingCategoryService): int
    {
        $coupons = Coupon::active()
            ->where('trigger_type', 'shopping_category')
            ->get();

        if ($coupons->isEmpty()) {
            return 0;
        }

        $sent = 0;

        foreach ($coupons as $coupon) {
            $targetCats = array_values(array_filter(array_map('strval', (array) ($coupon->target_shopping_categories ?? []))));
            if (empty($targetCats)) {
                continue;
            }

            $cooldownDays = max(20, (int) ($coupon->valid_days ?: 20));
            $matches = $shoppingCategoryService->getCustomerPurchaseStates(
                branchId: $coupon->branch_id ? (int) $coupon->branch_id : null,
                onlyCategories: $targetCats
            );

            foreach ($matches as $entry) {
                /** @var Customer $customer */
                $customer = $entry['customer'];

                $recentlySent = CustomerCoupon::where('coupon_id', $coupon->id)
                    ->where('customer_id', $customer->id)
                    ->where(function ($q) use ($cooldownDays) {
                        $q->where('issued_at', '>=', now()->subDays($cooldownDays))
                            ->orWhere('status', 'active');
                    })
                    ->exists();
                if ($recentlySent) {
                    continue;
                }

                $cc = $couponService->issueToCustomer($coupon, $customer);
                $res = $couponService->sendCouponWhatsApp($cc);
                if ($res['success'] ?? false) {
                    $sent++;
                }
            }
        }

        return $sent;
    }

    private function processFollowupCycles(CouponService $couponService): int
    {
        $coupons = Coupon::active()
            ->where('trigger_type', 'followup_cycle')
            ->whereNotNull('target_followup_days')
            ->get();

        $sent = 0;

        foreach ($coupons as $coupon) {
            $days = (int) $coupon->target_followup_days;
            if ($days <= 0) {
                continue;
            }

            $windowStart = now()->subDays($days)->toDateString();
            $windowEnd = now()->subDays(max(1, $days - 4))->toDateString();

            $customerIds = SalesBill::query()
                ->where('status', '!=', 'Cancelled')
                ->when($coupon->branch_id, fn ($q) => $q->where('branch_id', $coupon->branch_id))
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
                    $sent++;
                }
            }
        }

        return $sent;
    }

    private function processInactiveWinbacks(CouponService $couponService): int
    {
        $coupons = Coupon::active()
            ->where('trigger_type', 'inactive_winback')
            ->get();

        $sent = 0;

        foreach ($coupons as $coupon) {
            $inactiveDays = (int) ($coupon->target_followup_days ?: 60);
            $cutoff = now()->subDays($inactiveDays)->toDateString();

            $customerIds = SalesBill::query()
                ->where('status', '!=', 'Cancelled')
                ->when($coupon->branch_id, fn ($q) => $q->where('branch_id', $coupon->branch_id))
                ->selectRaw('customer_id, MAX(DATE(bill_date)) as last_bill_date')
                ->groupBy('customer_id')
                ->havingRaw('last_bill_date <= ?', [$cutoff])
                ->pluck('customer_id');

            if ($customerIds->isEmpty()) {
                continue;
            }

            $customers = Customer::whereIn('id', $customerIds)
                ->where('status', true)
                ->where('exclude_from_rewards', false)
                ->get();

            foreach ($customers as $customer) {
                $recentlySent = CustomerCoupon::where('coupon_id', $coupon->id)
                    ->where('customer_id', $customer->id)
                    ->where('issued_at', '>=', now()->subDays($inactiveDays))
                    ->exists();
                if ($recentlySent) {
                    continue;
                }

                $cc = $couponService->issueToCustomer($coupon, $customer);
                $res = $couponService->sendCouponWhatsApp($cc);
                if ($res['success'] ?? false) {
                    $sent++;
                }
            }
        }

        return $sent;
    }

    private function processPetBirthdays(CouponService $couponService): int
    {
        $coupons = Coupon::active()
            ->where('trigger_type', 'pet_birthday')
            ->get();

        if ($coupons->isEmpty()) {
            return 0;
        }

        $todayPrefix = now()->format('d-m-');
        $pets = CustomerPet::with('customer')
            ->where('birth_date', 'like', $todayPrefix.'%')
            ->whereHas('customer', fn ($q) => $q->where('status', true)->where('exclude_from_rewards', false))
            ->get();

        if ($pets->isEmpty()) {
            return 0;
        }

        $sent = 0;

        foreach ($coupons as $coupon) {
            foreach ($pets as $pet) {
                $customer = $pet->customer;
                if (! $customer) {
                    continue;
                }
                if ($coupon->branch_id && $customer->branch_id && (int) $coupon->branch_id !== (int) $customer->branch_id) {
                    continue;
                }

                $sentThisYear = CustomerCoupon::where('coupon_id', $coupon->id)
                    ->where('customer_id', $customer->id)
                    ->where('issued_at', '>=', now()->startOfYear())
                    ->exists();
                if ($sentThisYear) {
                    continue;
                }

                $cc = $couponService->issueToCustomer($coupon, $customer);
                $res = $couponService->sendCouponWhatsApp($cc, $pet->name);
                if ($res['success'] ?? false) {
                    $sent++;
                }
            }
        }

        return $sent;
    }
}
