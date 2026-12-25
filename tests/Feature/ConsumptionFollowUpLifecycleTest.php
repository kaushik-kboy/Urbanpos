<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\ConsumptionReminder;
use App\Models\ConsumptionReminderLog;
use App\Models\Customer;
use App\Models\CustomerPet;
use App\Models\Item;
use App\Models\ItemStock;
use App\Models\PetType;
use App\Models\PosSetting;
use App\Models\SalesBill;
use App\Models\SalesBillItem;
use App\Models\SalesReturn;
use App\Models\User;
use App\Models\WhatsAppSetting;
use App\Services\Consumption\ConsumptionReminderDispatcher;
use App\Services\Consumption\ConsumptionScheduleEngine;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ConsumptionFollowUpLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private Branch $branch;
    private PetType $dogType;
    private PetType $catType;
    private Customer $customer;
    private CustomerPet $rocky;
    private CustomerPet $coco;

    protected function setUp(): void
    {
        parent::setUp();
        User::factory()->create();
        $this->owner = User::factory()->create(['name' => 'Owner Test', 'email' => 'owner_lifecycle@example.test']);
        $this->owner->assignRole('Owner');

        $this->branch = Branch::create(['name' => 'Motera Branch', 'state' => 'Gujarat', 'status' => true]);
        $this->dogType = PetType::create(['name' => 'Dog', 'status' => true]);
        $this->catType = PetType::create(['name' => 'Cat', 'status' => true]);

        $this->customer = Customer::create([
            'name' => 'Priya Mehta',
            'mobile' => '9876543211',
            'branch_id' => $this->branch->id,
            'status' => true,
        ]);

        $this->rocky = CustomerPet::create([
            'customer_id' => $this->customer->id,
            'pet_type_id' => $this->dogType->id,
            'name' => 'Rocky',
        ]);

        $this->coco = CustomerPet::create([
            'customer_id' => $this->customer->id,
            'pet_type_id' => $this->catType->id,
            'name' => 'Coco',
        ]);

        WhatsAppSetting::create([
            'branch_id' => $this->branch->id,
            'api_url' => 'https://chatonclick.com',
            'app_key' => 'test_app_key',
            'auth_key' => 'test_auth_key',
            'is_active' => true,
            'auto_send_on_bill' => false,
        ]);
    }

    private function makeItem(array $attrs): Item
    {
        $item = Item::create(array_merge([
            'cost_price' => 400,
            'landing_cost' => 400,
            'sell_price' => 800,
            'mrp' => 900,
            'status' => true,
            'allow_negative_stock' => true,
        ], $attrs));

        ItemStock::create([
            'item_id' => $item->id,
            'branch_id' => $this->branch->id,
            'quantity' => 50,
        ]);

        return $item;
    }

    private function createBillWithItem(Item $item, float $qty, string $date, ?int $petId = null, ?int $overrideDays = null): SalesBill
    {
        $bill = SalesBill::create([
            'bill_number' => 'BILL-' . uniqid(),
            'bill_date' => Carbon::parse($date, 'Asia/Kolkata')->format('Y-m-d 12:00:00'),
            'customer_id' => $this->customer->id,
            'customer_pet_id' => $petId,
            'branch_id' => $this->branch->id,
            'user_id' => $this->owner->id,
            'invoice_type' => 'Retail Invoice',
            'delivery_type' => 'Take Away',
            'sales_type' => 'Local',
            'purchase_type' => 'Local',
            'payment_type' => 'Cash',
            'total_qty' => $qty,
            'total' => $item->sell_price * $qty,
        ]);

        SalesBillItem::create([
            'sales_bill_id' => $bill->id,
            'item_id' => $item->id,
            'qty' => $qty,
            'sell_price' => $item->sell_price,
            'mrp' => $item->mrp,
            'net_amount' => $item->sell_price * $qty,
        ]);

        $overrides = $overrideDays ? ['by_item' => [$item->id => $overrideDays]] : [];
        app(ConsumptionScheduleEngine::class)->syncForBill($bill, $overrides);

        return $bill;
    }

    public function test_level_1_historical_inter_purchase_gap_learns_11_day_cycle(): void
    {
        $food = $this->makeItem([
            'name' => 'Royal Canin Dog 3kg',
            'consumption_category' => ConsumptionReminder::CAT_FOOD,
            'pet_species' => 'Dog',
            'pack_weight_grams' => 3000,
            'default_cycle_days' => 14,
            'multiply_cycle_by_qty' => true,
        ]);

        // Historical purchases every 11 days
        $this->createBillWithItem($food, 1, now()->subDays(33)->toDateString());
        $this->createBillWithItem($food, 1, now()->subDays(22)->toDateString());
        $bill3 = $this->createBillWithItem($food, 1, now()->subDays(11)->toDateString());

        $bi3 = $bill3->items()->firstOrFail();
        $this->assertSame(11, $bi3->cycle_days);
        $this->assertSame('historical', $bi3->cycle_source);

        // Preview endpoint reflects 11d -> and qty 2 becomes 22d
        $res = $this->actingAs($this->owner)->postJson(route('sales.sales-bills.preview-consumption-cycles'), [
            'customer_id' => $this->customer->id,
            'items' => [
                ['item_id' => $food->id, 'qty' => 2],
            ],
        ]);

        $res->assertOk()
            ->assertJsonPath('cycles.0.base_days', 11)
            ->assertJsonPath('cycles.0.cycle_days', 22)
            ->assertJsonPath('cycles.0.source', 'historical');
    }

    public function test_sales_bill_store_with_staff_override_and_untagged_item_preserves_normal_billing(): void
    {
        $dogFood = $this->makeItem([
            'name' => 'Farmina Dog 3kg',
            'consumption_category' => ConsumptionReminder::CAT_FOOD,
            'pet_species' => 'Dog',
            'default_cycle_days' => 14,
        ]);
        $toy = $this->makeItem([
            'name' => 'Chew Rope Toy',
            'consumption_category' => null,
        ]);

        $cashTender = \App\Models\TenderType::create([
            'name' => 'Cash',
            'status' => true,
            'mode' => 'Cash',
            'branch_id' => $this->branch->id,
        ]);

        $resp = $this->actingAs($this->owner)->postJson(route('sales.sales-bills.store'), [
            'posting_key' => (string) \Illuminate\Support\Str::uuid(),
            'bill_date' => now('Asia/Kolkata')->format('Y-m-d H:i:s'),
            'customer_id' => $this->customer->id,
            'branch_id' => $this->branch->id,
            'invoice_type' => 'Retail Invoice',
            'delivery_type' => 'Take Away',
            'sales_type' => 'Local',
            'payment_type' => 'Cash',
            'payments' => [['tender_type_id' => $cashTender->id, 'amount' => 1600]],
            'items' => [
                ['item_id' => $dogFood->id, 'qty' => 1, 'sell_price' => 800, 'override_cycle_days' => 6],
                ['item_id' => $toy->id, 'qty' => 1, 'sell_price' => 800],
            ],
        ]);

        $resp->assertOk()->assertJson(['success' => true]);
        $bill = SalesBill::findOrFail($resp->json('id'));

        $foodLine = SalesBillItem::where('sales_bill_id', $bill->id)->where('item_id', $dogFood->id)->firstOrFail();
        $toyLine = SalesBillItem::where('sales_bill_id', $bill->id)->where('item_id', $toy->id)->firstOrFail();

        $this->assertSame(6, $foodLine->cycle_days);
        $this->assertSame('staff_override', $foodLine->cycle_source);
        $this->assertNull($toyLine->cycle_days);

        // Scheduled reminder is T-2 days => Day 4
        $rem = ConsumptionReminder::where('sales_bill_id', $bill->id)->firstOrFail();
        $this->assertSame(ConsumptionReminder::STAGE_FOOD_DUE, $rem->reminder_stage);
        $this->assertSame(now('Asia/Kolkata')->startOfDay()->addDays(4)->toDateString(), $rem->scheduled_for->toDateString());
        $this->assertSame($this->rocky->id, $rem->customer_pet_id);
    }

    public function test_medicine_lifecycle_schedules_day6_day9_preventive_and_supplement_checkpoints(): void
    {
        $antibiotic = $this->makeItem([
            'name' => 'Synulox Antibiotic',
            'consumption_category' => ConsumptionReminder::CAT_ACUTE_MEDICINE,
            'pet_species' => 'Dog',
            'default_cycle_days' => 9,
            'multiply_cycle_by_qty' => false,
        ]);
        $bravecto = $this->makeItem([
            'name' => 'Bravecto 90d Chew',
            'consumption_category' => ConsumptionReminder::CAT_PREVENTIVE_CARE,
            'pet_species' => 'Dog',
            'default_cycle_days' => 90,
        ]);
        $liverTonic = $this->makeItem([
            'name' => 'Liver Tonic 30d',
            'consumption_category' => ConsumptionReminder::CAT_SUPPLEMENT,
            'pet_species' => 'Dog',
            'default_cycle_days' => 30,
        ]);

        $today = '2026-12-01';
        $b1 = $this->createBillWithItem($antibiotic, 10, $today);
        $b2 = $this->createBillWithItem($bravecto, 1, $today);
        $b3 = $this->createBillWithItem($liverTonic, 1, $today);

        $medReminders = ConsumptionReminder::where('sales_bill_id', $b1->id)->orderBy('scheduled_for')->get();
        $this->assertCount(2, $medReminders);
        $this->assertSame(ConsumptionReminder::STAGE_ACUTE_HEALTH_CHECK, $medReminders[0]->reminder_stage);
        $this->assertSame('2026-12-07', $medReminders[0]->scheduled_for->toDateString()); // Day 6
        $this->assertSame(ConsumptionReminder::STAGE_ACUTE_VET_FOLLOWUP, $medReminders[1]->reminder_stage);
        $this->assertSame('2026-12-10', $medReminders[1]->scheduled_for->toDateString()); // Day 9

        $prevRem = ConsumptionReminder::where('sales_bill_id', $b2->id)->firstOrFail();
        $this->assertSame('2026-12-01', Carbon::parse($today)->toDateString());
        $this->assertSame(Carbon::parse($today)->addDays(85)->toDateString(), $prevRem->scheduled_for->toDateString());

        $supRem = ConsumptionReminder::where('sales_bill_id', $b3->id)->firstOrFail();
        $this->assertSame(Carbon::parse($today)->addDays(26)->toDateString(), $supRem->scheduled_for->toDateString());
    }

    public function test_early_repurchase_brand_switch_auto_cancels_same_species_food_without_touching_cat_food(): void
    {
        $royalDog = $this->makeItem([
            'name' => 'Royal Canin Dog 3kg',
            'consumption_category' => ConsumptionReminder::CAT_FOOD,
            'pet_species' => 'Dog',
            'default_cycle_days' => 14,
        ]);
        $farminaDog = $this->makeItem([
            'name' => 'Farmina Dog 3kg',
            'consumption_category' => ConsumptionReminder::CAT_FOOD,
            'pet_species' => 'Dog',
            'default_cycle_days' => 14,
        ]);
        $whiskasCat = $this->makeItem([
            'name' => 'Whiskas Cat 1.2kg',
            'consumption_category' => ConsumptionReminder::CAT_FOOD,
            'pet_species' => 'Cat',
            'default_cycle_days' => 7,
        ]);

        $day1BillDog = $this->createBillWithItem($royalDog, 1, '2026-12-01');
        $day1BillCat = $this->createBillWithItem($whiskasCat, 1, '2026-12-01');

        // Day 7: Customer returns early and buys DIFFERENT Dog Food brand (Farmina)
        $day7BillDog = $this->createBillWithItem($farminaDog, 1, '2026-12-08');

        $oldDogRem = ConsumptionReminder::where('sales_bill_id', $day1BillDog->id)->firstOrFail();
        $this->assertSame(ConsumptionReminder::STATUS_CANCELLED_EARLY, $oldDogRem->status);
        $this->assertSame($day7BillDog->id, $oldDogRem->cancelled_by_bill_id);

        // Cat reminder for Coco stays active!
        $catRem = ConsumptionReminder::where('sales_bill_id', $day1BillCat->id)->firstOrFail();
        $this->assertSame(ConsumptionReminder::STATUS_PENDING, $catRem->status);
        $this->assertSame($this->coco->id, $catRem->customer_pet_id);
    }

    public function test_sales_return_and_bill_delete_cancel_pending_reminders(): void
    {
        $food = $this->makeItem([
            'name' => 'Pedigree 3kg',
            'consumption_category' => ConsumptionReminder::CAT_FOOD,
            'pet_species' => 'Dog',
            'default_cycle_days' => 14,
        ]);

        $bill = $this->createBillWithItem($food, 1, '2026-12-01');
        $rem = ConsumptionReminder::where('sales_bill_id', $bill->id)->firstOrFail();
        $this->assertSame(ConsumptionReminder::STATUS_PENDING, $rem->status);

        $return = SalesReturn::create([
            'return_number' => 'SR-TEST-1',
            'return_date' => '2026-12-02',
            'customer_id' => $this->customer->id,
            'sales_bill_id' => $bill->id,
            'branch_id' => $this->branch->id,
            'total_qty' => 1,
            'total' => 800,
        ]);
        $return->items()->create([
            'sales_bill_id' => $bill->id,
            'item_id' => $food->id,
            'qty' => 1,
            'sell_price' => 800,
            'net_amount' => 800,
        ]);

        app(ConsumptionScheduleEngine::class)->cancelForSalesReturn($return);

        $this->assertSame(ConsumptionReminder::STATUS_CANCELLED_RETURNED, $rem->fresh()->status);

        // Bill destroy cancels pending reminders cleanly
        $bill2 = $this->createBillWithItem($food, 1, '2026-12-03');
        $rem2 = ConsumptionReminder::where('sales_bill_id', $bill2->id)->firstOrFail();
        app(ConsumptionScheduleEngine::class)->cancelForBill($bill2);
        $this->assertSame(ConsumptionReminder::STATUS_CANCELLED_BILL_DELETED, $rem2->fresh()->status);
    }

    public function test_scheduler_enforces_time_window_one_message_per_day_pet_name_and_conversion_attribution(): void
    {
        Http::fake([
            'https://chatonclick.com/api/whatsapp/message' => Http::response([
                'success' => true,
                'data' => ['status' => 'sent', 'mid' => 'wamid-123'],
            ], 200),
        ]);

        $med = $this->makeItem([
            'name' => 'Amox Antibiotic',
            'consumption_category' => ConsumptionReminder::CAT_ACUTE_MEDICINE,
            'pet_species' => 'Dog',
            'default_cycle_days' => 9,
            'multiply_cycle_by_qty' => false,
        ]);
        $food = $this->makeItem([
            'name' => 'Royal Canin 3kg',
            'consumption_category' => ConsumptionReminder::CAT_FOOD,
            'pet_species' => 'Dog',
            'default_cycle_days' => 8,
        ]);

        // Bill on 2026-12-01 -> Day 6 med check is 2026-12-07; Food (8 - 2) is also 2026-12-07!
        $this->createBillWithItem($med, 5, '2026-12-01', $this->rocky->id);
        $this->createBillWithItem($food, 1, '2026-12-01', $this->rocky->id);

        /** @var ConsumptionReminderDispatcher $dispatcher */
        $dispatcher = app(ConsumptionReminderDispatcher::class);

        PosSetting::set('consumption_reminders_mode', 'live');

        // 1. Strict Time Window Check: 09:00 AM IST -> Skipped!
        $earlyStats = $dispatcher->dispatchDue(Carbon::parse('2026-12-07 09:00:00', 'Asia/Kolkata'));
        $this->assertTrue($earlyStats['skipped_window']);
        Http::assertNothingSent();

        // 2. Strict Time Window Check: 07:00 PM IST -> Skipped!
        $lateStats = $dispatcher->dispatchDue(Carbon::parse('2026-12-07 19:00:00', 'Asia/Kolkata'));
        $this->assertTrue($lateStats['skipped_window']);
        Http::assertNothingSent();

        // 3. Valid Window 11:30 AM IST -> Consolidates Food + Med into ONE WhatsApp with Rocky's name!
        $liveStats = $dispatcher->dispatchDue(Carbon::parse('2026-12-07 11:30:00', 'Asia/Kolkata'));
        $this->assertFalse($liveStats['skipped_window']);
        $this->assertSame(1, $liveStats['sent']);
        $this->assertSame(1, $liveStats['consolidated']);
        Http::assertSentCount(1);

        $log = ConsumptionReminderLog::firstOrFail();
        $this->assertSame('Rocky', $log->pet_name);
        $this->assertStringContainsString('Rocky', $log->message_preview);
        $this->assertStringContainsString('Tabiyat kaisi hai', $log->message_preview);
        $this->assertStringContainsString('Royal Canin 3kg', $log->message_preview);

        // 4. Customer repurchases food on 2026-12-09 (within 7 days) -> attributes ₹800 conversion!
        $reorderBill = $this->createBillWithItem($food, 1, '2026-12-09', $this->rocky->id);
        $convertedFoodRem = ConsumptionReminder::where('item_id', $food->id)
            ->where('status', ConsumptionReminder::STATUS_CONSOLIDATED)
            ->firstOrFail();
        $this->assertSame($reorderBill->id, $convertedFoodRem->converted_sales_bill_id);
        $this->assertSame(800.0, (float) $convertedFoodRem->converted_amount);
    }

    public function test_cockpit_and_bulk_classify_routes_work_end_to_end(): void
    {
        $untagged = $this->makeItem(['name' => 'Pedigree Puppy 1.2kg']);
        $this->createBillWithItem(
            $this->makeItem(['name' => 'Painkiller Tab', 'consumption_category' => ConsumptionReminder::CAT_ACUTE_MEDICINE, 'default_cycle_days' => 9]),
            1,
            now()->subDays(6)->toDateString()
        );

        $this->actingAs($this->owner)->get(route('follow-up-cockpit.index', ['tab' => 'health']))->assertOk()->assertSee('Painkiller Tab');
        $this->actingAs($this->owner)->get(route('follow-up-cockpit.index', ['tab' => 'food']))->assertOk();
        $this->actingAs($this->owner)->get(route('follow-up-cockpit.index', ['tab' => 'conversions']))->assertOk();
        $this->actingAs($this->owner)->get(route('follow-up-cockpit.index', ['tab' => 'preview']))->assertOk();

        // Bulk auto-classify preview & save
        $this->actingAs($this->owner)->get(route('follow-up-cockpit.bulk-classify'))->assertOk()->assertSee('Pedigree Puppy 1.2kg');

        $this->actingAs($this->owner)->post(route('follow-up-cockpit.bulk-classify.save'), [
            'items' => [
                $untagged->id => [
                    'apply' => '1',
                    'consumption_category' => ConsumptionReminder::CAT_FOOD,
                    'pet_species' => 'Dog',
                    'pack_weight_grams' => 1200,
                    'default_cycle_days' => 7,
                    'multiply_cycle_by_qty' => 1,
                ],
            ],
        ])->assertRedirect();

        $this->assertSame(ConsumptionReminder::CAT_FOOD, $untagged->fresh()->consumption_category);
        $this->assertSame(7, $untagged->fresh()->default_cycle_days);

        // Log call on cockpit
        $rem = ConsumptionReminder::firstOrFail();
        $this->actingAs($this->owner)->post(route('follow-up-cockpit.log-call', $rem), [
            'call_outcome' => 'Pet Recovering Well',
            'call_notes' => 'Owner confirmed Rocky is eating normally',
        ])->assertRedirect();

        $this->assertSame(ConsumptionReminder::STATUS_CALLED, $rem->fresh()->status);
        $this->assertSame('Pet Recovering Well', $rem->fresh()->call_outcome);
    }
}
