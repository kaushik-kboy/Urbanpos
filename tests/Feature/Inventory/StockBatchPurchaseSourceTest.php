<?php

namespace Tests\Feature\Inventory;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\GstTax;
use App\Models\Item;
use App\Models\ItemStock;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseInvoiceItem;
use App\Models\PurchaseReturn;
use App\Models\PurchaseReturnItem;
use App\Models\SalesBill;
use App\Models\SalesBillItem;
use App\Models\SalesReturn;
use App\Models\SalesReturnItem;
use App\Models\StockLedger;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Inventory\BatchStockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StockBatchPurchaseSourceTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Branch $branch;
    private Supplier $supplier;
    private Customer $customer;
    private GstTax $gst;
    private Item $item;
    private BatchStockService $batchService;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class]);

        \Spatie\Permission\Models\Role::firstOrCreate(['name' => 'Owner', 'guard_name' => 'web']);
        $this->user = User::factory()->create([
            'id' => 1,
            'branch_id' => null,
            'email' => 'admin@urbanpos.com',
        ]);
        $this->user->assignRole('Owner');
        $this->actingAs($this->user);

        $this->branch = Branch::create(['name' => 'Main Branch', 'state' => 'Gujarat']);
        $this->supplier = Supplier::create(['name' => 'Supplier X', 'phone' => '9988776655', 'state' => 'Gujarat']);
        $this->customer = Customer::create(['name' => 'Customer Y', 'mobile' => '9988776644', 'state' => 'Gujarat', 'status' => true]);
        $this->gst = GstTax::firstOrCreate(['percentage' => 0], ['name' => 'GST 0%', 'description' => 'None', 'status' => true]);

        $this->item = Item::create([
            'name' => 'Item A',
            'item_code' => 'ITM-A',
            'sell_price' => 900,
            'mrp' => 950,
            'cost_price' => 700,
            'landing_cost' => 700,
            'gst_tax_id' => $this->gst->id,
            'status' => true,
            'allow_negative_stock' => true,
            'batch_expiry_details' => 'Batch and Expiry Required',
        ]);

        $this->batchService = app(BatchStockService::class);
    }

    /**
     * Helper to post a purchase invoice
     */
    private function postPurchase(string $invoiceNo, string $batchNo, string $expDate, float $costPrice, float $mrp, float $sellPrice, float $qty, ?Item $customItem = null): PurchaseInvoice
    {
        $targetItem = $customItem ?: $this->item;
        $response = $this->post(route('purchase.purchase-invoices.store'), [
            'branch_id' => $this->branch->id,
            'supplier_id' => $this->supplier->id,
            'supplier_inv_no' => $invoiceNo,
            'invoice_date' => now()->toDateString(),
            'purchase_type' => 'Local',
            'c_form' => 'No Forms',
            'supplier_inv_amount' => $costPrice * $qty,
            'items' => [
                [
                    'item_id' => $targetItem->id,
                    'batch_no' => $batchNo,
                    'exp_date' => $expDate,
                    'cost_price' => $costPrice,
                    'mrp' => $mrp,
                    'sell_price' => $sellPrice,
                    'qty' => $qty,
                    'disc_percent' => 0,
                    'disc_amount' => 0,
                    'gst_percent' => 0,
                ],
            ],
        ]);

        $response->assertSessionHasNoErrors();

        return PurchaseInvoice::where('supplier_inv_no', $invoiceNo)->firstOrFail();
    }

    /**
     * TEST 1: Purchase one batch -> Stock matches exactly.
     */
    public function test_purchase_one_batch_stock_matches_exactly(): void
    {
        $this->postPurchase('PINV-001', 'B001', '2027-05-20', 800.0, 1000.0, 950.0, 10.0);

        $batches = $this->batchService->getItemBatches($this->item->id, $this->branch->id);

        $this->assertCount(1, $batches);
        $b = $batches[0];
        $this->assertEquals('B001', $b['batch_no']);
        $this->assertEquals('2027-05-20', $b['exp_date']);
        $this->assertEquals(800.0, (float) $b['cost_price']);
        $this->assertEquals(1000.0, (float) $b['mrp']);
        $this->assertEquals(950.0, (float) $b['sell_price']);
        $this->assertEquals(10.0, (float) $b['purchased_qty']);
        $this->assertEquals(10.0, (float) $b['remaining_qty']);
    }

    /**
     * TEST 2: Purchase same item with second batch -> both batches remain separate.
     */
    public function test_purchase_second_batch_both_batches_remain_separate(): void
    {
        $this->postPurchase('PINV-001', 'B001', '2027-05-20', 800.0, 1000.0, 950.0, 10.0);
        $this->postPurchase('PINV-002', 'B002', '2027-08-20', 850.0, 1100.0, 1050.0, 20.0);

        $batches = $this->batchService->getItemBatches($this->item->id, $this->branch->id);

        $this->assertCount(2, $batches);
        $batchNos = $batches->pluck('batch_no')->all();
        $this->assertContains('B001', $batchNos);
        $this->assertContains('B002', $batchNos);
    }

    /**
     * TEST 3: Different expiry per batch -> expiry remains separate.
     */
    public function test_different_expiry_per_batch_remains_separate(): void
    {
        $this->postPurchase('PINV-001', 'B001', '2027-05-20', 800.0, 1000.0, 950.0, 10.0);
        $this->postPurchase('PINV-002', 'B002', '2027-08-20', 850.0, 1100.0, 1050.0, 20.0);

        $b1 = $this->batchService->getBatchStock($this->item->id, $this->branch->id, 'B001');
        $b2 = $this->batchService->getBatchStock($this->item->id, $this->branch->id, 'B002');

        $this->assertEquals('2027-05-20', $b1['exp_date']);
        $this->assertEquals('2027-08-20', $b2['exp_date']);
        $this->assertNotEquals($b1['exp_date'], $b2['exp_date']);
    }

    /**
     * TEST 4: Different MRP per batch -> MRP remains separate.
     */
    public function test_different_mrp_per_batch_remains_separate(): void
    {
        $this->postPurchase('PINV-001', 'B001', '2027-05-20', 800.0, 1000.0, 950.0, 10.0);
        $this->postPurchase('PINV-002', 'B002', '2027-08-20', 850.0, 1100.0, 1050.0, 20.0);

        $b1 = $this->batchService->getBatchStock($this->item->id, $this->branch->id, 'B001');
        $b2 = $this->batchService->getBatchStock($this->item->id, $this->branch->id, 'B002');

        $this->assertEquals(1000.0, (float) $b1['mrp']);
        $this->assertEquals(1100.0, (float) $b2['mrp']);
        $this->assertNotEquals($b1['mrp'], $b2['mrp']);
    }

    /**
     * TEST 5: Different sales price per batch -> sales price remains separate.
     */
    public function test_different_sales_price_per_batch_remains_separate(): void
    {
        $this->postPurchase('PINV-001', 'B001', '2027-05-20', 800.0, 1000.0, 950.0, 10.0);
        $this->postPurchase('PINV-002', 'B002', '2027-08-20', 850.0, 1100.0, 1050.0, 20.0);

        $b1 = $this->batchService->getBatchStock($this->item->id, $this->branch->id, 'B001');
        $b2 = $this->batchService->getBatchStock($this->item->id, $this->branch->id, 'B002');

        $this->assertEquals(950.0, (float) $b1['sell_price']);
        $this->assertEquals(1050.0, (float) $b2['sell_price']);
        $this->assertNotEquals($b1['sell_price'], $b2['sell_price']);
    }

    /**
     * TEST 6: Different purchase cost per batch -> cost remains separate.
     */
    public function test_different_purchase_cost_per_batch_remains_separate(): void
    {
        $this->postPurchase('PINV-001', 'B001', '2027-05-20', 800.0, 1000.0, 950.0, 10.0);
        $this->postPurchase('PINV-002', 'B002', '2027-08-20', 850.0, 1100.0, 1050.0, 20.0);

        $b1 = $this->batchService->getBatchStock($this->item->id, $this->branch->id, 'B001');
        $b2 = $this->batchService->getBatchStock($this->item->id, $this->branch->id, 'B002');

        $this->assertEquals(800.0, (float) $b1['cost_price']);
        $this->assertEquals(850.0, (float) $b2['cost_price']);
        $this->assertNotEquals($b1['cost_price'], $b2['cost_price']);
    }

    /**
     * TEST 7: Sell from B001 -> only B001 stock decreases.
     */
    public function test_sell_from_b001_only_b001_stock_decreases(): void
    {
        $this->postPurchase('PINV-001', 'B001', '2027-05-20', 800.0, 1000.0, 950.0, 10.0);
        $this->postPurchase('PINV-002', 'B002', '2027-08-20', 850.0, 1100.0, 1050.0, 20.0);

        // Sell 3 units from B001
        $res = $this->post(route('sales.sales-bills.store'), [
            'posting_key' => (string) \Illuminate\Support\Str::uuid(),
            'branch_id' => $this->branch->id,
            'customer_id' => $this->customer->id,
            'bill_date' => now()->format('Y-m-d H:i:s'),
            'sales_type' => 'Local',
            'delivery_type' => 'Counter Sale',
            'invoice_type' => 'Retail Invoice',
            'items' => [
                [
                    'item_id' => $this->item->id,
                    'batch_no' => 'B001',
                    'exp_date' => '2027-05-20',
                    'qty' => 3.0,
                    'sell_price' => 950.0,
                    'mrp' => 1000.0,
                    'disc_percent' => 0,
                    'disc_amount' => 0,
                    'gst_percent' => 0,
                ],
            ],
            'payments' => [
                [
                    'tender_type_id' => \App\Models\TenderType::firstOrCreate(['name' => 'Cash'], ['code' => 'CSH', 'status' => true])->id,
                    'amount' => 2850.0,
                ],
            ],
        ]);
        $res->assertSessionHasNoErrors();

        $b1 = $this->batchService->getBatchStock($this->item->id, $this->branch->id, 'B001');
        $b2 = $this->batchService->getBatchStock($this->item->id, $this->branch->id, 'B002');

        $this->assertEquals(7.0, (float) $b1['remaining_qty']);
        $this->assertEquals(20.0, (float) $b2['remaining_qty']); // Untouched!
    }

    /**
     * TEST 8: Purchase Return B001 -> only B001 stock decreases.
     */
    public function test_purchase_return_b001_only_b001_stock_decreases(): void
    {
        $pinv1 = $this->postPurchase('PINV-001', 'B001', '2027-05-20', 800.0, 1000.0, 950.0, 10.0);
        $this->postPurchase('PINV-002', 'B002', '2027-08-20', 850.0, 1100.0, 1050.0, 20.0);

        // Return 2 units of B001 against PINV-001
        $res = $this->post(route('purchase.purchase-returns.store'), [
            'branch_id' => $this->branch->id,
            'supplier_id' => $this->supplier->id,
            'purchase_invoice_id' => $pinv1->id,
            'return_date' => now()->toDateString(),
            'purchase_type' => 'Local',
            'items' => [
                [
                    'item_id' => $this->item->id,
                    'batch_no' => 'B001',
                    'exp_date' => '2027-05-20',
                    'qty' => 2.0,
                    'cost_price' => 800.0,
                    'disc_percent' => 0,
                    'disc_amount' => 0,
                    'gst_percent' => 0,
                ],
            ],
        ]);
        $res->assertSessionHasNoErrors();

        $b1 = $this->batchService->getBatchStock($this->item->id, $this->branch->id, 'B001');
        $b2 = $this->batchService->getBatchStock($this->item->id, $this->branch->id, 'B002');

        $this->assertEquals(8.0, (float) $b1['remaining_qty']);
        $this->assertEquals(20.0, (float) $b2['remaining_qty']); // B002 untouched!
    }

    /**
     * TEST 9: Sales Return -> original batch information is preserved according to business rule.
     */
    public function test_sales_return_preserves_original_batch_information(): void
    {
        $this->postPurchase('PINV-001', 'B001', '2027-05-20', 800.0, 1000.0, 950.0, 10.0);

        // Sell 5 units of B001
        $resBill = $this->post(route('sales.sales-bills.store'), [
            'posting_key' => (string) \Illuminate\Support\Str::uuid(),
            'branch_id' => $this->branch->id,
            'customer_id' => $this->customer->id,
            'bill_date' => now()->format('Y-m-d H:i:s'),
            'sales_type' => 'Local',
            'delivery_type' => 'Counter Sale',
            'invoice_type' => 'Retail Invoice',
            'items' => [
                [
                    'item_id' => $this->item->id,
                    'batch_no' => 'B001',
                    'exp_date' => '2027-05-20',
                    'qty' => 5.0,
                    'sell_price' => 950.0,
                    'mrp' => 1000.0,
                    'disc_percent' => 0,
                    'disc_amount' => 0,
                    'gst_percent' => 0,
                ],
            ],
            'payments' => [
                [
                    'tender_type_id' => \App\Models\TenderType::firstOrCreate(['name' => 'Cash'], ['code' => 'CSH', 'status' => true])->id,
                    'amount' => 4750.0,
                ],
            ],
        ]);
        $resBill->assertSessionHasNoErrors();

        $salesBill = SalesBill::latest('id')->firstOrFail();

        // Stock after sale: 5 remaining
        $b1AfterSale = $this->batchService->getBatchStock($this->item->id, $this->branch->id, 'B001');
        $this->assertEquals(5.0, (float) $b1AfterSale['remaining_qty']);

        // Return 2 units against this bill
        $resRet = $this->post(route('sales.sales-returns.store'), [
            'branch_id' => $this->branch->id,
            'customer_id' => $this->customer->id,
            'sales_bill_id' => $salesBill->id,
            'return_date' => now()->toDateString(),
            'return_mode' => 'Cash',
            'sales_type' => 'Local',
            'items' => [
                [
                    'item_id' => $this->item->id,
                    'batch_no' => 'B001',
                    'exp_date' => '2027-05-20',
                    'qty' => 2.0,
                    'sell_price' => 950.0,
                    'mrp' => 1000.0,
                    'disc_percent' => 0,
                    'disc_amount' => 0,
                    'gst_percent' => 0,
                ],
            ],
        ]);
        $resRet->assertSessionHasNoErrors();

        // Check SalesReturnItem batch_no
        $returnItem = SalesReturnItem::latest('id')->firstOrFail();
        $this->assertEquals('B001', $returnItem->batch_no);

        // Check BatchStockService remaining qty: 5 + 2 = 7
        $b1AfterReturn = $this->batchService->getBatchStock($this->item->id, $this->branch->id, 'B001');
        $this->assertEquals(7.0, (float) $b1AfterReturn['remaining_qty']);
        $this->assertEquals('2027-05-20', $b1AfterReturn['exp_date']);
        $this->assertEquals(800.0, (float) $b1AfterReturn['cost_price']);
        $this->assertEquals(1000.0, (float) $b1AfterReturn['mrp']);
        $this->assertEquals(950.0, (float) $b1AfterReturn['sell_price']);
    }

    /**
     * TEST 10: Historical batch is not overwritten by a newer purchase.
     */
    public function test_historical_batch_is_not_overwritten_by_newer_purchase(): void
    {
        $this->postPurchase('PINV-001', 'B001', '2027-05-20', 800.0, 1000.0, 950.0, 10.0);

        // Verify initial state of B001
        $b1Before = $this->batchService->getBatchStock($this->item->id, $this->branch->id, 'B001');
        $this->assertEquals(800.0, (float) $b1Before['cost_price']);
        $this->assertEquals(1000.0, (float) $b1Before['mrp']);
        $this->assertEquals(950.0, (float) $b1Before['sell_price']);
        $this->assertEquals('2027-05-20', $b1Before['exp_date']);

        // Post newer purchase with different attributes
        $this->postPurchase('PINV-002', 'B002', '2027-08-20', 850.0, 1100.0, 1050.0, 20.0);

        // Verify historical B001 remains completely unchanged
        $b1After = $this->batchService->getBatchStock($this->item->id, $this->branch->id, 'B001');
        $this->assertEquals(800.0, (float) $b1After['cost_price']);
        $this->assertEquals(1000.0, (float) $b1After['mrp']);
        $this->assertEquals(950.0, (float) $b1After['sell_price']);
        $this->assertEquals('2027-05-20', $b1After['exp_date']);
        $this->assertEquals(10.0, (float) $b1After['remaining_qty']);

        // Verify B002 has its distinct attributes
        $b2After = $this->batchService->getBatchStock($this->item->id, $this->branch->id, 'B002');
        $this->assertEquals(850.0, (float) $b2After['cost_price']);
        $this->assertEquals(1100.0, (float) $b2After['mrp']);
        $this->assertEquals(1050.0, (float) $b2After['sell_price']);
        $this->assertEquals('2027-08-20', $b2After['exp_date']);
        $this->assertEquals(20.0, (float) $b2After['remaining_qty']);
    }

    /**
     * TEST 11: Stock Update physical count derives batch attributes from original purchase and adjusts only that batch.
     */
    public function test_stock_update_derives_batch_attributes_and_adjusts_batch_stock(): void
    {
        $this->postPurchase('PINV-001', 'B001', '2027-05-20', 800.0, 1000.0, 950.0, 10.0);
        $this->postPurchase('PINV-002', 'B002', '2027-08-20', 850.0, 1100.0, 1050.0, 20.0);

        // Submit Stock Update counting B001 as 12 (an excess of +2)
        $res = $this->post(route('inventory.stock-updates.store'), [
            'branch_id' => $this->branch->id,
            'entry_date' => now()->toDateString(),
            'remarks' => 'Count adjustment',
            'items' => [
                [
                    'item_id' => $this->item->id,
                    'batch_no' => 'B001',
                    'physical_qty' => 12.0,
                ],
            ],
        ]);
        $res->assertSessionHasNoErrors();

        $stockUpdate = \App\Models\StockUpdate::latest('id')->firstOrFail();
        $itemLine = $stockUpdate->items->first();

        // Verify derived batch attributes stored on StockUpdateItem
        $this->assertEquals('B001', $itemLine->batch_no);
        $this->assertEquals('2027-05-20', $itemLine->exp_date?->toDateString());
        $this->assertEquals(800.0, (float) $itemLine->cost_price);
        $this->assertEquals(1000.0, (float) $itemLine->mrp);
        $this->assertEquals(950.0, (float) $itemLine->sell_price);
        $this->assertEquals(10.0, (float) $itemLine->system_qty_at_entry);
        $this->assertEquals(2.0, (float) $itemLine->delta_qty);

        // Approve the stock update
        $resApprove = $this->post(route('inventory.stock-update-approval.approve', $stockUpdate->id));
        $resApprove->assertSessionHasNoErrors();

        // Verify batch stock: B001 is now 12, B002 remains 20
        $b1After = $this->batchService->getBatchStock($this->item->id, $this->branch->id, 'B001');
        $b2After = $this->batchService->getBatchStock($this->item->id, $this->branch->id, 'B002');

        $this->assertEquals(12.0, (float) $b1After['remaining_qty']);
        $this->assertEquals(20.0, (float) $b2After['remaining_qty']);
    }

    /**
     * TEST 12: User scenario: Item purchased at 1000 (10 qty) then at 1100 (15 qty).
     * Must maintain 10 qty @ 1000 and 15 qty @ 1100, not merge into 25 qty @ 1100.
     * When 10 qty is sold, 0 stock batch must be excluded from lookup.
     */
    public function test_multiple_purchases_preserve_distinct_batch_prices_and_exclude_zero_stock(): void
    {
        $testItem = Item::create([
            'name' => 'Drools 10kg Test',
            'item_code' => 'DRL-10',
            'sell_price' => 1200,
            'cost_price' => 1000,
            'mrp' => 1500,
            'gst_tax_id' => $this->gst->id,
            'status' => true,
            'allow_negative_stock' => false,
        ]);

        // Purchase 1: 10 qty @ 1000 (sell: 1200)
        $this->postPurchase('INV-3010', 'BATCH-1', '2027-10-30', 1000.0, 1500.0, 1200.0, 10.0, $testItem);

        // Purchase 2: 15 qty @ 1100 (sell: 1300)
        $this->postPurchase('INV-0211', 'BATCH-2', '2027-11-02', 1100.0, 1500.0, 1300.0, 15.0, $testItem);

        // Fetch batches via BatchStockService
        $batches = $this->batchService->getItemBatches($testItem->id, $this->branch->id);

        // Must have 2 distinct batches, NOT 1 merged batch of 25 @ 1100 / 1300
        $this->assertCount(2, $batches);

        $batch1 = $batches->first(fn ($b) => $b['batch_no'] === 'BATCH-1');
        $batch2 = $batches->first(fn ($b) => $b['batch_no'] === 'BATCH-2');

        $this->assertNotNull($batch1);
        $this->assertNotNull($batch2);

        $this->assertEquals(10.0, (float) $batch1['remaining_qty']);
        $this->assertEquals(1000.0, (float) $batch1['cost_price']);
        $this->assertEquals(1200.0, (float) $batch1['sell_price']);

        $this->assertEquals(15.0, (float) $batch2['remaining_qty']);
        $this->assertEquals(1100.0, (float) $batch2['cost_price']);
        $this->assertEquals(1300.0, (float) $batch2['sell_price']);

        // Check lookup-item endpoint for sales bill / POS
        $lookupRes = $this->getJson(route('sales.sales-bills.lookup-item', [
            'item_id' => $testItem->id,
            'branch_id' => $this->branch->id,
        ]));
        $lookupRes->assertOk();
        $this->assertCount(2, $lookupRes->json('batches'));

        // Sell 10 units from BATCH-1 (so BATCH-1 stock becomes 0)
        $this->post(route('sales.sales-bills.store'), [
            'posting_key' => (string) \Illuminate\Support\Str::uuid(),
            'branch_id' => $this->branch->id,
            'customer_id' => $this->customer->id,
            'bill_date' => now()->format('Y-m-d H:i:s'),
            'sales_type' => 'Local',
            'delivery_type' => 'Counter Sale',
            'invoice_type' => 'Retail Invoice',
            'items' => [
                [
                    'item_id' => $testItem->id,
                    'batch_no' => 'BATCH-1',
                    'exp_date' => '2027-10-30',
                    'qty' => 10.0,
                    'sell_price' => 1200.0,
                    'mrp' => 1500.0,
                    'disc_percent' => 0,
                    'disc_amount' => 0,
                    'gst_percent' => 0,
                ],
            ],
            'payments' => [
                [
                    'tender_type_id' => \App\Models\TenderType::firstOrCreate(['name' => 'Cash'], ['code' => 'CSH', 'status' => true])->id,
                    'amount' => 12000.0,
                ],
            ],
        ])->assertSessionHasNoErrors();

        // Verify lookup-item excludes BATCH-1 because its stock is 0
        $lookupAfter = $this->getJson(route('sales.sales-bills.lookup-item', [
            'item_id' => $testItem->id,
            'branch_id' => $this->branch->id,
        ]));
        $lookupAfter->assertOk();

        // Only BATCH-2 with 15 remaining stock should be returned
        $activeBatches = $lookupAfter->json('batches');
        $this->assertCount(1, $activeBatches);
        $this->assertEquals('BATCH-2', $activeBatches[0]['batch_no']);
        $this->assertEquals(15.0, (float) $activeBatches[0]['qty']);
        $this->assertEquals(1300.0, (float) $activeBatches[0]['sell_price']);
    }

    /**
     * TEST 13: Purchases with the same expiry date but different sell prices
     * must remain separate batches in the popup (e.g. 4 @ 1200 and 6 @ 1300).
     */
    public function test_same_expiry_different_sell_prices_remain_separate_batches(): void
    {
        $item = Item::create([
            'name' => 'Price Split Item',
            'item_code' => 'PSI-001',
            'status' => 1,
            'cost_price' => 850.0,
            'sell_price' => 1200.0,
            'mrp' => 1200.0,
        ]);

        // Purchase line 1: 4 qty @ 1200, exp 2028-12-30 (batch_no is null/empty)
        $this->postPurchaseWithPrices($item, 'PI-SPLIT-1', null, '2028-12-30', 850.0, 1200.0, 1200.0, 4.0);
        // Purchase line 2: 6 qty @ 1300, exp 2028-12-30 (batch_no is null/empty)
        $this->postPurchaseWithPrices($item, 'PI-SPLIT-2', null, '2028-12-30', 900.0, 1300.0, 1300.0, 6.0);

        $batches = $this->batchService->getItemBatches($item->id, $this->branch->id);

        $this->assertCount(2, $batches, 'Both price batches must remain separate despite identical expiry');
        $prices = $batches->pluck('sell_price')->map(fn ($p) => (float) $p)->all();
        $this->assertContains(1200.0, $prices);
        $this->assertContains(1300.0, $prices);

        $batch1200 = $batches->first(fn ($b) => (float) $b['sell_price'] === 1200.0);
        $batch1300 = $batches->first(fn ($b) => (float) $b['sell_price'] === 1300.0);

        $this->assertEquals(4.0, (float) $batch1200['remaining_qty']);
        $this->assertEquals(6.0, (float) $batch1300['remaining_qty']);
    }

    /**
     * TEST 14: Pre-purchase orphan outward ledger entries (e.g. legacy sales recorded before
     * any PURCHASE_RECEIPT existed for an expiry date) must NOT subtract from a newly purchased
     * batch of that expiry date.
     */
    public function test_pre_purchase_orphan_outward_ledger_does_not_eat_newer_purchase_batch(): void
    {
        $item = Item::create([
            'name' => 'Dog Bone 3 inch',
            'item_code' => '11088',
            'status' => 1,
            'cost_price' => 46.61,
            'sell_price' => 110.0,
            'mrp' => 110.0,
        ]);

        // Legacy closing stock: 25 units on S11088-7371 (2027-12-12)
        \Illuminate\Support\Facades\DB::table('closing_stocks')->insert([
            'branch_id' => $this->branch->id,
            'item_id' => $item->id,
            'item_code' => '11088',
            'item_name' => $item->name,
            'batch_no' => 'S11088-7371',
            'expiry_date' => '2027-12-12',
            'net_cost' => 46.61,
            'mrp' => 110.0,
            'closing_stock' => 25.0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // 12 units sold from S11088-7371 and 12 orphan units sold with exp_date 2028-01-30 before any purchase
        \App\Models\StockLedger::create([
            'item_id' => $item->id,
            'branch_id' => $this->branch->id,
            'movement_type' => 'SALE',
            'document_date' => '2026-10-16',
            'posted_at' => '2026-10-16 10:00:00',
            'batch_no' => 'S11088-7371',
            'exp_date' => '2027-12-12',
            'qty_in' => 0,
            'qty_out' => 12,
            'unit_cost' => 46.61,
            'mrp' => 110.0,
            'running_balance_qty' => 13,
            'reference_type' => 'SalesBill',
            'reference_id' => 23504,
        ]);

        \App\Models\StockLedger::create([
            'item_id' => $item->id,
            'branch_id' => $this->branch->id,
            'movement_type' => 'SALE',
            'document_date' => '2026-10-30',
            'posted_at' => '2026-10-30 13:45:00',
            'batch_no' => '2028-01-30',
            'exp_date' => '2028-01-30',
            'qty_in' => 0,
            'qty_out' => 12,
            'unit_cost' => 46.61,
            'mrp' => 110.0,
            'running_balance_qty' => 1,
            'reference_type' => 'SalesBill',
            'reference_id' => 24776,
        ]);

        \App\Models\ItemStock::create([
            'item_id' => $item->id,
            'branch_id' => $this->branch->id,
            'quantity' => 1.0,
            'cost_price' => 46.61,
            'sell_price' => 110.0,
            'mrp' => 110.0,
        ]);

        // Today: new purchase of 50 units with exp_date 2028-01-30 and blank batch_no
        $this->postPurchaseWithPrices($item, 'PI02/2627/000140', null, '2028-01-30', 46.61, 110.0, 110.0, 50.0);

        $batches = $this->batchService->getItemBatches($item->id, $this->branch->id);

        $oldBatch = $batches->first(fn ($b) => $b['batch_no'] === 'S11088-7371');
        $newBatch = $batches->first(fn ($b) => ($b['exp_date'] ?? '') === '2028-01-30');

        $this->assertNotNull($oldBatch);
        $this->assertNotNull($newBatch);
        $this->assertEquals(50.0, (float) $newBatch['remaining_qty'], 'New 50-unit purchase must not be reduced by pre-purchase orphan sales');
        $this->assertEquals(1.0, (float) $oldBatch['remaining_qty'], 'Older closing_stock batch absorbs the 12-unit historical excess');
    }

    /**
     * TEST 15: Blank batch_no on a purchase line with exp_date auto-generates "{d/m/Y}-{INV_PREFIX}-{INV_SEQ}".
     */
    public function test_blank_batch_no_with_expiry_auto_generates_date_plus_invoice_tag(): void
    {
        $controller = app(\App\Http\Controllers\Purchase\PurchaseInvoiceController::class);
        $method = new \ReflectionMethod($controller, 'populateDefaultBatchNumbers');
        $method->setAccessible(true);

        $lines = [
            ['item_id' => 1, 'batch_no' => null, 'exp_date' => '2028-01-30'],
            ['item_id' => 2, 'batch_no' => 'SUP-99', 'exp_date' => '2028-01-30'],
            ['item_id' => 3, 'batch_no' => null, 'exp_date' => null],
        ];

        $result = $method->invoke($controller, $lines, 'PI02/2627/000140');

        $this->assertSame('30/01/2028-PI02-000140', $result[0]['batch_no']);
        $this->assertSame('SUP-99', $result[1]['batch_no']);
        $this->assertNull($result[2]['batch_no']);
    }

    protected function postPurchaseWithPrices($item, $invNo, $batchNo, $expDate, $cost, $mrp, $sell, $qty): void
    {
        $supplier = \App\Models\Supplier::firstOrCreate(
            ['name' => 'Batch Price Test Supplier'],
            ['branch_id' => $this->branch->id, 'gstin' => '24ABCDE1234F1Z5', 'state' => 'Gujarat', 'status' => 1]
        );

        $inv = \App\Models\PurchaseInvoice::create([
            'invoice_number' => $invNo,
            'invoice_date' => now()->format('Y-m-d'),
            'supplier_id' => $supplier->id,
            'branch_id' => $this->branch->id,
            'total' => $cost * $qty,
            'status' => 'Posted',
        ]);

        \App\Models\PurchaseInvoiceItem::create([
            'purchase_invoice_id' => $inv->id,
            'item_id' => $item->id,
            'batch_no' => $batchNo,
            'exp_date' => $expDate,
            'qty' => $qty,
            'free_qty' => 0,
            'cost_price' => $cost,
            'sell_price' => $sell,
            'mrp' => $mrp,
            'net_amount' => $cost * $qty,
        ]);

        $itemStock = \App\Models\ItemStock::firstOrNew([
            'item_id' => $item->id,
            'branch_id' => $this->branch->id,
        ]);
        $itemStock->quantity = (float)($itemStock->quantity ?? 0) + $qty;
        $itemStock->save();

        \App\Models\StockLedger::create([
            'item_id' => $item->id,
            'branch_id' => $this->branch->id,
            'movement_type' => 'PURCHASE_RECEIPT',
            'document_date' => now()->toDateString(),
            'posted_at' => now(),
            'batch_no' => $batchNo,
            'exp_date' => $expDate,
            'qty_in' => $qty,
            'qty_out' => 0,
            'unit_cost' => $cost,
            'mrp' => $mrp,
            'value_in' => $cost * $qty,
            'running_balance_qty' => $itemStock->quantity,
            'reference_type' => 'PurchaseInvoice',
            'reference_id' => $inv->id,
        ]);
    }
}
