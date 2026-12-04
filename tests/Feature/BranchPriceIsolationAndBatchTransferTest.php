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
}
