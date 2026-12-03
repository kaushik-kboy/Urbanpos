<?php

namespace App\Jobs;

use App\Models\Coupon;
use App\Models\CustomerCoupon;
use App\Models\SalesBill;
use App\Services\Coupons\CouponService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class DispatchCouponTriggersJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public int $salesBillId)
    {
    }

    public function handle(CouponService $couponService): void
    {
        $bill = SalesBill::with(['customer', 'items.item'])->find($this->salesBillId);
        if (! $bill || $bill->status === 'Cancelled' || ! $bill->customer || $bill->customer->exclude_from_rewards) {
            return;
        }

        $isSpa = strtolower((string) $bill->invoice_type) === 'spa'
            || $bill->items->contains(fn ($l) => strtolower((string) ($l->item?->product_type ?? '')) === 'service');
        $billChannel = $isSpa ? 'spa' : 'retail';

        $billCount = SalesBill::where('customer_id', $bill->customer_id)
            ->where('status', '!=', 'Cancelled')
            ->count();

        $activeCoupons = Coupon::active()
            ->whereIn('trigger_type', ['first_visit', 'second_visit', 'third_visit', 'spa_cross_sell'])
            ->where(function ($q) use ($bill) {
                $q->whereNull('branch_id')->orWhere('branch_id', $bill->branch_id);
            })
            ->get();

        foreach ($activeCoupons as $coupon) {
            if ($coupon->trigger_min_bill !== null && (float) $bill->total < (float) $coupon->trigger_min_bill) {
                continue;
            }

            if ($coupon->trigger_type === 'first_visit' && $billCount !== 1) {
                continue;
            }

            if ($coupon->trigger_type === 'second_visit' && $billCount !== 2) {
                continue;
            }

            if ($coupon->trigger_type === 'third_visit' && $billCount !== 3) {
                continue;
            }

            if ($coupon->trigger_type === 'spa_cross_sell') {
                if ($billChannel === 'retail' && $coupon->channel !== 'spa') {
                    continue;
                }
                if ($billChannel === 'spa' && $coupon->channel !== 'retail') {
                    continue;
                }
            }

            $alreadyIssued = CustomerCoupon::where('coupon_id', $coupon->id)
                ->where('customer_id', $bill->customer_id)
                ->where('issued_for_bill_id', $bill->id)
                ->exists();
            if ($alreadyIssued) {
                continue;
            }

            $cc = $couponService->issueToCustomer($coupon, $bill->customer, $bill->id);
            $couponService->sendCouponWhatsApp($cc);
        }
    }
}
