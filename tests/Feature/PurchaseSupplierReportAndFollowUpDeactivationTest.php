<?php

namespace Tests\Feature;

use App\Jobs\SyncCustomerToFollowUpJob;
use App\Models\Branch;
use App\Models\ConsumptionReminder;
use App\Models\Customer;
use App\Models\Item;
use App\Models\PurchaseInvoice;
use App\Models\SalesBill;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Tests\TestCase;

class PurchaseSupplierReportAndFollowUpDeactivationTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private Branch $branchA;
    private Branch $branchB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class]);
        User::factory()->create();
        $this->owner = User::factory()->create();
        $this->owner->assignRole('Owner');
        $this->actingAs($this->owner);

        $this->branchA = Branch::create(['name' => 'Branch A', 'state' => 'Gujarat', 'status' => true]);
        $this->branchB = Branch::create(['name' => 'Branch B', 'state' => 'Gujarat', 'status' => true]);
    }

    public function test_supplierwise_purchase_details_shows_supplier_inv_no_ascending_and_filters_by_branch(): void
    {
        $sup = Supplier::create(['name' => 'Mars Petcare', 'status' => true]);

        PurchaseInvoice::create([
            'invoice_number' => 'PI-DOC-002',
            'supplier_inv_no' => 'SUP-INV-200',
            'invoice_date' => '2026-11-02',
            'supplier_id' => $sup->id,
            'branch_id' => $this->branchA->id,
            'total_qty' => 5,
            'total' => 500,
            'status' => 'Completed',
        ]);

        PurchaseInvoice::create([
            'invoice_number' => 'PI-DOC-001',
            'supplier_inv_no' => 'SUP-INV-100',
            'invoice_date' => '2026-11-01',
            'supplier_id' => $sup->id,
            'branch_id' => $this->branchA->id,
            'total_qty' => 10,
            'total' => 1000,
            'status' => 'Completed',
        ]);

        PurchaseInvoice::create([
            'invoice_number' => 'PI-DOC-003',
            'supplier_inv_no' => 'SUP-INV-B1',
            'invoice_date' => '2026-11-01',
            'supplier_id' => $sup->id,
            'branch_id' => $this->branchB->id,
            'total_qty' => 3,
            'total' => 300,
            'status' => 'Completed',
        ]);

        // All branches, ascending order, Supplier Invoice No shown instead of Ref / Doc No
        $all = $this->get('/reports/view/supplierwise-purchase-details?from=01-11-2026&to=02-11-2026&branch_id=all&search=')
            ->assertOk();
        $all->assertSee('Supplier Invoice No');
        $all->assertDontSee('Ref / Doc No');
        $all->assertSeeInOrder(['SUP-INV-100', 'SUP-INV-200']);
        $all->assertDontSee('PI-DOC-001');

        // Branch filter: only Branch B
        $branchOnly = $this->get('/reports/view/supplierwise-purchase-details?from=01-11-2026&to=02-11-2026&branch_id=' . $this->branchB->id)
            ->assertOk();
        $branchOnly->assertSee('SUP-INV-B1');
        $branchOnly->assertDontSee('SUP-INV-100');
    }

    public function test_purchase_invoices_excel_export_downloads_xlsx_with_filters_and_all_data(): void
    {
        $sup = Supplier::create(['name' => 'Royal Canin India', 'status' => true]);
        PurchaseInvoice::create([
            'invoice_number' => 'PI-EXP-1',
            'supplier_inv_no' => 'RC-101',
            'invoice_date' => '2026-11-05',
            'supplier_id' => $sup->id,
            'branch_id' => $this->branchA->id,
            'total_qty' => 2,
            'total' => 2000,
            'status' => 'Completed',
        ]);

        $resp = $this->get(route('purchase.purchase-invoices.export', [
            'date_from' => '2026-11-01',
            'date_to' => '2026-11-30',
            'branch_id' => $this->branchA->id,
        ]));
        $resp->assertOk();
        $this->assertStringContainsString('.xlsx', (string) $resp->headers->get('content-disposition'));

        // Without filters -> all data export also succeeds
        $allResp = $this->get(route('purchase.purchase-invoices.export'));
        $allResp->assertOk();
    }

    public function test_deactivating_customer_cancels_followup_and_dispatches_delete_sync(): void
    {
        Bus::fake([SyncCustomerToFollowUpJob::class]);
        config(['services.followup_sync.enabled' => true]);

        $customer = Customer::create([
            'name' => 'Riya Patel',
            'mobile' => '9876543210',
            'customer_type' => 'Retail',
            'branch_id' => $this->branchA->id,
            'status' => true,
        ]);

        if (! class_exists(ConsumptionReminder::class)) {
            $this->put(route('master.customers.update', $customer), [
                'name' => $customer->name,
                'mobile' => $customer->mobile,
                'customer_type' => 'Retail',
                'branch_id' => $this->branchA->id,
                'status' => 0,
            ])->assertRedirect();
            Bus::assertDispatched(SyncCustomerToFollowUpJob::class, fn ($job) => $job->customerId === $customer->id && $job->action === 'delete');
            return;
        }

        $item = Item::create([
            'item_code' => '99001',
            'name' => 'Test Food',
            'cost_price' => 100,
            'landing_cost' => 100,
            'sell_price' => 150,
            'mrp' => 150,
            'status' => true,
        ]);

        $bill = SalesBill::create([
            'bill_number' => 'SI-FU-1',
            'bill_date' => now('Asia/Kolkata')->toDateString(),
            'customer_id' => $customer->id,
            'branch_id' => $this->branchA->id,
            'total_qty' => 1,
            'total_gst' => 0,
            'total' => 150,
            'status' => 'Completed',
        ]);

        $reminder = ConsumptionReminder::create([
            'customer_id' => $customer->id,
            'branch_id' => $this->branchA->id,
            'sales_bill_id' => $bill->id,
            'item_id' => $item->id,
            'consumption_category' => ConsumptionReminder::CAT_FOOD,
            'reminder_stage' => ConsumptionReminder::STAGE_FOOD_DUE,
            'cycle_days' => 30,
            'due_date' => now('Asia/Kolkata')->toDateString(),
            'scheduled_for' => now('Asia/Kolkata')->toDateString(),
            'status' => ConsumptionReminder::STATUS_PENDING,
        ]);

        $this->put(route('master.customers.update', $customer), [
            'name' => $customer->name,
            'mobile' => $customer->mobile,
            'customer_type' => 'Retail',
            'branch_id' => $this->branchA->id,
            'status' => 0,
        ])->assertRedirect();

        $this->assertSame(ConsumptionReminder::STATUS_DECLINED, $reminder->fresh()->status);

        Bus::assertDispatched(SyncCustomerToFollowUpJob::class, function ($job) use ($customer) {
            return $job->customerId === $customer->id && $job->action === 'delete';
        });

        $cockpit = $this->get(route('follow-up-cockpit.index', ['tab' => 'food']))->assertOk();
        $this->assertSame(0, $cockpit->viewData('foodDueCount'));
    }
}
