<?php

namespace Tests\Feature;

use App\Jobs\SyncCustomerToFollowUpJob;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\InventoryObservation;
use App\Models\Item;
use App\Models\ItemStock;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\PurchaseReceiptNote;
use App\Models\StockTransfer;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Inventory\StockLedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class FourImprovementsFlowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        app()[\Spatie\Permission\PermissionRegistrar::class]->forgetCachedPermissions();
        Role::firstOrCreate(['name' => 'Owner', 'guard_name' => 'web']);

        foreach ([
            'smart-replenishment.view',
            'smart-replenishment.create',
            'stock-transfers.create',
            'stock-transfers.receive',
            'stock-transfers.cancel',
            'stock-verification.submit',
            'stock-verification.review',
            'customers.edit',
            'sales-bills.create',
        ] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']);
        }
    }

    public function test_smart_replenishment_transfer_requires_source_dispatch_confirmation_before_stock_deduction(): void
    {
        config(['replenishment.enabled' => true]);

        $satellite = Branch::create(['name' => 'Satellite', 'status' => true, 'state' => 'Gujarat']);
        $motera = Branch::create(['name' => 'Motera', 'status' => true, 'state' => 'Gujarat']);

        $item = Item::create([
            'name' => 'Royal Canin 1kg',
            'item_code' => 'RC001',
            'cost_price' => 400,
            'sell_price' => 550,
            'mrp' => 600,
            'status' => true,
        ]);

        app(StockLedgerService::class)->post(
            itemId: $item->id,
            branchId: $satellite->id,
            movementType: 'OPENING',
            qtyDelta: 20,
            unitCost: 400,
            referenceType: 'Opening',
            referenceId: 1,
            documentDate: now()->toDateString(),
        );

        $adminUser = User::factory()->create(['branch_id' => null]);
        $adminUser->assignRole('Owner');
        $adminUser->givePermissionTo(['smart-replenishment.create', 'stock-transfers.create', 'stock-transfers.receive']);

        $moteraUser = User::factory()->create(['branch_id' => $motera->id]);
        $moteraUser->givePermissionTo(['smart-replenishment.create', 'stock-transfers.receive']);

        $satelliteUser = User::factory()->create(['branch_id' => $satellite->id]);
        $satelliteUser->givePermissionTo(['stock-transfers.create']);

        // Step 1: Replenishment transfer request created from Satellite -> Motera
        $resp = $this->actingAs($adminUser)->postJson(route('inventory.replenishment.create-transfer'), [
            'from_branch_id' => $satellite->id,
            'to_branch_id' => $motera->id,
            'items' => [
                ['item_id' => $item->id, 'qty' => 5, 'requested_qty' => 5],
            ],
        ]);
        $resp->assertOk()->assertJsonPath('status', 'Requested');

        $transferId = $resp->json('transfer_id');
        $transfer = StockTransfer::findOrFail($transferId);
        $this->assertEquals('Requested', $transfer->status);
        $this->assertNull($transfer->dispatched_at);

        // Satellite stock must NOT be deducted yet
        $satStock = (float) ItemStock::where('item_id', $item->id)->where('branch_id', $satellite->id)->value('quantity');
        $this->assertEquals(20.0, $satStock);

        // Motera user cannot confirm dispatch on behalf of Satellite
        $this->actingAs($moteraUser)
            ->postJson(route('inventory.stock-transfers.dispatch', $transfer))
            ->assertStatus(403);

        // Step 2: Satellite user confirms dispatch -> stock deducted & status = Dispatched
        $this->actingAs($satelliteUser)
            ->postJson(route('inventory.stock-transfers.dispatch', $transfer))
            ->assertOk()
            ->assertJsonPath('status', 'Dispatched');

        $transfer->refresh();
        $this->assertEquals('Dispatched', $transfer->status);
        $this->assertEquals($satelliteUser->id, $transfer->dispatched_by);
        $satStockAfterDispatch = (float) ItemStock::where('item_id', $item->id)->where('branch_id', $satellite->id)->value('quantity');
        $this->assertEquals(15.0, $satStockAfterDispatch);

        // Step 3: Motera user receives transfer -> status = Received & Motera stock = 5
        $this->actingAs($moteraUser)
            ->post(route('inventory.stock-transfers.receive', $transfer), [
                'items' => [
                    ['id' => $transfer->items()->first()->id, 'received_qty' => 5],
                ],
            ])
            ->assertRedirect();

        $transfer->refresh();
        $this->assertEquals('Received', $transfer->status);
        $moteraStock = (float) ItemStock::where('item_id', $item->id)->where('branch_id', $motera->id)->value('quantity');
        $this->assertEquals(5.0, $moteraStock);
    }

    public function test_stock_verification_rejects_decimal_qty(): void
    {
        $branch = Branch::create(['name' => 'Main', 'status' => true]);
        $item = Item::create([
            'name' => 'Dog Chew',
            'item_code' => 'DC001',
            'cost_price' => 50,
            'sell_price' => 80,
            'mrp' => 100,
            'status' => true,
        ]);

        $user = User::factory()->create(['branch_id' => $branch->id]);
        $user->givePermissionTo(['stock-verification.submit', 'stock-verification.review']);
        Sanctum::actingAs($user);

        // Decimal physical_qty rejected
        $this->postJson('/api/v1/observations', [
            'client_uuid' => '11111111-1111-4111-8111-111111111111',
            'branch_id' => $branch->id,
            'item_id' => $item->id,
            'type' => 'stock_count',
            'physical_qty' => 12.5,
        ])->assertStatus(422)->assertJsonValidationErrors(['physical_qty']);

        $obs = InventoryObservation::create([
            'idempotency_key' => '22222222-2222-4222-8222-222222222222',
            'branch_id' => $branch->id,
            'item_id' => $item->id,
            'submitted_by' => $user->id,
            'type' => 'stock_count',
            'physical_qty' => 12,
            'system_qty_snapshot' => 10,
            'variance' => 2,
            'status' => 'pending',
        ]);

        // Decimal approved_qty rejected
        $this->postJson("/api/v1/observations/{$obs->id}/approve", [
            'approved_qty' => 12.75,
        ])->assertStatus(422)->assertJsonValidationErrors(['approved_qty']);

        // Integer approved_qty succeeds
        $this->postJson("/api/v1/observations/{$obs->id}/approve", [
            'approved_qty' => 12,
        ])->assertOk();
    }

    public function test_mobile_app_po_inward_creates_grn_posts_stock_and_updates_po_status(): void
    {
        $branch = Branch::create(['name' => 'Motera', 'status' => true]);
        $supplier = Supplier::create(['name' => 'Mars Petcare', 'status' => true]);
        $item = Item::create([
            'name' => 'Pedigree 3kg',
            'item_code' => 'PD003',
            'cost_price' => 500,
            'sell_price' => 650,
            'mrp' => 700,
            'status' => true,
        ]);

        $po = PurchaseOrder::create([
            'po_number' => 'PO-TEST-001',
            'po_date' => now()->toDateString(),
            'supplier_id' => $supplier->id,
            'branch_id' => $branch->id,
            'total_qty' => 10,
            'total' => 5000,
            'status' => 'Open',
        ]);
        $poItem = PurchaseOrderItem::create([
            'purchase_order_id' => $po->id,
            'item_id' => $item->id,
            'qty' => 10,
            'received_qty' => 0,
            'cost_price' => 500,
            'mrp' => 700,
            'total' => 5000,
        ]);

        $user = User::factory()->create(['branch_id' => $branch->id]);
        Sanctum::actingAs($user);

        // Partial inward (6 of 10)
        $this->postJson("/api/v1/purchase-orders/{$po->id}/inward", [
            'supplier_challan_no' => 'CH-101',
            'items' => [
                ['po_item_id' => $poItem->id, 'received_qty' => 6, 'batch_no' => 'B1'],
            ],
        ])->assertCreated()
            ->assertJsonPath('data.po_status', 'Open')
            ->assertJsonPath('data.total_accepted_qty', 6);

        $this->assertEquals(6.0, (float) $poItem->fresh()->received_qty);
        $this->assertEquals(6.0, (float) ItemStock::where('item_id', $item->id)->where('branch_id', $branch->id)->value('quantity'));
        $this->assertDatabaseHas('purchase_receipt_notes', ['purchase_order_id' => $po->id, 'supplier_challan_no' => 'CH-101']);

        // Remaining inward (4 of 10) -> PO closes
        $this->postJson("/api/v1/purchase-orders/{$po->id}/inward", [
            'items' => [
                ['po_item_id' => $poItem->id, 'received_qty' => 4],
            ],
        ])->assertCreated()
            ->assertJsonPath('data.po_status', 'Closed');

        $this->assertEquals('Closed', $po->fresh()->status);
        $this->assertEquals(10.0, (float) ItemStock::where('item_id', $item->id)->where('branch_id', $branch->id)->value('quantity'));
    }

    public function test_pos_customer_update_with_multiple_addresses_dispatches_followup_sync_job(): void
    {
        Bus::fake();
        config(['services.followup_sync.enabled' => true]);

        $owner = User::factory()->create();
        $owner->assignRole('Owner');

        $customer = Customer::create([
            'name' => 'Riya Shah',
            'mobile' => '9876501234',
            'status' => true,
            'sales_type' => 'Local',
            'payment_mode' => 'Cash Only',
            'customer_type' => 'RETAIL INVOICE',
        ]);

        $resp = $this->actingAs($owner)->postJson(route('sales.sales-bills.quick-customer-update', $customer), [
            'name' => 'Riya Shah Updated',
            'mobile' => '9876501234',
            'status' => 1,
            'addresses' => [
                ['address_type' => 'Home', 'address_line' => '101 Motera Road', 'postal_code' => '380005', 'is_primary' => 1],
                ['address_type' => 'Office', 'address_line' => '502 Satellite Plaza', 'postal_code' => '380015', 'is_primary' => 0],
            ],
        ]);

        $resp->assertOk()->assertJsonPath('success', true);
        $this->assertCount(2, $resp->json('customer.addresses'));
        $this->assertEquals('101 Motera Road', $customer->fresh()->address1);

        Bus::assertDispatched(SyncCustomerToFollowUpJob::class, function ($job) use ($customer) {
            return $job->customerId === $customer->id && $job->action === 'update';
        });

        // Deactivating customer dispatches delete action to FollowUp CRM
        $this->actingAs($owner)->postJson(route('sales.sales-bills.quick-customer-update', $customer), [
            'name' => 'Riya Shah Updated',
            'mobile' => '9876501234',
            'status' => 0,
        ])->assertOk();

        Bus::assertDispatched(SyncCustomerToFollowUpJob::class, function ($job) use ($customer) {
            return $job->customerId === $customer->id && $job->action === 'delete';
        });
    }

    public function test_stock_transfer_validation_error_preserves_available_qty_and_allows_resubmit(): void
    {
        $from = Branch::create(['name' => 'Motera', 'status' => true, 'state' => 'Gujarat']);
        $to = Branch::create(['name' => 'Satellite', 'status' => true, 'state' => 'Gujarat']);

        $item = Item::create([
            'name' => 'Purepet Biscuits milk 800GM',
            'item_code' => '7550',
            'cost_price' => 140.34,
            'sell_price' => 300,
            'mrp' => 300,
            'status' => true,
        ]);

        app(StockLedgerService::class)->post(
            itemId: $item->id,
            branchId: $from->id,
            movementType: 'OPENING',
            qtyDelta: 3,
            unitCost: 140.34,
            referenceType: 'Opening',
            referenceId: 1,
            documentDate: now()->toDateString(),
            batchNo: 'P7550-0895',
            mrp: 300,
            expDate: '2028-01-10',
        );

        $owner = User::factory()->create();
        $owner->assignRole('Owner');
        $owner->givePermissionTo(['stock-transfers.create']);

        // 1. Submit qty 4 when available is 3 -> redirects back with error
        $resp = $this->actingAs($owner)->from(route('inventory.stock-transfers.create'))
            ->post(route('inventory.stock-transfers.store'), [
                'from_branch_id' => $from->id,
                'to_branch_id' => $to->id,
                'transfer_date' => now()->format('d-m-Y'),
                'items' => [
                    [
                        'item_id' => $item->id,
                        'batch_no' => 'P7550-0895',
                        'exp_date' => '10-01-2028',
                        'qty' => 4,
                        'mrp' => 300,
                        'unit_cost' => 140.34,
                    ],
                ],
            ]);

        $resp->assertRedirect(route('inventory.stock-transfers.create'));
        $resp->assertSessionHasErrors('items');

        // 2. Render redirected create page -> Available qty MUST still be 3 (not 0) and input keeps name
        $html = $this->actingAs($owner)->get(route('inventory.stock-transfers.create'))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('name="items[0][available_qty]"', $html);
        $this->assertStringContainsString('value="3"', $html);

        // 3. Re-submit with qty 3 -> succeeds
        $this->actingAs($owner)->post(route('inventory.stock-transfers.store'), [
            'from_branch_id' => $from->id,
            'to_branch_id' => $to->id,
            'transfer_date' => now()->format('d-m-Y'),
            'items' => [
                [
                    'item_id' => $item->id,
                    'batch_no' => 'P7550-0895',
                    'exp_date' => '10-01-2028',
                    'available_qty' => 3,
                    'qty' => 3,
                    'mrp' => 300,
                    'unit_cost' => 140.34,
                ],
            ],
        ])->assertRedirect(route('inventory.stock-transfers.index'));

        $this->assertDatabaseHas('stock_transfers', [
            'from_branch_id' => $from->id,
            'to_branch_id' => $to->id,
            'total_qty' => 3,
        ]);
    }
}
