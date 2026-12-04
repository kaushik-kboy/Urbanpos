<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Item;
use App\Models\ItemStock;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseInvoiceItem;
use App\Models\StockTransfer;
use App\Models\StockTransferItem;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BranchPriceIsolationAndBatchTransferTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Branch $branchMotera;
    private Branch $branchSatellite;
    private Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);

        $this->branchMotera = Branch::create([
            'name' => 'Motera Stadium',
            'code' => 'MOTERA',
            'status' => true,
        ]);

        $this->branchSatellite = Branch::create([
            'name' => 'Satellite Store',
            'code' => 'SAT',
            'status' => true,
        ]);

        $this->supplier = Supplier::create([
            'name' => 'Supplier A',
            'phone' => '9876543210',
            'status' => true,
        ]);

        $this->user = User::factory()->create([
            'email' => 'admin@urbanpos.com',
            'branch_id' => $this->branchMotera->id,
        ]);
        $this->user->assignRole('Owner');
    }

    public function test_branch_price_isolation_after_stock_transfer_and_subsequent_purchase(): void
    {
        $item = Item::create([
            'name' => 'Item A MultiBranch',
            'item_code' => 'ITEM-MB-001',
            'cost_price' => 10000,
            'landing_cost' => 10000,
            'sell_price' => 11000,
            'mrp' => 12000,
            'status' => true,
            'batch_expiry_details' => 'Not Required',
        ]);

        // 1. Initial purchase in Motera at cost 10,000, sell 11,000
        $pi1 = PurchaseInvoice::create([
            'invoice_number' => 'PI-MOT-001',
            'invoice_date' => now()->toDateString(),
            'branch_id' => $this->branchMotera->id,
            'supplier_id' => $this->supplier->id,
            'total_qty' => 10,
            'total_amount' => 100000,
            'final_amount' => 100000,
            'status' => 'Posted',
        ]);

        PurchaseInvoiceItem::create([
            'purchase_invoice_id' => $pi1->id,
            'item_id' => $item->id,
            'qty' => 10,
            'cost_price' => 10000,
            'effective_cost' => 10000,
            'sell_price' => 11000,
            'mrp' => 12000,
            'taxable_amount' => 100000,
            'total' => 100000,
        ]);

        ItemStock::updateOrCreate(
            ['item_id' => $item->id, 'branch_id' => $this->branchMotera->id],
            ['quantity' => 10, 'cost_price' => 10000, 'landing_cost' => 10000, 'sell_price' => 11000, 'mrp' => 12000]
        );

        // 2. Transfer out 5 qty to Satellite store at 10,000
        $transfer = StockTransfer::create([
            'transfer_number' => 'ST-001',
            'transfer_date' => now()->toDateString(),
            'from_branch_id' => $this->branchMotera->id,
            'to_branch_id' => $this->branchSatellite->id,
            'total_items' => 1,
            'total_qty' => 5,
            'status' => 'Dispatched',
        ]);

        $stItem = StockTransferItem::create([
            'stock_transfer_id' => $transfer->id,
            'item_id' => $item->id,
            'qty' => 5,
            'unit_cost' => 10000,
            'mrp' => 12000,
        ]);

        // Receive the transfer at Satellite
        $response = $this->actingAs($this->user)->post(route('inventory.stock-transfers.receive', $transfer), [
            'items' => [
                [
                    'id' => $stItem->id,
                    'received_qty' => 5,
                ],
            ],
            'remarks' => 'Received at Satellite',
        ]);
        $response->assertSessionHasNoErrors();

        // Verify Satellite ItemStock has 11,000 price
        $satStock = ItemStock::where('item_id', $item->id)->where('branch_id', $this->branchSatellite->id)->first();
        $this->assertNotNull($satStock);
        $this->assertEquals(11000, (float) $satStock->sell_price);

        // 3. Now Motera Stadium purchases the same item again from same supplier at cost 12,000, sell 13,500
        $responsePi = $this->actingAs($this->user)->post(route('purchase.purchase-invoices.store'), [
            'invoice_number' => 'PI-MOT-002',
            'supplier_inv_no' => 'SINV-002',
            'invoice_date' => now()->toDateString(),
            'branch_id' => $this->branchMotera->id,
            'supplier_id' => $this->supplier->id,
            'purchase_type' => 'Local',
            'c_form' => 'No Forms',
            'items' => [
                [
                    'item_id' => $item->id,
                    'qty' => 5,
                    'free_qty' => 0,
                    'cost_price' => 12000,
                    'sell_price' => 13500,
                    'mrp' => 15000,
                    'disc_percent' => 0,
                    'disc_amount' => 0,
                    'gst_percent' => 0,
                ],
            ],
            'total_qty' => 5,
            'total_amount' => 60000,
            'final_amount' => 60000,
            'supplier_inv_amount' => 60000,
        ]);
        $responsePi->assertSessionHasNoErrors();

        // 4. Verify Motera item stock is now 13,500
        $motStock = ItemStock::where('item_id', $item->id)->where('branch_id', $this->branchMotera->id)->first();
        $this->assertEquals(13500, (float) $motStock->sell_price);

        // 5. CRITICAL: Verify Satellite store item price is STILL 11,000!
        $satStockAfter = ItemStock::where('item_id', $item->id)->where('branch_id', $this->branchSatellite->id)->first();
        $this->assertEquals(11000, (float) $satStockAfter->sell_price);

        // 6. Verify lookup-item endpoint for Satellite branch returns 11,000
        $lookupSat = $this->actingAs($this->user)->getJson(
            route('sales.sales-bills.lookup-item', ['item_id' => $item->id, 'branch_id' => $this->branchSatellite->id])
        );
        $lookupSat->assertOk();
        $this->assertEquals(11000, (float) $lookupSat->json('item.sell_price'));

        // 7. Verify item-list endpoint for Satellite branch returns 11,000
        $itemListSat = $this->actingAs($this->user)->getJson(
            route('sales.sales-bills.item-list', ['search' => 'Item A MultiBranch', 'branch_id' => $this->branchSatellite->id])
        );
        $itemListSat->assertOk();
        $items = $itemListSat->json('items');
        $this->assertNotEmpty($items);
        $this->assertEquals(11000, (float) $items[0]['sell_price']);

        // 8. Verify lookup-item endpoint for Motera branch returns 13,500
        $lookupMot = $this->actingAs($this->user)->getJson(
            route('sales.sales-bills.lookup-item', ['item_id' => $item->id, 'branch_id' => $this->branchMotera->id])
        );
        $lookupMot->assertOk();
        $this->assertEquals(13500, (float) $lookupMot->json('item.sell_price'));
    }

    public function test_sales_return_at_higher_mrp_and_subsequent_lower_mrp_transfer_keep_prices_isolated(): void
    {
        $item = Item::create([
            'name' => 'Orijen Original Adult Dog Food 2KG',
            'item_code' => '1752',
            'cost_price' => 2009.65,
            'landing_cost' => 2009.65,
            'sell_price' => 3599,
            'mrp' => 3599,
            'status' => true,
            'batch_expiry_details' => 'Mandatory',
        ]);

        // Motera has batch O1752-1231 at 3399 MRP
        $piMot = PurchaseInvoice::create([
            'invoice_number' => 'PI-MOT-1752',
            'invoice_date' => now()->subDays(10)->toDateString(),
            'branch_id' => $this->branchMotera->id,
            'supplier_id' => $this->supplier->id,
            'total_qty' => 5,
            'total_amount' => 10048.25,
            'final_amount' => 10048.25,
            'status' => 'Posted',
        ]);
        PurchaseInvoiceItem::create([
            'purchase_invoice_id' => $piMot->id,
            'item_id' => $item->id,
            'batch_no' => 'O1752-1231',
            'exp_date' => '2027-08-07',
            'qty' => 5,
            'cost_price' => 2009.65,
            'effective_cost' => 2009.65,
            'sell_price' => 3399,
            'mrp' => 3399,
            'taxable_amount' => 10048.25,
            'total' => 10048.25,
        ]);
        ItemStock::updateOrCreate(
            ['item_id' => $item->id, 'branch_id' => $this->branchMotera->id],
            ['quantity' => 5, 'cost_price' => 2009.65, 'landing_cost' => 2009.65, 'sell_price' => 3399, 'mrp' => 3399]
        );

        // Satellite receives 2 qty at 3599, sells them, and takes Sales Return at 3599
        $customer = \App\Models\Customer::create([
            'name' => 'Just Dogs',
            'phone' => '9876543211',
            'mobile' => '9876543211',
            'branch_id' => $this->branchSatellite->id,
            'sales_type' => 'Local',
            'status' => true,
        ]);
        $t1 = StockTransfer::create([
            'transfer_number' => 'ST-320',
            'transfer_date' => now()->subDays(4)->toDateString(),
            'from_branch_id' => $this->branchMotera->id,
            'to_branch_id' => $this->branchSatellite->id,
            'total_items' => 1,
            'total_qty' => 2,
            'status' => 'Dispatched',
        ]);
        $t1Line = StockTransferItem::create([
            'stock_transfer_id' => $t1->id,
            'item_id' => $item->id,
            'batch_no' => 'O1752-1231',
            'exp_date' => '2027-08-07',
            'qty' => 2,
            'unit_cost' => 2009.65,
            'sell_price' => 3599,
            'mrp' => 3599,
        ]);
        $this->actingAs($this->user)->post(route('inventory.stock-transfers.receive', $t1), [
            'items' => [['id' => $t1Line->id, 'received_qty' => 2]],
        ])->assertSessionHasNoErrors();

        $bill = \App\Models\SalesBill::create([
            'bill_number' => 'SI-27949',
            'bill_date' => now()->subDays(4),
            'customer_id' => $customer->id,
            'branch_id' => $this->branchSatellite->id,
            'user_id' => $this->user->id,
            'sales_type' => 'Local',
            'total' => 5758,
            'status' => 'Posted',
        ]);
        $billLine = \App\Models\SalesBillItem::create([
            'sales_bill_id' => $bill->id,
            'item_id' => $item->id,
            'batch_no' => 'O1752-1231',
            'exp_date' => '2027-08-07',
            'qty' => 2,
            'sell_price' => 3599,
            'cost_at_sale' => 2009.65,
            'mrp' => 3599,
            'gst_percent' => 18,
            'net_amount' => 5758.40,
        ]);
        app(\App\Services\Inventory\StockLedgerService::class)->post(
            itemId: $item->id,
            branchId: $this->branchSatellite->id,
            movementType: 'SALE',
            qtyDelta: -2,
            unitCost: 2009.65,
            referenceType: \App\Models\SalesBill::class,
            referenceId: $bill->id,
            documentDate: now()->subDays(4)->toDateString(),
            expDate: '2027-08-07',
            batchNo: 'O1752-1231',
            mrp: 3599,
        );

        // Sales Return restores 2 pcs at 3599
        $this->actingAs($this->user)->post(route('sales.sales-returns.store'), [
            'return_date' => now()->toDateString(),
            'customer_id' => $customer->id,
            'branch_id' => $this->branchSatellite->id,
            'sales_bill_id' => $bill->id,
            'return_mode' => 'Credit Note',
            'sales_type' => 'Local',
            'items' => [[
                'item_id' => $item->id,
                'sales_bill_id' => $bill->id,
                'sales_bill_item_id' => $billLine->id,
                'batch_no' => 'O1752-1231',
                'exp_date' => '2027-08-07',
                'qty' => 2,
                'sell_price' => 3599,
                'mrp' => 3599,
                'disc_percent' => 20,
                'disc_amount' => 1439.60,
                'gst_percent' => 18,
            ]],
        ])->assertSessionHasNoErrors();

        // Subsequent transfer of 1 pc at 3399 from Motera to Satellite
        $t2 = StockTransfer::create([
            'transfer_number' => 'ST-366',
            'transfer_date' => now()->toDateString(),
            'from_branch_id' => $this->branchMotera->id,
            'to_branch_id' => $this->branchSatellite->id,
            'total_items' => 1,
            'total_qty' => 1,
            'status' => 'Dispatched',
        ]);
        $t2Line = StockTransferItem::create([
            'stock_transfer_id' => $t2->id,
            'item_id' => $item->id,
            'batch_no' => 'O1752-1231',
            'exp_date' => '2027-08-07',
            'qty' => 1,
            'unit_cost' => 2009.65,
            'sell_price' => 3399,
            'mrp' => 3399,
        ]);
        $this->actingAs($this->user)->post(route('inventory.stock-transfers.receive', $t2), [
            'items' => [['id' => $t2Line->id, 'received_qty' => 1]],
        ])->assertSessionHasNoErrors();

        // Satellite ItemStock price stays 3599 (not clobbered to 3399), AND both MRP batches remain separate (2 @ 3599, 1 @ 3399)
        $satStock = ItemStock::where('item_id', $item->id)->where('branch_id', $this->branchSatellite->id)->firstOrFail();
        $this->assertEquals(3.0, (float) $satStock->quantity);
        $this->assertEquals(3599.0, (float) $satStock->sell_price);
        $this->assertEquals(3599.0, (float) $satStock->mrp);

        $batches = app(\App\Services\Inventory\BatchStockService::class)->getItemBatches($item->id, $this->branchSatellite->id);
        $batch3599 = $batches->firstWhere('mrp', 3599.0);
        $batch3399 = $batches->firstWhere('mrp', 3399.0);
        $this->assertNotNull($batch3599);
        $this->assertNotNull($batch3399);
        $this->assertEquals(2.0, (float) $batch3599['remaining_qty']);
        $this->assertEquals(1.0, (float) $batch3399['remaining_qty']);
    }

    public function test_stock_transfer_dispatch_resolves_single_source_mrp_when_omitted_without_leaking_global_item_mrp(): void
    {
        \Spatie\Permission\Models\Role::firstOrCreate(['name' => 'Owner', 'guard_name' => 'web']);
        $src = \App\Models\Branch::create(['name' => 'Safeguard Src', 'code' => 'SG1', 'state' => 'Gujarat']);
        $dst = \App\Models\Branch::create(['name' => 'Safeguard Dst', 'code' => 'SG2', 'state' => 'Gujarat']);
        $owner = \App\Models\User::factory()->create(['branch_id' => $src->id]);
        $owner->assignRole('Owner');

        $item = \App\Models\Item::create([
            'name' => 'Safeguard Transfer Item',
            'item_code' => 'SG-1781',
            'cost_price' => 1100.00,
            'sell_price' => 1800.00,
            'mrp' => 1900.00, // global item MRP differs from source batch MRP
            'status' => true,
        ]);

        app(\App\Services\Inventory\StockLedgerService::class)->post(
            itemId: $item->id,
            branchId: $src->id,
            movementType: 'OPENING',
            qtyDelta: 5,
            unitCost: 1100.00,
            referenceType: null,
            referenceId: null,
            documentDate: now()->toDateString(),
            batchNo: 'B-1781',
            mrp: 1781.25,
        );

        $this->actingAs($owner)->post(route('inventory.stock-transfers.store'), [
            'transfer_date' => now()->toDateString(),
            'from_branch_id' => $src->id,
            'to_branch_id' => $dst->id,
            'items' => [
                [
                    'item_id' => $item->id,
                    'batch_no' => 'B-1781',
                    'qty' => 2,
                    // 'mrp' intentionally omitted
                ],
            ],
        ])->assertRedirect(route('inventory.stock-transfers.index'));

        $transfer = \App\Models\StockTransfer::latest('id')->firstOrFail();
        $line = $transfer->items()->firstOrFail();
        $this->assertEquals(1781.25, (float) $line->mrp);

        $outLedger = \App\Models\StockLedger::where('reference_type', \App\Models\StockTransfer::class)
            ->where('reference_id', $transfer->id)
            ->where('movement_type', 'TRANSFER_OUT')
            ->firstOrFail();
        $this->assertEquals(1781.25, (float) $outLedger->mrp);

        $this->actingAs($owner)->post(route('inventory.stock-transfers.receive', $transfer), [
            'items' => [
                ['id' => $line->id, 'received_qty' => 2],
            ],
        ])->assertRedirect();

        $inLedger = \App\Models\StockLedger::where('reference_type', \App\Models\StockTransfer::class)
            ->where('reference_id', $transfer->id)
            ->where('movement_type', 'TRANSFER_IN')
            ->firstOrFail();
        $this->assertEquals(1781.25, (float) $inLedger->mrp);

        $this->artisan('inventory:audit-batch-mrp', ['--strict' => true, '--branch_id' => $src->id])
            ->assertExitCode(0);
    }

    public function test_sales_return_preserves_sales_bill_item_id_batch_no_and_mrp_into_stock_ledger(): void
    {
        \Spatie\Permission\Models\Role::firstOrCreate(['name' => 'Owner', 'guard_name' => 'web']);
        $branch = \App\Models\Branch::create(['name' => 'Return Safeguard Branch', 'code' => 'RSB', 'state' => 'Gujarat']);
        $owner = \App\Models\User::factory()->create(['branch_id' => $branch->id]);
        $owner->assignRole('Owner');
        $customer = \App\Models\Customer::create([
            'name' => 'Safeguard Customer',
            'mobile' => '9898989898',
            'sales_type' => 'Local',
            'status' => true,
        ]);

        $item = \App\Models\Item::create([
            'name' => 'Safeguard Return Item',
            'item_code' => 'SR-3599',
            'cost_price' => 2400.00,
            'sell_price' => 3399.00,
            'mrp' => 3399.00, // global item MRP differs from billed batch MRP
            'status' => true,
        ]);

        $ledger = app(\App\Services\Inventory\StockLedgerService::class);
        $ledger->post(
            itemId: $item->id,
            branchId: $branch->id,
            movementType: 'OPENING',
            qtyDelta: 5,
            unitCost: 2400.00,
            referenceType: null,
            referenceId: null,
            documentDate: now()->toDateString(),
            batchNo: 'BATCH-3599',
            mrp: 3599.00,
        );

        $bill = \App\Models\SalesBill::create([
            'bill_number' => 'SB-SAFE-01',
            'bill_date' => now()->toDateString(),
            'customer_id' => $customer->id,
            'branch_id' => $branch->id,
            'user_id' => $owner->id,
            'sales_type' => 'Local',
            'status' => 'Paid',
            'total_qty' => 2,
            'total' => 6800.00,
        ]);

        $billItem = \App\Models\SalesBillItem::create([
            'sales_bill_id' => $bill->id,
            'item_id' => $item->id,
            'batch_no' => 'BATCH-3599',
            'qty' => 2,
            'sell_price' => 3400.00,
            'mrp' => 3599.00,
            'net_amount' => 6800.00,
        ]);

        $ledger->post(
            itemId: $item->id,
            branchId: $branch->id,
            movementType: 'SALE',
            qtyDelta: -2,
            unitCost: 2400.00,
            referenceType: \App\Models\SalesBill::class,
            referenceId: $bill->id,
            documentDate: now()->toDateString(),
            batchNo: 'BATCH-3599',
            mrp: 3599.00,
        );

        $billItemsRes = $this->actingAs($owner)
            ->getJson(route('sales.sales-returns.bill-items', $bill))
            ->assertOk();

        $this->assertEquals($billItem->id, $billItemsRes->json('items.0.sales_bill_item_id'));
        $this->assertEquals('BATCH-3599', $billItemsRes->json('items.0.batch_no'));
        $this->assertEquals(3599.0, (float) $billItemsRes->json('items.0.mrp'));

        $this->actingAs($owner)->postJson(route('sales.sales-returns.store'), [
            'posting_key' => (string) \Illuminate\Support\Str::uuid(),
            'return_date' => now()->toDateString(),
            'customer_id' => $customer->id,
            'branch_id' => $branch->id,
            'sales_bill_id' => $bill->id,
            'return_mode' => 'Cash',
            'sales_type' => 'Local',
            'items' => [
                [
                    'item_id' => $item->id,
                    'sales_bill_id' => $bill->id,
                    'sales_bill_item_id' => $billItem->id,
                    'batch_no' => 'BATCH-3599',
                    'qty' => 1,
                    'sell_price' => 3400.00,
                    'mrp' => 0, // force fallback from exact SalesBillItem
                    'gst_percent' => 0,
                ],
            ],
        ])->assertRedirect();

        $return = \App\Models\SalesReturn::latest('id')->firstOrFail();
        $returnLine = $return->items()->firstOrFail();
        $this->assertEquals($billItem->id, (int) $returnLine->sales_bill_item_id);
        $this->assertEquals('BATCH-3599', $returnLine->batch_no);
        $this->assertEquals(3599.00, (float) $returnLine->mrp);

        $returnLedger = \App\Models\StockLedger::where('reference_type', \App\Models\SalesReturn::class)
            ->where('reference_id', $return->id)
            ->where('movement_type', 'SALE_RETURN')
            ->firstOrFail();
        $this->assertEquals('BATCH-3599', $returnLedger->batch_no);
        $this->assertEquals(3599.00, (float) $returnLedger->mrp);

        $this->artisan('inventory:audit-batch-mrp', ['--strict' => true, '--branch_id' => $branch->id])
            ->assertExitCode(0);
    }

    public function test_audit_batch_mrp_command_is_readonly_passes_clean_and_flags_mismatches_in_strict_mode(): void
    {
        \Spatie\Permission\Models\Role::firstOrCreate(['name' => 'Owner', 'guard_name' => 'web']);
        $src = \App\Models\Branch::create(['name' => 'Audit Src', 'code' => 'AU1', 'state' => 'Gujarat']);
        $dst = \App\Models\Branch::create(['name' => 'Audit Dst', 'code' => 'AU2', 'state' => 'Gujarat']);
        $owner = \App\Models\User::factory()->create(['branch_id' => $src->id]);
        $owner->assignRole('Owner');

        $item = \App\Models\Item::create([
            'name' => 'Audit Safeguard Item',
            'item_code' => 'AUD-01',
            'cost_price' => 1000.00,
            'sell_price' => 1800.00,
            'mrp' => 1900.00,
            'status' => true,
        ]);

        app(\App\Services\Inventory\StockLedgerService::class)->post(
            itemId: $item->id,
            branchId: $src->id,
            movementType: 'OPENING',
            qtyDelta: 4,
            unitCost: 1000.00,
            referenceType: null,
            referenceId: null,
            documentDate: now()->toDateString(),
            batchNo: 'B-AUD',
            mrp: 1900.00,
        );

        $this->actingAs($owner)->post(route('inventory.stock-transfers.store'), [
            'transfer_date' => now()->toDateString(),
            'from_branch_id' => $src->id,
            'to_branch_id' => $dst->id,
            'items' => [
                ['item_id' => $item->id, 'batch_no' => 'B-AUD', 'qty' => 2, 'mrp' => 1900.00],
            ],
        ])->assertRedirect();

        $transfer = \App\Models\StockTransfer::latest('id')->firstOrFail();
        $line = $transfer->items()->firstOrFail();

        // Clean check passes
        $this->artisan('inventory:audit-batch-mrp', ['--strict' => true, '--branch_id' => $src->id])
            ->assertExitCode(0);

        // Simulate legacy pre-fix MRP drift between StockTransferItem and StockLedger
        $line->update(['mrp' => 1781.25]);

        // Without --strict, command exits 0 and prints warning (does not mutate DB)
        $this->artisan('inventory:audit-batch-mrp', ['--branch_id' => $src->id])
            ->assertExitCode(0);

        // With --strict, command flags mismatch with exit code 1
        $this->artisan('inventory:audit-batch-mrp', ['--strict' => true, '--branch_id' => $src->id])
            ->assertExitCode(1);

        // Confirm read-only: persisted values remain untouched
        $this->assertEquals(1781.25, (float) $line->fresh()->mrp);
        $outLedger = \App\Models\StockLedger::where('reference_type', \App\Models\StockTransfer::class)
            ->where('reference_id', $transfer->id)
            ->where('movement_type', 'TRANSFER_OUT')
            ->firstOrFail();
        $this->assertEquals(1900.00, (float) $outLedger->mrp);
    }

    public function test_confirm_dispatch_resolves_legacy_na_batch_and_replenishment_bulk_avoids_na_placeholder(): void
    {
        \Spatie\Permission\Models\Role::firstOrCreate(['name' => 'Owner', 'guard_name' => 'web']);
        $motera = \App\Models\Branch::create(['name' => 'Motera Saf', 'code' => 'MSF', 'state' => 'Gujarat']);
        $satellite = \App\Models\Branch::create(['name' => 'Satellite Saf', 'code' => 'SSF', 'state' => 'Gujarat']);
        $owner = \App\Models\User::factory()->create(['branch_id' => $motera->id]);
        $owner->assignRole('Owner');

        $item = \App\Models\Item::create([
            'name' => 'Royal Canin Pouch 85g',
            'item_code' => 'RC-819',
            'cost_price' => 72.65,
            'sell_price' => 120.00,
            'mrp' => 120.00,
            'status' => true,
        ]);

        $ledger = app(\App\Services\Inventory\StockLedgerService::class);
        $ledger->post(
            itemId: $item->id,
            branchId: $motera->id,
            movementType: 'OPENING',
            qtyDelta: 2,
            unitCost: 72.65,
            referenceType: null,
            referenceId: null,
            documentDate: now()->toDateString(),
            batchNo: 'R819-2418',
            expDate: now()->addMonths(8)->toDateString(),
            mrp: 120.00,
        );
        $ledger->post(
            itemId: $item->id,
            branchId: $motera->id,
            movementType: 'OPENING',
            qtyDelta: 2,
            unitCost: 72.65,
            referenceType: null,
            referenceId: null,
            documentDate: now()->toDateString(),
            batchNo: 'R819-9961',
            expDate: now()->addMonths(12)->toDateString(),
            mrp: 120.00,
        );

        // Simulate legacy Requested transfer saved with 'NA' placeholder batch
        $legacyTransfer = \App\Models\StockTransfer::create([
            'transfer_number' => 'ST-NA-001',
            'transfer_date' => now()->toDateString(),
            'from_branch_id' => $motera->id,
            'to_branch_id' => $satellite->id,
            'status' => 'Requested',
            'total_qty' => 4,
            'total_value' => 290.60,
            'created_by' => $owner->id,
        ]);
        $legacyTransfer->items()->create([
            'item_id' => $item->id,
            'batch_no' => 'NA',
            'qty' => 4,
            'requested_qty' => 4,
            'unit_cost' => 72.65,
            'sell_price' => 120.00,
            'mrp' => 120.00,
            'received_qty' => 0,
        ]);

        $this->actingAs($owner)
            ->post(route('inventory.stock-transfers.dispatch', $legacyTransfer))
            ->assertRedirect();

        $legacyTransfer->refresh()->load('items');
        $this->assertSame('Dispatched', $legacyTransfer->status);
        $this->assertCount(2, $legacyTransfer->items);
        $this->assertEqualsCanonicalizing(['R819-2418', 'R819-9961'], $legacyTransfer->items->pluck('batch_no')->all());
        $this->assertEquals(0.0, (float) \App\Models\ItemStock::where('item_id', $item->id)->where('branch_id', $motera->id)->value('quantity'));
        $this->artisan('inventory:audit-batch-mrp', ['--strict' => true, '--branch_id' => $motera->id])->assertExitCode(0);

        // New bulk replenishment transfers must never store placeholder 'NA' when batches exist
        $ledger->post(
            itemId: $item->id,
            branchId: $motera->id,
            movementType: 'OPENING',
            qtyDelta: 3,
            unitCost: 72.65,
            referenceType: null,
            referenceId: null,
            documentDate: now()->toDateString(),
            batchNo: 'R819-NEW',
            expDate: now()->addMonths(15)->toDateString(),
            mrp: 120.00,
        );

        config(['replenishment.enabled' => true]);
        $this->actingAs($owner)->postJson(route('inventory.replenishment.bulk-create-transfer'), [
            'to_branch_id' => $satellite->id,
            'transfers' => [
                [
                    'from_branch_id' => $motera->id,
                    'items' => [
                        ['item_id' => $item->id, 'qty' => 2],
                    ],
                ],
            ],
        ])->assertOk()->assertJson(['success' => true]);

        $bulkTransfer = \App\Models\StockTransfer::latest('id')->firstOrFail();
        $bulkLine = $bulkTransfer->items()->firstOrFail();
        $this->assertSame('R819-NEW', $bulkLine->batch_no);
        $this->assertNotSame('NA', $bulkLine->batch_no);

        // And when source stock is short, show.blade.php displays the ValidationException error visibly
        $shortTransfer = \App\Models\StockTransfer::create([
            'transfer_number' => 'ST-SHORT-001',
            'transfer_date' => now()->toDateString(),
            'from_branch_id' => $motera->id,
            'to_branch_id' => $satellite->id,
            'status' => 'Requested',
            'total_qty' => 10,
            'total_value' => 726.50,
            'created_by' => $owner->id,
        ]);
        $shortTransfer->items()->create([
            'item_id' => $item->id,
            'batch_no' => 'NA',
            'qty' => 10,
            'requested_qty' => 10,
            'unit_cost' => 72.65,
            'sell_price' => 120.00,
            'mrp' => 120.00,
            'received_qty' => 0,
        ]);

        $this->actingAs($owner)
            ->followingRedirects()
            ->from(route('inventory.stock-transfers.show', $shortTransfer))
            ->post(route('inventory.stock-transfers.dispatch', $shortTransfer))
            ->assertOk()
            ->assertSee('Insufficient stock', false);
    }
}
