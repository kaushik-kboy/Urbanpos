<?php

namespace Tests\Feature\Api;

use App\Models\Branch;
use App\Models\InventoryObservation;
use App\Models\Item;
use App\Models\ItemStock;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseInvoiceItem;
use App\Models\StockLedger;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Inventory\BatchStockService;
use App\Services\Inventory\StockLedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ObservationExpiryAndBranchBatchesTest extends TestCase
{
    use RefreshDatabase;

    private Branch $motera;
    private Branch $satellite;
    private Item $item;
    private User $staff;
    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->motera = Branch::create(['name' => 'Motera', 'status' => true]);
        $this->satellite = Branch::create(['name' => 'Satellite', 'status' => true]);

        $this->item = Item::create([
            'name' => 'Royal Canin Adult 2kg',
            'item_code' => 'RC001',
            'cost_price' => 500,
            'sell_price' => 800,
            'mrp' => 900,
            'status' => true,
        ]);

        $this->staff = User::factory()->create(['branch_id' => $this->motera->id]);
        $this->staff->assignRole('Staff');

        $this->manager = User::factory()->create(['branch_id' => $this->motera->id]);
        $this->manager->assignRole('Manager');
    }

    public function test_expiry_check_approval_updates_batch_expiry_across_sources_without_changing_stock(): void
    {
        $oldExp = '2026-08-15';
        $newExp = '2027-11-30';

        $supplier = Supplier::create(['name' => 'Test Pet Supplier', 'status' => true]);

        $invoice = PurchaseInvoice::create([
            'invoice_number' => 'PI-TEST-001',
            'supplier_id' => $supplier->id,
            'branch_id' => $this->motera->id,
            'invoice_date' => now()->toDateString(),
            'subtotal' => 5000,
            'total_amount' => 5000,
        ]);

        PurchaseInvoiceItem::create([
            'purchase_invoice_id' => $invoice->id,
            'item_id' => $this->item->id,
            'batch_no' => 'XYZ',
            'exp_date' => $oldExp,
            'qty' => 50,
            'cost_price' => 500,
            'sell_price' => 800,
            'mrp' => 900,
            'total_amount' => 25000,
        ]);

        app(StockLedgerService::class)->post(
            itemId: $this->item->id,
            branchId: $this->motera->id,
            movementType: 'OPENING',
            qtyDelta: 50,
            unitCost: 500,
            referenceType: 'PurchaseInvoice',
            referenceId: $invoice->id,
            documentDate: now()->toDateString(),
            userId: $this->manager->id,
            expDate: $oldExp,
            batchNo: 'XYZ',
        );

        Sanctum::actingAs($this->staff, ['*']);
        $sub = $this->postJson('/api/v1/observations', [
            'type' => 'expiry_check',
            'item_id' => $this->item->id,
            'branch_id' => $this->motera->id,
            'batch_no' => 'XYZ',
            'exp_date_observed' => $newExp,
            'idempotency_key' => 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa',
        ])->assertStatus(201);

        $obsId = $sub->json('data.id');

        Sanctum::actingAs($this->manager, ['*']);
        $this->postJson("/api/v1/observations/{$obsId}/approve", [
            'remarks' => 'Updated expiry verified',
        ])->assertOk();

        // Stock quantity must remain untouched (50)
        $stock = ItemStock::where('item_id', $this->item->id)->where('branch_id', $this->motera->id)->first();
        $this->assertEquals(50.0, (float) $stock->quantity);

        // PurchaseInvoiceItem & StockLedger & BatchStockService must all show new expiry
        $this->assertSame($newExp, substr((string) PurchaseInvoiceItem::first()->exp_date, 0, 10));
        $this->assertSame($newExp, StockLedger::first()->exp_date->toDateString());

        $batches = app(BatchStockService::class)->getItemBatches($this->item->id, $this->motera->id);
        $this->assertSame($newExp, $batches->firstWhere('batch_no', 'XYZ')['exp_date']);
    }

    public function test_stock_and_expiry_approval_updates_both_qty_and_expiry_even_when_qty_matches(): void
    {
        $oldExp = '2026-09-01';
        $newExp = '2028-02-28';

        DB::table('closing_stocks')->insert([
            'branch_id' => $this->motera->id,
            'item_id' => $this->item->id,
            'item_code' => 'RC001',
            'item_name' => $this->item->name,
            'batch_no' => 'B100',
            'expiry_date' => $oldExp,
            'mrp' => 900,
            'net_cost' => 500,
            'closing_stock' => 25,
            'as_on_date' => now()->toDateString(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        ItemStock::create([
            'item_id' => $this->item->id,
            'branch_id' => $this->motera->id,
            'quantity' => 25,
            'cost_price' => 500,
        ]);

        Sanctum::actingAs($this->staff, ['*']);
        $sub = $this->postJson('/api/v1/observations', [
            'type' => 'stock_count',
            'item_id' => $this->item->id,
            'branch_id' => $this->motera->id,
            'batch_no' => 'B100',
            'physical_qty' => 25,
            'exp_date_observed' => $newExp,
            'idempotency_key' => 'bbbbbbbb-bbbb-bbbb-bbbb-bbbbbbbbbbbb',
        ])->assertStatus(201);

        $obsId = $sub->json('data.id');

        Sanctum::actingAs($this->manager, ['*']);
        $this->postJson("/api/v1/observations/{$obsId}/approve", [
            'approved_qty' => 25,
        ])->assertOk();

        $closingExp = DB::table('closing_stocks')->where('batch_no', 'B100')->value('expiry_date');
        $this->assertSame($newExp, substr((string) $closingExp, 0, 10));
    }

    public function test_staff_can_view_branch_wise_batches_with_quantities_in_quick_item_view(): void
    {
        app(StockLedgerService::class)->post(
            itemId: $this->item->id,
            branchId: $this->motera->id,
            movementType: 'OPENING',
            qtyDelta: 50,
            unitCost: 500,
            referenceType: null,
            referenceId: null,
            documentDate: now()->toDateString(),
            userId: $this->manager->id,
            expDate: '2027-06-30',
            batchNo: 'XYZ',
        );

        app(StockLedgerService::class)->post(
            itemId: $this->item->id,
            branchId: $this->satellite->id,
            movementType: 'OPENING',
            qtyDelta: 12,
            unitCost: 500,
            referenceType: null,
            referenceId: null,
            documentDate: now()->toDateString(),
            userId: $this->manager->id,
            expDate: '2027-12-31',
            batchNo: 'SAT-1',
        );

        Sanctum::actingAs($this->staff, ['*']);
        $res = $this->getJson("/api/v1/items/{$this->item->id}/batches-by-branch");
        $res->assertOk();

        $branches = $res->json('data');
        $this->assertGreaterThanOrEqual(2, count($branches));

        // Motera (staff's branch) comes first
        $this->assertSame('Motera', $branches[0]['branch_name']);
        $this->assertEquals(50.0, (float) $branches[0]['total_qty']);
        $this->assertSame('XYZ', $branches[0]['batches'][0]['batch_no']);
        $this->assertEquals(50.0, (float) $branches[0]['batches'][0]['remaining_qty']);

        // Satellite is also present
        $satellite = collect($branches)->firstWhere('branch_name', 'Satellite');
        $this->assertNotNull($satellite);
        $this->assertEquals(12.0, (float) $satellite['total_qty']);
        $this->assertSame('SAT-1', $satellite['batches'][0]['batch_no']);
        $this->assertEquals(12.0, (float) $satellite['batches'][0]['remaining_qty']);
    }

    public function test_unbatched_expiry_check_does_not_overwrite_distinct_named_batches(): void
    {
        DB::table('closing_stocks')->insert([
            [
                'branch_id' => $this->motera->id,
                'item_id' => $this->item->id,
                'item_code' => 'RC001',
                'item_name' => $this->item->name,
                'batch_no' => 'BATCH-A',
                'expiry_date' => '2026-08-01',
                'mrp' => 900,
                'net_cost' => 500,
                'closing_stock' => 10,
                'as_on_date' => now()->toDateString(),
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'branch_id' => $this->motera->id,
                'item_id' => $this->item->id,
                'item_code' => 'RC001',
                'item_name' => $this->item->name,
                'batch_no' => 'BATCH-B',
                'expiry_date' => '2027-09-01',
                'mrp' => 900,
                'net_cost' => 500,
                'closing_stock' => 15,
                'as_on_date' => now()->toDateString(),
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        Sanctum::actingAs($this->staff, ['*']);
        $sub = $this->postJson('/api/v1/observations', [
            'type' => 'expiry_check',
            'item_id' => $this->item->id,
            'branch_id' => $this->motera->id,
            'exp_date_observed' => '2028-01-01',
            'idempotency_key' => 'cccccccc-cccc-cccc-cccc-cccccccccccc',
        ])->assertStatus(201);

        Sanctum::actingAs($this->manager, ['*']);
        $this->postJson("/api/v1/observations/{$sub->json('data.id')}/approve", [])->assertOk();

        $expA = substr((string) DB::table('closing_stocks')->where('batch_no', 'BATCH-A')->value('expiry_date'), 0, 10);
        $expB = substr((string) DB::table('closing_stocks')->where('batch_no', 'BATCH-B')->value('expiry_date'), 0, 10);
        $this->assertSame('2026-08-01', $expA);
        $this->assertSame('2027-09-01', $expB);
    }
}
