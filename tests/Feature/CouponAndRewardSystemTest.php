<?php

namespace Tests\Feature;

use App\Jobs\DispatchCouponTriggersJob;
use App\Models\Branch;
use App\Models\Coupon;
use App\Models\Customer;
use App\Models\CustomerCategory;
use App\Models\CustomerCoupon;
use App\Models\Item;
use App\Models\ItemStock;
use App\Models\LoyaltyProgram;
use App\Models\SalesBill;
use App\Models\User;
use App\Services\Coupons\CouponService;
use App\Services\Loyalty\LoyaltyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class CouponAndRewardSystemTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private Branch $branch;
    private CustomerCategory $cat30;
    private Customer $custA;
    private Customer $custB;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.coupons.auto_whatsapp_enabled' => true]);
        User::factory()->create();
        $this->owner = User::factory()->create(['name' => 'Owner', 'email' => 'owner_coupon@example.test']);
        $this->owner->assignRole('Owner');
        $this->branch = Branch::create(['name' => 'Main Branch', 'state' => 'Gujarat', 'status' => true]);
        $this->cat30 = CustomerCategory::create(['name' => '30 Days Buyers', 'enable_loyalty' => true, 'status' => true]);
        $this->custA = Customer::create(['name' => 'Rahul', 'mobile' => '9876543210', 'customer_category_id' => $this->cat30->id, 'status' => true]);
        $this->custB = Customer::create(['name' => 'Amit', 'mobile' => '9876500000', 'customer_category_id' => $this->cat30->id, 'status' => true]);
    }

    public function test_admin_can_create_and_issue_user_locked_coupon(): void
    {
        Http::fake();

        $this->actingAs($this->owner)->post(route('master.coupons.store'), [
            'name' => 'Welcome 150 Off',
            'code_prefix' => 'PET150',
            'scope' => 'bill',
            'discount_type' => 'flat',
            'discount_value' => 150,
            'min_bill_amount' => 500,
            'channel' => 'both',
            'trigger_type' => 'manual',
            'valid_days' => 20,
            'is_active' => 1,
        ])->assertRedirect(route('master.coupons.index'));

        $coupon = Coupon::firstOrFail();

        $this->actingAs($this->owner)->post(route('master.coupons.issue', $coupon), [
            'customer_ids' => [$this->custA->id],
            'send_whatsapp' => 0,
        ])->assertRedirect(route('master.coupons.issue-form', $coupon));

        $cc = CustomerCoupon::where('customer_id', $this->custA->id)->firstOrFail();
        $this->assertSame('active', $cc->status);
        $this->assertStringStartsWith('PET150-', $cc->unique_code);

        // Customer A sees it in loyalty/coupons endpoint, Customer B does not
        $resA = $this->actingAs($this->owner)->getJson(route('sales.sales-bills.customer-loyalty', $this->custA));
        $resA->assertOk()->assertJsonCount(1, 'available_coupons');

        $resB = $this->actingAs($this->owner)->getJson(route('sales.sales-bills.customer-loyalty', $this->custB));
        $resB->assertOk()->assertJsonCount(0, 'available_coupons');
    }

    public function test_coupon_enforces_user_lock_excluded_items_one_time_use_and_loyalty_stacking(): void
    {
        $dogFood = Item::create(['name' => 'Dog Food', 'item_code' => 'DF1', 'cost_price' => 500, 'sell_price' => 1000, 'mrp' => 1000, 'status' => true, 'allow_coupon' => true]);
        $vaccine = Item::create(['name' => 'Rabies Vaccine', 'item_code' => 'VAC1', 'cost_price' => 200, 'sell_price' => 500, 'mrp' => 500, 'status' => true, 'allow_coupon' => false]);

        $coupon = Coupon::create([
            'name' => '10% Off Max 300',
            'code_prefix' => 'SAVE10',
            'scope' => 'bill',
            'discount_type' => 'percent',
            'discount_value' => 10,
            'max_discount_cap' => 300,
            'min_bill_amount' => 500,
            'channel' => 'retail',
            'trigger_type' => 'manual',
            'valid_days' => 15,
            'allow_with_loyalty' => false,
            'is_active' => true,
        ]);

        /** @var CouponService $svc */
        $svc = app(CouponService::class);
        $cc = $svc->issueToCustomer($coupon, $this->custA);

        $lines = [
            ['item_id' => $dogFood->id, 'qty' => 1, 'sell_price' => 1000, 'net_amount' => 1000],
            ['item_id' => $vaccine->id, 'qty' => 1, 'sell_price' => 500, 'net_amount' => 500],
        ];

        // 1. Excluded item (Vaccine 500) is skipped -> 10% of 1000 = 100
        $calc = $svc->calculateDiscount($cc, $this->custA->id, $lines, 'retail', 0);
        $this->assertEquals(100.0, $calc['discount']);
        $this->assertEquals(1000.0, $calc['eligible_subtotal']);

        // 2. Customer B cannot use Customer A's coupon
        $this->expectException(ValidationException::class);
        $svc->calculateDiscount($cc, $this->custB->id, $lines, 'retail', 0);
    }

    public function test_coupon_blocks_loyalty_stacking_and_reuse_after_redemption(): void
    {
        $dogFood = Item::create(['name' => 'Dog Food', 'item_code' => 'DF2', 'cost_price' => 500, 'sell_price' => 1000, 'mrp' => 1000, 'status' => true, 'allow_coupon' => true]);
        $coupon = Coupon::create([
            'name' => 'Flat 150',
            'code_prefix' => 'FLAT150',
            'scope' => 'bill',
            'discount_type' => 'flat',
            'discount_value' => 150,
            'min_bill_amount' => 500,
            'channel' => 'both',
            'trigger_type' => 'manual',
            'valid_days' => 15,
            'allow_with_loyalty' => false,
            'is_active' => true,
        ]);

        $svc = app(CouponService::class);
        $cc = $svc->issueToCustomer($coupon, $this->custA);
        $lines = [['item_id' => $dogFood->id, 'qty' => 1, 'sell_price' => 1000, 'net_amount' => 1000]];

        // Stacking with loyalty rejected
        $thrown = false;
        try {
            $svc->calculateDiscount($cc, $this->custA->id, $lines, 'retail', 50);
        } catch (ValidationException) {
            $thrown = true;
        }
        $this->assertTrue($thrown, 'Should reject stacking coupon with loyalty points');

        // Redeem on bill
        $bill = SalesBill::create([
            'bill_number' => 'SI-TEST-1',
            'bill_date' => now(),
            'customer_id' => $this->custA->id,
            'branch_id' => $this->branch->id,
            'user_id' => $this->owner->id,
            'total' => 850,
            'status' => 'Posted',
            'customer_coupon_id' => $cc->id,
            'coupon_code' => $cc->unique_code,
            'coupon_discount' => 150,
        ]);
        $svc->redeemForBill($cc->id, $bill);
        $this->assertSame('used', $cc->fresh()->status);

        // Reuse rejected
        $this->expectException(ValidationException::class);
        $svc->calculateDiscount($cc->fresh(), $this->custA->id, $lines, 'retail', 0);
    }

    public function test_excluded_customer_gets_no_loyalty_and_auto_triggers_skip_them(): void
    {
        LoyaltyProgram::create([
            'name' => 'Default',
            'start_date' => now()->subDay(),
            'points_per_hundred' => 5,
            'min_points_redeem' => 10,
            'amount_per_point' => 1,
            'status' => true,
        ]);

        $this->custA->update(['exclude_from_rewards' => true]);
        $loyalty = app(LoyaltyService::class);

        $info = $loyalty->getCustomerLoyalty($this->custA->fresh());
        $this->assertFalse($info['enable_loyalty']);

        $bill = SalesBill::create([
            'bill_number' => 'SI-EX-1',
            'bill_date' => now(),
            'customer_id' => $this->custA->id,
            'branch_id' => $this->branch->id,
            'user_id' => $this->owner->id,
            'total' => 2500,
            'status' => 'Posted',
        ]);
        $this->assertNull($loyalty->accruePointsForBill($bill));

        Coupon::create([
            'name' => '1st Visit Welcome',
            'code_prefix' => 'WELCOME',
            'scope' => 'bill',
            'discount_type' => 'flat',
            'discount_value' => 150,
            'min_bill_amount' => 1000,
            'channel' => 'both',
            'trigger_type' => 'first_visit',
            'valid_days' => 20,
            'is_active' => true,
        ]);

        (new DispatchCouponTriggersJob($bill->id))->handle(app(CouponService::class));
        $this->assertSame(0, CustomerCoupon::where('customer_id', $this->custA->id)->count());

        // Non-excluded Customer B gets auto-triggered 1st visit coupon on 1st bill
        $billB = SalesBill::create([
            'bill_number' => 'SI-B-1',
            'bill_date' => now(),
            'customer_id' => $this->custB->id,
            'branch_id' => $this->branch->id,
            'user_id' => $this->owner->id,
            'total' => 2500,
            'status' => 'Posted',
        ]);
        (new DispatchCouponTriggersJob($billB->id))->handle(app(CouponService::class));
        $this->assertSame(1, CustomerCoupon::where('customer_id', $this->custB->id)->count());

        // Refill reminder command runs cleanly
        $this->artisan('coupons:send-refill-reminders')->assertExitCode(0);
    }

    public function test_branch_wise_coupon_is_restricted_to_its_branch(): void
    {
        $branch2 = Branch::create(['name' => 'Second Branch', 'state' => 'Gujarat', 'status' => true]);
        $item = Item::create(['name' => 'Cat Food', 'item_code' => 'CF1', 'cost_price' => 400, 'sell_price' => 800, 'mrp' => 800, 'status' => true, 'allow_coupon' => true]);

        $coupon = Coupon::create([
            'branch_id' => $this->branch->id,
            'name' => 'Main Branch Only',
            'code_prefix' => 'MAIN100',
            'scope' => 'bill',
            'discount_type' => 'flat',
            'discount_value' => 100,
            'min_bill_amount' => 500,
            'channel' => 'both',
            'trigger_type' => 'manual',
            'valid_days' => 15,
            'is_active' => true,
        ]);

        $svc = app(CouponService::class);
        $cc = $svc->issueToCustomer($coupon, $this->custA);
        $this->assertSame($this->branch->id, $cc->branch_id);

        // Visible for Branch 1, hidden for Branch 2
        $this->assertCount(1, $svc->getAvailableForCustomer($this->custA->id, 'retail', $this->branch->id));
        $this->assertCount(0, $svc->getAvailableForCustomer($this->custA->id, 'retail', $branch2->id));

        $lines = [['item_id' => $item->id, 'qty' => 1, 'sell_price' => 800, 'net_amount' => 800]];
        $calc = $svc->calculateDiscount($cc, $this->custA->id, $lines, 'retail', 0, $this->branch->id);
        $this->assertEquals(100.0, $calc['discount']);

        $this->expectException(ValidationException::class);
        $svc->calculateDiscount($cc, $this->custA->id, $lines, 'retail', 0, $branch2->id);
    }

    public function test_inactive_winback_and_pet_birthday_reminders_fire_without_duplicates(): void
    {
        Http::fake();

        // Inactive customer (last bill 65 days ago)
        SalesBill::create([
            'bill_number' => 'SI-OLD-1',
            'bill_date' => now()->subDays(65),
            'customer_id' => $this->custA->id,
            'branch_id' => $this->branch->id,
            'user_id' => $this->owner->id,
            'total' => 1200,
            'status' => 'Posted',
        ]);

        // Pet whose birthday is today
        \App\Models\CustomerPet::create([
            'customer_id' => $this->custB->id,
            'name' => 'Bruno',
            'birth_date' => now()->format('d-m-') . '2022',
        ]);

        $winback = Coupon::create([
            'name' => 'WinBack 200',
            'code_prefix' => 'MISSYOU',
            'scope' => 'bill',
            'discount_type' => 'flat',
            'discount_value' => 200,
            'min_bill_amount' => 1000,
            'channel' => 'both',
            'trigger_type' => 'inactive_winback',
            'target_followup_days' => 60,
            'valid_days' => 20,
            'is_active' => true,
        ]);

        $bday = Coupon::create([
            'name' => 'Pet Birthday Treat',
            'code_prefix' => 'BDAY',
            'scope' => 'bill',
            'discount_type' => 'flat',
            'discount_value' => 150,
            'min_bill_amount' => 500,
            'channel' => 'both',
            'trigger_type' => 'pet_birthday',
            'valid_days' => 10,
            'whatsapp_template' => 'Happy Birthday {pet_name}! Use {coupon_code} for {discount} off.',
            'is_active' => true,
        ]);

        $this->artisan('coupons:send-refill-reminders')->assertExitCode(0);

        $this->assertSame(1, CustomerCoupon::where('coupon_id', $winback->id)->where('customer_id', $this->custA->id)->count());
        $bdayCc = CustomerCoupon::where('coupon_id', $bday->id)->where('customer_id', $this->custB->id)->first();
        $this->assertNotNull($bdayCc);
        $this->assertStringContainsString('Happy Birthday Bruno!', app(CouponService::class)->renderWhatsAppMessage($bdayCc, 'Bruno'));

        // Running again same day must not issue duplicates
        $this->artisan('coupons:send-refill-reminders')->assertExitCode(0);
        $this->assertSame(1, CustomerCoupon::where('coupon_id', $winback->id)->where('customer_id', $this->custA->id)->count());
        $this->assertSame(1, CustomerCoupon::where('coupon_id', $bday->id)->where('customer_id', $this->custB->id)->count());
    }

    public function test_end_to_end_http_sales_bill_store_with_coupon_and_cancel_reversal(): void
    {
        Http::fake();

        $gst = \App\Models\GstTax::firstOrCreate(['percentage' => 18], ['name' => 'GST 18%', 'description' => 'GST 18%', 'status' => true]);
        $item = Item::create([
            'name' => 'Royal Canin 4kg',
            'item_code' => 'RC4',
            'cost_price' => 1000,
            'sell_price' => 1500,
            'mrp' => 1500,
            'gst_tax_id' => $gst->id,
            'tax_inclusive' => true,
            'status' => true,
            'allow_coupon' => true,
        ]);
        ItemStock::create(['item_id' => $item->id, 'branch_id' => $this->branch->id, 'quantity' => 10]);

        $coupon = Coupon::create([
            'branch_id' => $this->branch->id,
            'name' => 'Flat 150 Bill',
            'code_prefix' => 'E2E150',
            'scope' => 'bill',
            'discount_type' => 'flat',
            'discount_value' => 150,
            'min_bill_amount' => 1000,
            'channel' => 'retail',
            'trigger_type' => 'manual',
            'valid_days' => 15,
            'is_active' => true,
        ]);

        $cc = app(CouponService::class)->issueToCustomer($coupon, $this->custA);

        // 1. Preview endpoint returns exact 150 discount
        $this->actingAs($this->owner)->postJson(route('sales.sales-bills.preview-coupon'), [
            'customer_coupon_id' => $cc->id,
            'customer_id' => $this->custA->id,
            'branch_id' => $this->branch->id,
            'channel' => 'retail',
            'items' => [['item_id' => $item->id, 'qty' => 1, 'sell_price' => 1500, 'net_amount' => 1500]],
        ])->assertOk()->assertJsonPath('discount', 150);

        $cashTender = \App\Models\TenderType::create([
            'name' => 'Cash',
            'status' => true,
            'mode' => 'Cash',
            'branch_id' => $this->branch->id,
        ]);

        // 2. Store SalesBill with coupon applied (1500 - 150 = 1350)
        $this->actingAs($this->owner)->post(route('sales.sales-bills.store'), [
            'posting_key' => (string) \Illuminate\Support\Str::uuid(),
            'bill_date' => now()->format('Y-m-d H:i:s'),
            'customer_id' => $this->custA->id,
            'branch_id' => $this->branch->id,
            'invoice_type' => 'Retail Invoice',
            'delivery_type' => 'Delivered',
            'sales_type' => 'Local',
            'payment_type' => 'Cash',
            'payments' => [['tender_type_id' => $cashTender->id, 'amount' => 1350]],
            'customer_coupon_id' => $cc->id,
            'items' => [[
                'item_id' => $item->id,
                'qty' => 1,
                'sell_price' => 1500,
                'mrp' => 1500,
                'disc_percent' => 0,
                'disc_amount' => 0,
                'gst_percent' => 18,
            ]],
        ])->assertSessionHasNoErrors();

        $bill = SalesBill::latest('id')->firstOrFail();
        $this->assertEquals(150.0, (float) $bill->coupon_discount);
        $this->assertSame($cc->unique_code, $bill->coupon_code);
        $this->assertEquals(1350.0, (float) $bill->total);
        $this->assertSame('used', $cc->fresh()->status);
        $this->assertEquals($bill->id, $cc->fresh()->used_sales_bill_id);

        // 3. Delete/Cancel bill restores coupon back to active
        $this->actingAs($this->owner)->delete(route('sales.sales-bills.destroy', $bill))->assertRedirect();
        $this->assertSame('active', $cc->fresh()->status);
        $this->assertNull($cc->fresh()->used_sales_bill_id);
    }

    public function test_brand_scope_and_spa_channel_isolation(): void
    {
        $brandA = \App\Models\Brand::create(['name' => 'Royal Canin', 'status' => true]);
        $brandB = \App\Models\Brand::create(['name' => 'Pedigree', 'status' => true]);

        $itemA = Item::create(['name' => 'RC Pack', 'item_code' => 'RCB', 'brand_id' => $brandA->id, 'cost_price' => 500, 'sell_price' => 1000, 'mrp' => 1000, 'status' => true, 'allow_coupon' => true]);
        $itemB = Item::create(['name' => 'Pedigree Pack', 'item_code' => 'PDB', 'brand_id' => $brandB->id, 'cost_price' => 200, 'sell_price' => 500, 'mrp' => 500, 'status' => true, 'allow_coupon' => true]);

        $brandCoupon = Coupon::create([
            'name' => '10% Off Royal Canin',
            'code_prefix' => 'RC10',
            'scope' => 'brand',
            'discount_type' => 'percent',
            'discount_value' => 10,
            'min_bill_amount' => 500,
            'channel' => 'spa',
            'trigger_type' => 'manual',
            'valid_days' => 15,
            'is_active' => true,
        ]);
        \App\Models\CouponTarget::create([
            'coupon_id' => $brandCoupon->id,
            'target_type' => 'brand',
            'target_id' => $brandA->id,
            'is_excluded' => false,
        ]);

        $svc = app(CouponService::class);
        $cc = $svc->issueToCustomer($brandCoupon, $this->custA);

        // Hidden for retail, visible for spa
        $this->assertCount(0, $svc->getAvailableForCustomer($this->custA->id, 'retail'));
        $this->assertCount(1, $svc->getAvailableForCustomer($this->custA->id, 'spa'));

        $lines = [
            ['item_id' => $itemA->id, 'qty' => 1, 'sell_price' => 1000, 'net_amount' => 1000],
            ['item_id' => $itemB->id, 'qty' => 1, 'sell_price' => 500, 'net_amount' => 500],
        ];

        // Applies 10% ONLY on Brand A (1000 -> 100), skips Brand B (500)
        $calc = $svc->calculateDiscount($cc, $this->custA->id, $lines, 'spa');
        $this->assertEquals(100.0, $calc['discount']);
        $this->assertEquals(1000.0, $calc['eligible_subtotal']);
    }

    public function test_coupon_search_targets_and_datepicker_dmy_dates_work(): void
    {
        $brand = \App\Models\Brand::create(['name' => 'Royal Canin Brand', 'status' => true]);
        $incItem = Item::create(['name' => 'Royal Canin Maxi 10kg', 'item_code' => 'RC01', 'brand_id' => $brand->id, 'mrp' => 8420, 'sell_price' => 8420, 'status' => true]);
        $excItem = Item::create(['name' => 'Pedigree Excluded', 'item_code' => 'PD99', 'mrp' => 500, 'sell_price' => 500, 'status' => true]);

        $this->actingAs($this->owner)
            ->get(route('master.coupons.create'))
            ->assertOk();

        $this->actingAs($this->owner)
            ->get(route('master.loyalty-points.index'))
            ->assertOk();

        $this->actingAs($this->owner)
            ->getJson(route('master.coupons.search-targets', ['type' => 'item', 'q' => 'RC01']))
            ->assertOk()
            ->assertJsonPath('results.0.item_code', 'RC01');

        $this->actingAs($this->owner)
            ->getJson(route('master.coupons.search-targets', ['type' => 'brand', 'q' => 'RC01']))
            ->assertOk()
            ->assertJsonPath('results.0.id', $brand->id)
            ->assertJsonPath('results.0.name', 'Royal Canin Brand')
            ->assertJsonPath('results.0.matched_item', '[RC01] Royal Canin Maxi 10kg');

        $this->actingAs($this->owner)->post(route('master.coupons.store'), [
            'name' => 'Datepicker DMY Campaign',
            'code_prefix' => 'DMY50',
            'scope' => 'item',
            'discount_type' => 'flat',
            'discount_value' => 50,
            'channel' => 'both',
            'trigger_type' => 'manual',
            'valid_days' => 10,
            'starts_at' => '03-12-2026',
            'ends_at' => '31-12-2026',
            'included_item_ids' => [$incItem->id],
            'excluded_item_ids' => [$excItem->id],
            'excluded_brand_ids' => [$brand->id],
            'is_active' => 1,
        ])->assertRedirect(route('master.coupons.index'));

        $coupon = Coupon::where('code_prefix', 'DMY50')->firstOrFail();
        $this->assertEquals('2026-12-03', $coupon->starts_at->format('Y-m-d'));
        $this->assertEquals('2026-12-31', $coupon->ends_at->format('Y-m-d'));
        $this->assertDatabaseHas('coupon_targets', [
            'coupon_id' => $coupon->id,
            'target_type' => 'item',
            'target_id' => $incItem->id,
            'is_excluded' => false,
        ]);

        $this->actingAs($this->owner)
            ->get(route('master.coupons.edit', $coupon))
            ->assertOk()
            ->assertSee('Royal Canin Maxi 10kg', false)
            ->assertSee('Pedigree Excluded', false)
            ->assertSee('Royal Canin Brand', false)
            ->assertSee('Jis Par Coupon LAGEGA', false)
            ->assertSee('Jis Par Coupon NAHI LAGEGA', false);
    }

    public function test_first_second_third_visit_triggers_fire_in_exact_order(): void
    {
        $c1 = Coupon::create([
            'name' => '1st Visit',
            'code_prefix' => 'VISIT1',
            'scope' => 'bill',
            'discount_type' => 'flat',
            'discount_value' => 100,
            'min_bill_amount' => 0,
            'channel' => 'both',
            'trigger_type' => 'first_visit',
            'valid_days' => 20,
            'is_active' => true,
        ]);
        $c2 = Coupon::create([
            'name' => '2nd Visit',
            'code_prefix' => 'VISIT2',
            'scope' => 'bill',
            'discount_type' => 'flat',
            'discount_value' => 150,
            'min_bill_amount' => 0,
            'channel' => 'both',
            'trigger_type' => 'second_visit',
            'valid_days' => 20,
            'is_active' => true,
        ]);
        $c3 = Coupon::create([
            'name' => '3rd Visit VIP',
            'code_prefix' => 'VISIT3',
            'scope' => 'bill',
            'discount_type' => 'flat',
            'discount_value' => 250,
            'min_bill_amount' => 0,
            'channel' => 'both',
            'trigger_type' => 'third_visit',
            'valid_days' => 20,
            'is_active' => true,
        ]);

        $b1 = SalesBill::create([
            'bill_number' => 'V-1',
            'bill_date' => now(),
            'customer_id' => $this->custA->id,
            'branch_id' => $this->branch->id,
            'user_id' => $this->owner->id,
            'total' => 1000,
            'status' => 'Posted',
        ]);
        (new DispatchCouponTriggersJob($b1->id))->handle(app(CouponService::class));
        $this->assertSame(1, CustomerCoupon::where('coupon_id', $c1->id)->where('customer_id', $this->custA->id)->count());
        $this->assertSame(0, CustomerCoupon::where('coupon_id', $c2->id)->where('customer_id', $this->custA->id)->count());
        $this->assertSame(0, CustomerCoupon::where('coupon_id', $c3->id)->where('customer_id', $this->custA->id)->count());

        $b2 = SalesBill::create([
            'bill_number' => 'V-2',
            'bill_date' => now(),
            'customer_id' => $this->custA->id,
            'branch_id' => $this->branch->id,
            'user_id' => $this->owner->id,
            'total' => 1000,
            'status' => 'Posted',
        ]);
        (new DispatchCouponTriggersJob($b2->id))->handle(app(CouponService::class));
        $this->assertSame(1, CustomerCoupon::where('coupon_id', $c2->id)->where('customer_id', $this->custA->id)->count());
        $this->assertSame(0, CustomerCoupon::where('coupon_id', $c3->id)->where('customer_id', $this->custA->id)->count());

        $b3 = SalesBill::create([
            'bill_number' => 'V-3',
            'bill_date' => now(),
            'customer_id' => $this->custA->id,
            'branch_id' => $this->branch->id,
            'user_id' => $this->owner->id,
            'total' => 1000,
            'status' => 'Posted',
        ]);
        (new DispatchCouponTriggersJob($b3->id))->handle(app(CouponService::class));
        $this->assertSame(1, CustomerCoupon::where('coupon_id', $c3->id)->where('customer_id', $this->custA->id)->count());
    }

    public function test_shopping_category_filter_inline_issue_and_auto_trigger_work(): void
    {
        // custA last bill 38 days ago -> Yellow (31-45 Days)
        SalesBill::create([
            'bill_number' => 'SC-A-1',
            'bill_date' => now()->subDays(38),
            'customer_id' => $this->custA->id,
            'branch_id' => $this->branch->id,
            'user_id' => $this->owner->id,
            'total' => 1200,
            'status' => 'Posted',
        ]);
        // custB last bill 5 days ago -> Green (0-30 Days)
        SalesBill::create([
            'bill_number' => 'SC-B-1',
            'bill_date' => now()->subDays(5),
            'customer_id' => $this->custB->id,
            'branch_id' => $this->branch->id,
            'user_id' => $this->owner->id,
            'total' => 1200,
            'status' => 'Posted',
        ]);

        // 1. Search Customers API filters strictly by Follow-Up Shopping Category
        $this->actingAs($this->owner)
            ->getJson(route('master.coupons.search-customers', ['shopping_categories' => ['Yellow']]))
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('customers.0.id', $this->custA->id)
            ->assertJsonPath('customers.0.shopping_category', 'Yellow');

        // 2. Inline issue during Coupon Create for Yellow band
        $this->actingAs($this->owner)->post(route('master.coupons.store'), [
            'name' => 'Yellow Refill Push',
            'code_prefix' => 'YLW100',
            'scope' => 'bill',
            'discount_type' => 'flat',
            'discount_value' => 100,
            'channel' => 'both',
            'trigger_type' => 'shopping_category',
            'target_shopping_categories' => ['Yellow'],
            'valid_days' => 15,
            'issue_mode' => 'shopping_category',
            'issue_shopping_categories' => ['Yellow'],
            'issue_send_whatsapp' => 0,
            'is_active' => 1,
        ])->assertRedirect(route('master.coupons.index'));

        $coupon = Coupon::where('code_prefix', 'YLW100')->firstOrFail();
        $this->assertSame(['Yellow'], $coupon->target_shopping_categories);
        $this->assertSame(1, CustomerCoupon::where('coupon_id', $coupon->id)->where('customer_id', $this->custA->id)->count());
        $this->assertSame(0, CustomerCoupon::where('coupon_id', $coupon->id)->where('customer_id', $this->custB->id)->count());

        // 3. Auto-trigger scheduler sends to Red band customer without duplicating
        SalesBill::create([
            'bill_number' => 'SC-RED-1',
            'bill_date' => now()->subDays(65),
            'customer_id' => $this->custA->id,
            'branch_id' => $this->branch->id,
            'user_id' => $this->owner->id,
            'total' => 1500,
            'status' => 'Posted',
        ]);
        // Latest bill is 38 days ago (Yellow), let's add a dedicated Red customer
        $custRed = \App\Models\Customer::create([
            'name' => 'Red Band Cust',
            'phone' => '9876500099',
            'mobile' => '9876500099',
            'branch_id' => $this->branch->id,
            'status' => true,
        ]);
        SalesBill::create([
            'bill_number' => 'SC-RED-ONLY',
            'bill_date' => now()->subDays(65),
            'customer_id' => $custRed->id,
            'branch_id' => $this->branch->id,
            'user_id' => $this->owner->id,
            'total' => 1500,
            'status' => 'Posted',
        ]);

        $redCoupon = Coupon::create([
            'name' => 'Red Winback Auto',
            'code_prefix' => 'REDBACK',
            'scope' => 'bill',
            'discount_type' => 'flat',
            'discount_value' => 200,
            'channel' => 'both',
            'trigger_type' => 'shopping_category',
            'target_shopping_categories' => ['Red'],
            'valid_days' => 20,
            'is_active' => true,
        ]);

        $this->artisan('coupons:send-refill-reminders')->assertExitCode(0);
        $this->artisan('coupons:send-refill-reminders')->assertExitCode(0);
        $this->assertSame(1, CustomerCoupon::where('coupon_id', $redCoupon->id)->where('customer_id', $custRed->id)->count());
        $this->assertSame(0, CustomerCoupon::where('coupon_id', $redCoupon->id)->where('customer_id', $this->custB->id)->count());
    }

    public function test_pos_terminal_renders_coupon_ui_and_redeems_coupon_without_double_discount(): void
    {
        $item = Item::create([
            'name' => 'POS Toy',
            'item_code' => 'POSTOY1',
            'cost_price' => 400,
            'sell_price' => 1000,
            'mrp' => 1000,
            'status' => true,
            'allow_negative_stock' => true,
            'allow_coupon' => true,
        ]);

        $coupon = Coupon::create([
            'name' => 'POS Flat 100',
            'code_prefix' => 'POS100',
            'scope' => 'bill',
            'discount_type' => 'flat',
            'discount_value' => 100,
            'min_bill_amount' => 500,
            'channel' => 'retail',
            'trigger_type' => 'manual',
            'valid_days' => 15,
            'is_active' => true,
        ]);

        $cc = app(CouponService::class)->issueToCustomer($coupon, $this->custA);

        $this->actingAs($this->owner)
            ->get(route('pos.terminal'))
            ->assertOk()
            ->assertSee('posCouponsBox', false)
            ->assertSee('posApplyCouponBtn', false)
            ->assertSee('posCouponDiscountRow', false);

        // Simulate POS JSON preview + bill submission (manual bill_discount = 50, coupon = 100 -> total bill_discount = 150, total = 850)
        $this->actingAs($this->owner)
            ->postJson(route('sales.sales-bills.preview-coupon'), [
                'customer_coupon_id' => $cc->id,
                'customer_id' => $this->custA->id,
                'branch_id' => $this->branch->id,
                'channel' => 'retail',
                'items' => [['item_id' => $item->id, 'qty' => 1, 'sell_price' => 1000, 'net_amount' => 1000]],
            ])
            ->assertOk()
            ->assertJsonPath('discount', 100);

        $cashTender = \App\Models\TenderType::create([
            'name' => 'Cash',
            'status' => true,
            'mode' => 'Cash',
            'branch_id' => $this->branch->id,
        ]);

        $res = $this->actingAs($this->owner)->postJson(route('sales.sales-bills.store'), [
            'posting_key' => (string) \Illuminate\Support\Str::uuid(),
            'bill_number' => 'POS-CP-01',
            'bill_date' => now()->format('Y-m-d H:i:s'),
            'customer_id' => $this->custA->id,
            'branch_id' => $this->branch->id,
            'invoice_type' => 'Retail Invoice',
            'delivery_type' => 'Pick Up',
            'sales_type' => 'Local',
            'payment_type' => 'Cash',
            'bill_discount' => 50,
            'customer_coupon_id' => $cc->id,
            'items' => [[
                'item_id' => $item->id,
                'qty' => 1,
                'sell_price' => 1000,
                'mrp' => 1000,
                'disc_percent' => 0,
                'disc_amount' => 0,
            ]],
            'payments' => [['tender_type_id' => $cashTender->id, 'amount' => 850]],
        ])->assertOk();

        $billId = $res->json('id');
        $bill = SalesBill::findOrFail($billId);
        $this->assertEquals(100.0, (float) $bill->coupon_discount);
        $this->assertEquals(150.0, (float) $bill->bill_discount);
        $this->assertEquals(850.0, (float) $bill->total);
        $this->assertSame('used', $cc->fresh()->status);
    }

    public function test_coupon_meta_template_selection_and_template_dispatch(): void
    {
        \Illuminate\Support\Facades\Http::fake([
            '*/api/whatsapp/message' => \Illuminate\Support\Facades\Http::response([
                'success' => true,
                'data' => ['status' => 'sent', 'mid' => 'wamid.test123'],
            ], 200),
        ]);

        \App\Models\WhatsAppSetting::create([
            'branch_id' => null,
            'api_url' => 'https://chatonclick.com',
            'app_key' => 'test-app-key',
            'auth_key' => 'test-auth-key',
            'template_lang' => 'en_US',
            'is_active' => true,
        ]);

        $this->actingAs($this->owner)->post(route('master.coupons.store'), [
            'name' => 'Master Meta Offer',
            'code_prefix' => 'META100',
            'scope' => 'bill',
            'discount_type' => 'flat',
            'discount_value' => 100,
            'min_bill_amount' => 1000,
            'channel' => 'both',
            'trigger_type' => 'manual',
            'valid_days' => 20,
            'whatsapp_template_name' => 'ipc_coupon_offer',
            'whatsapp_template' => 'Flat Rs 100 OFF on weekend treats!',
            'is_active' => 1,
        ])->assertRedirect(route('master.coupons.index'));

        $coupon = Coupon::where('code_prefix', 'META100')->firstOrFail();
        $this->assertSame('ipc_coupon_offer', $coupon->whatsapp_template_name);

        $cc = app(CouponService::class)->issueToCustomer($coupon, $this->custA);
        $res = app(CouponService::class)->sendCouponWhatsApp($cc);
        $this->assertTrue($res['success']);

        \Illuminate\Support\Facades\Http::assertSent(function ($request) {
            $body = $request->body();

            return str_contains($body, 'ipc_coupon_offer')
                && str_contains($body, 'Flat Rs 100 OFF on weekend treats!');
        });
    }
}
