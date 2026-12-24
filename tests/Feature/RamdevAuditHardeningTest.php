<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\CustomerCategory;
use App\Models\GstTax;
use App\Models\Item;
use App\Models\ItemStock;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseReceiptNote;
use App\Models\SalesBill;
use App\Models\SalesReturn;
use App\Models\StockLedger;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class RamdevAuditHardeningTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = Branch::create([
            'name' => 'RAMDEV CAR ACCESSORIES',
            'state' => 'Gujarat',
            'city' => 'Deesa',
            'gst_type' => 'Regular',
            'gst_billing_enabled' => false,
            'status' => true,
        ]);

        $role = Role::firstOrCreate(['name' => 'Owner']);
        foreach ([
            'sales-bills.view', 'sales-bills.create', 'sales-bills.edit', 'sales-bills.delete',
            'purchase-invoices.view', 'purchase-invoices.create', 'purchase-invoices.edit',
            'customers.create', 'items.create', 'users.create', 'users.edit',
        ] as $perm) {
            Permission::firstOrCreate(['name' => $perm]);
        }
        $role->syncPermissions(Permission::all());

        $this->owner = User::factory()->create([
            'branch_id' => $this->branch->id,
            'is_active' => true,
        ]);
        $this->owner->assignRole('Owner');
        $this->actingAs($this->owner);
    }

    public function test_cannot_delete_sales_bill_with_linked_sales_return(): void
    {
        $custCat = CustomerCategory::create(['name' => 'REGULAR', 'status' => true]);
        $customer = Customer::create([
            'name' => 'Test Customer',
            'customer_category_id' => $custCat->id,
            'branch_id' => $this->branch->id,
            'sales_type' => 'Local',
            'gst_type' => 'Un Register',
            'status' => true,
        ]);

        $bill = SalesBill::create([
            'bill_number' => 'SB-TEST-001',
            'bill_date' => now(),
            'customer_id' => $customer->id,
            'branch_id' => $this->branch->id,
            'invoice_type' => 'Retail Invoice',
            'status' => 'Posted',
            'total_qty' => 1,
            'total' => 500,
        ]);

        SalesReturn::create([
            'return_number' => 'SR-TEST-001',
            'return_date' => now()->toDateString(),
            'customer_id' => $customer->id,
            'sales_bill_id' => $bill->id,
            'branch_id' => $this->branch->id,
            'total_qty' => 1,
            'total' => 500,
        ]);

        $resp = $this->delete(route('sales.sales-bills.destroy', $bill));
        $resp->assertRedirect(route('sales.sales-bills.show', $bill));
        $resp->assertSessionHas('error');
        $this->assertDatabaseHas('sales_bills', ['id' => $bill->id]);
    }

    public function test_cannot_delete_sales_bill_with_active_irn(): void
    {
        $custCat = CustomerCategory::create(['name' => 'REGULAR', 'status' => true]);
        $customer = Customer::create([
            'name' => 'Test Customer 2',
            'customer_category_id' => $custCat->id,
            'branch_id' => $this->branch->id,
            'sales_type' => 'Local',
            'gst_type' => 'Un Register',
            'status' => true,
        ]);

        $bill = SalesBill::create([
            'bill_number' => 'SB-IRN-001',
            'bill_date' => now(),
            'customer_id' => $customer->id,
            'branch_id' => $this->branch->id,
            'invoice_type' => 'Tax Invoice',
            'status' => 'Posted',
            'total_qty' => 1,
            'total' => 1000,
            'irn' => str_repeat('a', 64),
            'einvoice_status' => 'Generated',
        ]);

        $resp = $this->delete(route('sales.sales-bills.destroy', $bill));
        $resp->assertRedirect(route('sales.sales-bills.show', $bill));
        $resp->assertSessionHas('error');
        $this->assertDatabaseHas('sales_bills', ['id' => $bill->id]);
    }

    public function test_editing_grn_converted_purchase_invoice_does_not_double_post_stock(): void
    {
        $supplier = Supplier::create([
            'name' => 'Test Supplier',
            'gst_type' => 'Un Register',
            'status' => true,
        ]);
        $gst = GstTax::create(['description' => '0%', 'percentage' => 0, 'status' => true]);
        $item = Item::create([
            'item_code' => 'RCA-TEST-01',
            'name' => 'Test LED Headlight',
            'product_type' => 'Standard',
            'cost_price' => 100,
            'landing_cost' => 100,
            'sell_price' => 150,
            'mrp' => 200,
            'gst_tax_id' => $gst->id,
            'status' => true,
        ]);

        // Initial stock 10 posted by GRN
        ItemStock::create([
            'item_id' => $item->id,
            'branch_id' => $this->branch->id,
            'quantity' => 10,
            'cost_price' => 100,
            'sell_price' => 150,
            'mrp' => 200,
        ]);

        $grn = PurchaseReceiptNote::create([
            'receipt_number' => 'GRN-TEST-001',
            'receipt_date' => now()->toDateString(),
            'supplier_id' => $supplier->id,
            'branch_id' => $this->branch->id,
            'total_qty' => 10,
            'total' => 1000,
            'status' => 'Invoiced',
        ]);

        $invoice = PurchaseInvoice::create([
            'invoice_number' => 'PI-GRN-001',
            'invoice_date' => now()->toDateString(),
            'supplier_id' => $supplier->id,
            'branch_id' => $this->branch->id,
            'purchase_receipt_note_id' => $grn->id,
            'supplier_inv_no' => 'SUP-1',
            'supplier_inv_date' => now()->toDateString(),
            'supplier_inv_amount' => 1000,
            'purchase_type' => 'Local',
            'c_form' => 'No Forms',
            'total_qty' => 10,
            'total' => 1000,
            'status' => 'Posted',
        ]);

        $resp = $this->put(route('purchase.purchase-invoices.update', $invoice), [
            'invoice_number' => 'PI-GRN-001',
            'invoice_date' => now()->toDateString(),
            'supplier_id' => $supplier->id,
            'branch_id' => $this->branch->id,
            'purchase_receipt_note_id' => $grn->id,
            'supplier_inv_no' => 'SUP-1',
            'supplier_inv_date' => now()->toDateString(),
            'supplier_inv_amount' => 1000,
            'purchase_type' => 'Local',
            'c_form' => 'No Forms',
            'items' => [[
                'item_id' => $item->id,
                'qty' => 10,
                'free_qty' => 0,
                'cost_price' => 100,
                'sell_price' => 150,
                'mrp' => 200,
            ]],
        ]);

        $resp->assertRedirect();
        // Stock must remain 10 (never doubled to 20)
        $this->assertEquals(10.0, (float) ItemStock::where('item_id', $item->id)->where('branch_id', $this->branch->id)->value('quantity'));
        $this->assertEquals(0, StockLedger::where('reference_type', PurchaseInvoice::class)->where('reference_id', $invoice->id)->count());
    }

    public function test_deactivating_user_revokes_sanctum_api_tokens(): void
    {
        $staff = User::factory()->create([
            'name' => 'Counter Staff',
            'email' => 'staff@ramdevcar.online',
            'branch_id' => $this->branch->id,
            'is_active' => true,
        ]);
        $staff->assignRole('Owner');
        $staff->createToken('mobile-app');
        $this->assertEquals(1, $staff->tokens()->count());

        $resp = $this->put(route('master.users.update', $staff), [
            'name' => 'Counter Staff',
            'email' => 'staff@ramdevcar.online',
            'branch_id' => $this->branch->id,
            'role' => 'Owner',
            'is_active' => 0,
        ]);

        $resp->assertRedirect(route('master.users.index'));
        $this->assertEquals(0, $staff->fresh()->tokens()->count());
    }

    public function test_quick_customer_normalizes_retail_sales_type_to_local(): void
    {
        CustomerCategory::create(['name' => 'REGULAR', 'status' => true]);

        $resp = $this->postJson(route('sales.sales-bills.quick-customer'), [
            'mobile' => '7405941553',
            'name' => 'ARBUDA ACCESSORIES UNIT TEST',
            'customer_type' => 'RETAIL INVOICE',
            'sales_type' => 'Retail',
            'gst_type' => 'Un Register',
            'city' => 'REVDAR',
        ]);

        $resp->assertSuccessful();
        $this->assertDatabaseHas('customers', [
            'name' => 'ARBUDA ACCESSORIES UNIT TEST',
            'sales_type' => 'Local',
        ]);
    }

    public function test_purchase_quick_item_creates_item_and_returns_json(): void
    {
        GstTax::create(['description' => '0%', 'percentage' => 0, 'status' => true]);

        $resp = $this->postJson(route('purchase.purchase-invoices.quick-item'), [
            'name' => 'QUICK TEST HORN',
            'part_number' => '9988',
            'car_compatibility' => 'Swift, Bolero',
            'warranty_months' => 6,
            'cost_price' => 250,
            'sell_price' => 400,
            'mrp' => 450,
        ]);

        $resp->assertStatus(201);
        $this->assertDatabaseHas('items', [
            'name' => 'QUICK TEST HORN',
            'part_number' => '9988',
            'warranty_months' => 6,
        ]);
    }

    public function test_sales_bill_create_has_add_row_and_item_change_mrp_sync(): void
    {
        $resp = $this->get(route('sales.sales-bills.create'));
        $resp->assertStatus(200);
        $resp->assertSee('data-loaded-item-id', false);
        $resp->assertDontSee('Selling price (₹${sellPrice}) cannot exceed MRP', false);
    }

    public function test_sales_bill_allows_manual_sell_price_above_placeholder_mrp(): void
    {
        $gst = GstTax::create(['description' => '0%', 'percentage' => 0, 'status' => true]);
        $item = Item::create([
            'name' => 'L-27 MANUAL PRICE ITEM',
            'cost_price' => 200,
            'sell_price' => 250,
            'mrp' => 1,
            'gst_tax_id' => $gst->id,
            'status' => true,
        ]);
        ItemStock::create(['item_id' => $item->id, 'branch_id' => $this->branch->id, 'quantity' => 10, 'cost_price' => 200, 'sell_price' => 250, 'mrp' => 1]);
        $customer = Customer::create([
            'name' => 'Walk-in Test',
            'mobile' => '9999988888',
            'branch_id' => $this->branch->id,
            'payment_mode' => 'Cash Only',
            'sales_type' => 'Local',
            'customer_type' => 'RETAIL INVOICE',
            'city' => 'Deesa',
            'state' => 'Gujarat',
            'status' => true,
        ]);

        $tender = \App\Models\TenderType::firstOrCreate(['name' => 'Cash'], ['code' => 'CASH', 'is_active' => true]);

        $resp = $this->post(route('sales.sales-bills.store'), [
            'customer_id' => $customer->id,
            'branch_id' => $this->branch->id,
            'bill_date' => now()->format('Y-m-d H:i:s'),
            'sales_type' => 'Home',
            'invoice_type' => 'Retail Invoice',
            'delivery_type' => 'Home',
            'purchase_type' => 'Local',
            'payment_type' => 'Cash',
            'round_off' => 0,
            'payments' => [[
                'tender_type_id' => $tender->id,
                'amount' => 580,
            ]],
            'items' => [[
                'item_id' => $item->id,
                'qty' => 2,
                'sell_price' => 290,
                'mrp' => 1,
                'disc_percent' => 0,
                'disc_amount' => 0,
                'gst_percent' => 0,
            ]],
        ]);

        $resp->assertSessionHasNoErrors();
        $resp->assertRedirect();
        $this->assertDatabaseHas('sales_bill_items', [
            'item_id' => $item->id,
            'sell_price' => 290.00,
            'net_amount' => 580.00,
        ]);
    }
}
