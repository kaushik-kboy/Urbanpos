<?php

namespace App\Services\Coupons;

use App\Models\Coupon;
use App\Models\Customer;
use App\Models\CustomerCoupon;
use App\Models\Item;
use App\Models\SalesBill;
use App\Services\WhatsApp\ChatOnClickWhatsAppService;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CouponService
{
    /**
     * Pre-approved Meta / ChatOnClick WhatsApp template options for promotional coupon delivery.
     */
    public const PREDEFINED_META_TEMPLATES = [
        'ipc_coupon_offer' => [
            'label' => '1. Master All-Purpose Offer (Har Coupon Par Chalega)',
            'body' => "Hi {{1}}! Thank you for shopping with Indian Pet Company.\n{{2}}\nCoupon Code: {{3}}\nDiscount: {{4}} OFF (Min Bill: {{5}})\nValid Till: {{6}}",
            'vars' => ['Customer Name', 'Campaign / Custom Note', 'Coupon Code', 'Discount', 'Min Bill', 'Expiry Date'],
        ],
        'ipc_visit_reward' => [
            'label' => '2. 1st / 2nd / 3rd Visit Welcome & Comeback',
            'body' => "Welcome {{1}}! Thank you for visiting Indian Pet Company with {{2}}. Next visit reward:\nCode: {{3}}\nOffer: {{4}} OFF (Min Bill: {{5}})\nValid Until: {{6}}",
            'vars' => ['Customer Name', 'Pet Name', 'Coupon Code', 'Discount', 'Min Bill', 'Expiry Date'],
        ],
        'ipc_refill_reminder' => [
            'label' => '3. Refill Reminder / Shopping Category Comeback',
            'body' => "Hi {{1}}! Time to restock {{2}}'s favourite food & treats at Indian Pet Company!\nCode: {{3}}\nOffer: {{4}} OFF on bills above {{5}}\nValid Till: {{6}}",
            'vars' => ['Customer Name', 'Pet Name', 'Coupon Code', 'Discount', 'Min Bill', 'Expiry Date'],
        ],
        'ipc_pet_birthday' => [
            'label' => '4. Pet Birthday Wish + Gift Coupon',
            'body' => "Happy Birthday {{2}}! Wishing {{2}} a wonderful year ahead from Indian Pet Company!\nBirthday Code: {{3}}\nGift Offer: {{4}} OFF (Min Bill: {{5}})\nValid Till: {{6}}",
            'vars' => ['Customer Name', 'Pet Name', 'Coupon Code', 'Discount', 'Min Bill', 'Expiry Date'],
        ],
        'ipc_spa_cross_sell' => [
            'label' => '5. Retail <-> Pet Spa Cross-Sell Offer',
            'body' => "Hi {{1}}! Pamper {{2}} at Indian Pet Company!\nExclusive Offer Code: {{3}}\nOffer: {{4}} OFF (Min Bill: {{5}})\nValid Till: {{6}}",
            'vars' => ['Customer Name', 'Pet Name', 'Coupon Code', 'Discount', 'Min Bill', 'Expiry Date'],
        ],
    ];

    public function getAvailableForCustomer(int $customerId, string $channel = 'retail', ?int $branchId = null): Collection
    {
        $customer = Customer::find($customerId);
        if (! $customer || $customer->exclude_from_rewards) {
            return collect();
        }

        return CustomerCoupon::availableForCustomer($customerId)
            ->with(['coupon.targets', 'coupon.branch'])
            ->whereHas('coupon', function ($q) use ($channel, $branchId) {
                $q->whereIn('channel', [$channel, 'both'])
                  ->when($branchId, fn ($bq) => $bq->where(function ($sub) use ($branchId) {
                      $sub->whereNull('branch_id')->orWhere('branch_id', $branchId);
                  }));
            })
            ->orderBy('expires_at')
            ->get();
    }

    /**
     * Validate and compute coupon discount for a given customer, cart lines, and channel.
     *
     * @throws ValidationException
     */
    public function calculateDiscount(
        CustomerCoupon $customerCoupon,
        int $customerId,
        array $cartLines,
        string $channel = 'retail',
        float $redeemedLoyaltyPoints = 0.0,
        ?int $branchId = null
    ): array {
        $customerCoupon->loadMissing('coupon.targets', 'coupon.branch');
        $coupon = $customerCoupon->coupon;

        if ((int) $customerCoupon->customer_id !== $customerId) {
            throw ValidationException::withMessages([
                'customer_coupon_id' => ['This coupon belongs to another customer and cannot be used here.'],
            ]);
        }

        $customer = Customer::find($customerId);
        if ($customer && $customer->exclude_from_rewards) {
            throw ValidationException::withMessages([
                'customer_coupon_id' => ['This customer is excluded from rewards and coupons.'],
            ]);
        }

        if ($customerCoupon->status !== 'active') {
            throw ValidationException::withMessages([
                'customer_coupon_id' => ['This coupon has already been used or is no longer active.'],
            ]);
        }

        $today = now()->toDateString();
        if ($customerCoupon->expires_at && $customerCoupon->expires_at->toDateString() < $today) {
            throw ValidationException::withMessages([
                'customer_coupon_id' => ['This coupon has expired.'],
            ]);
        }

        if (! $coupon || ! $coupon->is_active) {
            throw ValidationException::withMessages([
                'customer_coupon_id' => ['This coupon campaign is inactive.'],
            ]);
        }

        if (($coupon->starts_at && $coupon->starts_at->toDateString() > $today)
            || ($coupon->ends_at && $coupon->ends_at->toDateString() < $today)) {
            throw ValidationException::withMessages([
                'customer_coupon_id' => ['This coupon is outside its valid campaign dates.'],
            ]);
        }

        if ($coupon->channel !== 'both' && $coupon->channel !== $channel) {
            throw ValidationException::withMessages([
                'customer_coupon_id' => ["This coupon is only valid for {$coupon->channel} bills."],
            ]);
        }

        if ($coupon->branch_id && $branchId && (int) $coupon->branch_id !== (int) $branchId) {
            $bName = $coupon->branch?->name ?? 'selected branch';
            throw ValidationException::withMessages([
                'customer_coupon_id' => ["This coupon is only valid for {$bName}."],
            ]);
        }

        if (! $coupon->allow_with_loyalty && $redeemedLoyaltyPoints > 0) {
            throw ValidationException::withMessages([
                'customer_coupon_id' => ['Reward points and this coupon cannot be combined on the same bill.'],
            ]);
        }

        $itemIds = collect($cartLines)->pluck('item_id')->filter()->unique()->all();
        $itemsMap = Item::whereIn('id', $itemIds)->get()->keyBy('id');

        $excludedItems = $coupon->targets->where('is_excluded', true)->where('target_type', 'item')->pluck('target_id')->all();
        $excludedBrands = $coupon->targets->where('is_excluded', true)->where('target_type', 'brand')->pluck('target_id')->all();
        $excludedCats = $coupon->targets->where('is_excluded', true)->where('target_type', 'category')->pluck('target_id')->all();

        $includedItems = $coupon->targets->where('is_excluded', false)->where('target_type', 'item')->pluck('target_id')->all();
        $includedBrands = $coupon->targets->where('is_excluded', false)->where('target_type', 'brand')->pluck('target_id')->all();
        $includedCats = $coupon->targets->where('is_excluded', false)->where('target_type', 'category')->pluck('target_id')->all();

        $eligibleSubtotal = 0.0;
        foreach ($cartLines as $line) {
            $itemId = (int) ($line['item_id'] ?? 0);
            $item = $itemsMap->get($itemId);
            if (! $item || ! $item->allow_coupon) {
                continue;
            }

            if (in_array($item->id, $excludedItems, true)
                || ($item->brand_id && in_array((int) $item->brand_id, $excludedBrands, true))
                || ($item->category_value_id && in_array((int) $item->category_value_id, $excludedCats, true))) {
                continue;
            }

            if ($coupon->scope !== 'bill') {
                $matchesScope = match ($coupon->scope) {
                    'item' => in_array($item->id, $includedItems, true),
                    'brand' => $item->brand_id && in_array((int) $item->brand_id, $includedBrands, true),
                    'category' => $item->category_value_id && in_array((int) $item->category_value_id, $includedCats, true),
                    default => false,
                };
                if (! $matchesScope) {
                    continue;
                }
            }

            $lineNet = (float) ($line['net_amount'] ?? ((float) ($line['qty'] ?? 0) * (float) ($line['sell_price'] ?? 0)));
            $eligibleSubtotal += max(0, $lineNet);
        }

        if ($eligibleSubtotal <= 0) {
            throw ValidationException::withMessages([
                'customer_coupon_id' => ['None of the items in this bill are eligible for this coupon.'],
            ]);
        }

        $minBill = (float) $coupon->min_bill_amount;
        if ($eligibleSubtotal < $minBill) {
            throw ValidationException::withMessages([
                'customer_coupon_id' => ['Minimum eligible amount of Rs. '.number_format($minBill, 2).' is required for this coupon.'],
            ]);
        }

        if ($coupon->discount_type === 'percent') {
            $discount = round($eligibleSubtotal * ((float) $coupon->discount_value / 100), 2);
            if ($coupon->max_discount_cap !== null && (float) $coupon->max_discount_cap > 0) {
                $discount = min($discount, (float) $coupon->max_discount_cap);
            }
        } else {
            $discount = (float) $coupon->discount_value;
        }

        $discount = round(min($discount, $eligibleSubtotal), 2);

        return [
            'discount' => $discount,
            'eligible_subtotal' => round($eligibleSubtotal, 2),
            'coupon' => $coupon,
        ];
    }

    public function redeemForBill(int $customerCouponId, SalesBill $bill): CustomerCoupon
    {
        $locked = CustomerCoupon::where('id', $customerCouponId)->lockForUpdate()->first();
        if (! $locked || (int) $locked->customer_id !== (int) $bill->customer_id || $locked->status !== 'active') {
            throw ValidationException::withMessages([
                'customer_coupon_id' => ['Selected coupon is no longer available for redemption.'],
            ]);
        }

        $locked->update([
            'status' => 'used',
            'used_at' => now(),
            'used_sales_bill_id' => $bill->id,
        ]);

        return $locked;
    }

    public function reverseForBill(SalesBill $bill): void
    {
        if (! $bill->customer_coupon_id) {
            return;
        }

        $cc = CustomerCoupon::find($bill->customer_coupon_id);
        if ($cc && $cc->status === 'used' && (int) $cc->used_sales_bill_id === (int) $bill->id) {
            $cc->update([
                'status' => 'active',
                'used_at' => null,
                'used_sales_bill_id' => null,
            ]);
        }
    }

    public function issueToCustomer(Coupon $coupon, Customer $customer, ?int $issuedForBillId = null): CustomerCoupon
    {
        $prefix = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $coupon->code_prefix ?: 'PET'));
        do {
            $code = $prefix.'-'.strtoupper(Str::random(5));
        } while (CustomerCoupon::where('unique_code', $code)->exists());

        $expiresAt = $coupon->valid_days > 0
            ? now()->addDays($coupon->valid_days)->toDateString()
            : ($coupon->ends_at ? $coupon->ends_at->toDateString() : null);

        return CustomerCoupon::create([
            'coupon_id' => $coupon->id,
            'customer_id' => $customer->id,
            'branch_id' => $coupon->branch_id,
            'unique_code' => $code,
            'status' => 'active',
            'issued_at' => now(),
            'expires_at' => $expiresAt,
            'issued_for_bill_id' => $issuedForBillId,
        ]);
    }

    public function renderWhatsAppMessage(CustomerCoupon $customerCoupon, ?string $petName = null): string
    {
        $customerCoupon->loadMissing(['coupon', 'customer']);
        $coupon = $customerCoupon->coupon;
        $customer = $customerCoupon->customer;

        $template = trim((string) ($coupon?->whatsapp_template ?? ''));
        if ($template === '') {
            $template = 'Hi {customer_name}! Thank you for visiting Indian Pet Company. Use coupon {coupon_code} to get {discount} OFF on your next bill above {min_bill}. Valid till {expiry_date}.';
        }

        $minBill = (float) ($coupon?->min_bill_amount ?? 0);
        $minBillStr = $minBill > 0 ? 'Rs. '.number_format($minBill, 0) : 'any amount';
        $expiryStr = $customerCoupon->expires_at ? $customerCoupon->expires_at->format('d M Y') : 'No Expiry';
        $resolvedPet = $petName ?: ($customer?->pets()->value('name') ?: 'your pet');

        return str_replace(
            ['{customer_name}', '{pet_name}', '{coupon_code}', '{discount}', '{min_bill}', '{expiry_date}'],
            [
                $customer?->name ?? 'Pet Parent',
                $resolvedPet,
                $customerCoupon->unique_code,
                $coupon ? $coupon->formattedDiscount() : '',
                $minBillStr,
                $expiryStr,
            ],
            $template
        );
    }

    public function sendCouponWhatsApp(CustomerCoupon $customerCoupon, ?string $petName = null): array
    {
        if (! config('services.coupons.auto_whatsapp_enabled', false)) {
            return ['success' => false, 'disabled' => true, 'error' => 'Coupon WhatsApp dispatch is currently paused.'];
        }

        $customerCoupon->loadMissing(['coupon', 'customer']);
        $customer = $customerCoupon->customer;
        $coupon = $customerCoupon->coupon;
        if (! $customer) {
            return ['success' => false, 'error' => 'Customer not found'];
        }

        /** @var ChatOnClickWhatsAppService $wa */
        $wa = app(ChatOnClickWhatsAppService::class);
        $phone = $wa->sanitizePhone($customer->phone ?: $customer->mobile);
        if (! $phone) {
            $customerCoupon->update(['whatsapp_error' => 'Invalid phone number']);

            return ['success' => false, 'error' => 'Invalid phone number'];
        }

        $branchId = $customerCoupon->branch_id ?: $coupon?->branch_id;
        $metaTemplateName = trim((string) ($coupon?->whatsapp_template_name ?? ''));

        if ($metaTemplateName !== '') {
            $minBill = (float) ($coupon?->min_bill_amount ?? 0);
            $minBillStr = $minBill > 0 ? 'Rs. '.number_format($minBill, 0) : 'any amount';
            $expiryStr = $customerCoupon->expires_at ? $customerCoupon->expires_at->format('d M Y') : 'No Expiry';
            $resolvedPet = $petName ?: ($customer->pets()->value('name') ?: 'your pet');
            $customLine = trim((string) ($coupon?->whatsapp_template ?? ''));
            if ($customLine !== '') {
                $customLine = $this->renderWhatsAppMessage($customerCoupon, $resolvedPet);
                $customLine = preg_replace('/\s+/', ' ', $customLine) ?: $customLine;
            } else {
                $customLine = trim((string) ($coupon?->name ?: 'Special Offer'));
            }

            $secondVar = $metaTemplateName === 'ipc_coupon_offer' ? $customLine : $resolvedPet;
            $variables = [
                $customer->name ?? 'Pet Parent',
                $secondVar,
                $customerCoupon->unique_code,
                $coupon ? $coupon->formattedDiscount() : '',
                $minBillStr,
                $expiryStr,
            ];

            $res = $wa->sendTemplateMessage($phone, $metaTemplateName, $variables, null, $branchId);
        } else {
            $message = $this->renderWhatsAppMessage($customerCoupon, $petName);
            $res = $wa->sendTextMessage($phone, $message, $branchId);
        }

        if ($res['success'] ?? false) {
            $customerCoupon->update([
                'whatsapp_sent_at' => now(),
                'whatsapp_error' => null,
            ]);
        } else {
            $customerCoupon->update([
                'whatsapp_error' => mb_substr((string) ($res['error'] ?? 'Failed to send'), 0, 250),
            ]);
        }

        return $res;
    }
}
