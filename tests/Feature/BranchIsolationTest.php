<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\Item;
use App\Models\Ledger;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class BranchIsolationTest extends TestCase
{
    use RefreshDatabase;

    protected Branch $branch1;
    protected Branch $branch2;
    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch1 = Branch::create(['name' => 'Ramdev Car Accessory', 'status' => true]);
        $this->branch2 = Branch::create(['name' => 'Shri Ramdev Car Accessory', 'status' => true]);

        $role = Role::firstOrCreate(['name' => 'Owner']);
        $this->admin = User::factory()->create([
            'branch_id' => null,
            'is_active' => true,
        ]);
        $this->admin->assignRole($role);
    }

    public function test_single_login_can_switch_between_both_branches(): void
    {
        $this->actingAs($this->admin);

        $res1 = $this->postJson(route('active-branch'), ['branch_id' => $this->branch1->id]);
        $res1->assertOk()->assertJson(['success' => true, 'branch_id' => $this->branch1->id]);
        $this->assertEquals($this->branch1->id, session('active_branch_id'));

        $res2 = $this->postJson(route('active-branch'), ['branch_id' => $this->branch2->id]);
        $res2->assertOk()->assertJson(['success' => true, 'branch_id' => $this->branch2->id]);
        $this->assertEquals($this->branch2->id, session('active_branch_id'));

        $posRes = $this->withSession(['active_branch_id' => $this->branch2->id])->get('/pos');
        $posRes->assertOk();
        $posRes->assertSee('Ramdev Car Accessory');
        $posRes->assertSee('Shri Ramdev Car Accessory');
    }

    public function test_items_are_isolated_per_branch_and_allow_same_code_or_barcode_across_branches(): void
    {
        $this->actingAs($this->admin);

        // Create item in Branch 1
        $this->withSession(['active_branch_id' => $this->branch1->id])
            ->post(route('master.items.store'), [
                'name' => 'Godrej Aer Perfume',
                'item_code' => 'RCA-1001',
                'ean_upc_code' => '8901234567890',
                'product_type' => 'Standard',
                'cost_price' => 50,
                'landing_cost' => 50,
                'sell_price' => 72,
                'mrp' => 99,
                'status' => 1,
                'store_pickup' => 0,
                'tax_inclusive' => 1,
                'batch_expiry_details' => 'Not Required',
                'allow_negative_stock' => 1,
            ])
            ->assertRedirect(route('master.items.index'));

        // Create item with same name, code, barcode in Branch 2
        $this->withSession(['active_branch_id' => $this->branch2->id])
            ->post(route('master.items.store'), [
                'name' => 'Godrej Aer Perfume',
                'item_code' => 'RCA-1001',
                'ean_upc_code' => '8901234567890',
                'product_type' => 'Standard',
                'cost_price' => 55,
                'landing_cost' => 55,
                'sell_price' => 80,
                'mrp' => 99,
                'status' => 1,
                'store_pickup' => 0,
                'tax_inclusive' => 1,
                'batch_expiry_details' => 'Not Required',
                'allow_negative_stock' => 1,
            ])
            ->assertRedirect(route('master.items.index'));

        $b1Item = Item::where('branch_id', $this->branch1->id)->first();
        $b2Item = Item::where('branch_id', $this->branch2->id)->first();
        $this->assertNotNull($b1Item);
        $this->assertNotNull($b2Item);
        $this->assertNotEquals($b1Item->id, $b2Item->id);

        // Branch 1 unique item only visible in Branch 1
        $b1Only = Item::create([
            'branch_id' => $this->branch1->id,
            'name' => 'Branch 1 Exclusive Mat',
            'item_code' => 'B1-MAT',
            'sell_price' => 500,
            'mrp' => 600,
            'allow_negative_stock' => true,
            'status' => true,
        ]);
        $b2Only = Item::create([
            'branch_id' => $this->branch2->id,
            'name' => 'Branch 2 Exclusive Cover',
            'item_code' => 'B2-COV',
            'sell_price' => 900,
            'mrp' => 1000,
            'allow_negative_stock' => true,
            'status' => true,
        ]);

        // Master Items Index isolation
        $idx1 = $this->withSession(['active_branch_id' => $this->branch1->id])->get(route('master.items.index'));
        $idx1->assertOk()->assertSee('Branch 1 Exclusive Mat')->assertDontSee('Branch 2 Exclusive Cover');

        $idx2 = $this->withSession(['active_branch_id' => $this->branch2->id])->get(route('master.items.index'));
        $idx2->assertOk()->assertSee('Branch 2 Exclusive Cover')->assertDontSee('Branch 1 Exclusive Mat');

        // POS / Sales item-list isolation
        $posList1 = $this->withSession(['active_branch_id' => $this->branch1->id])
            ->getJson(route('sales.sales-bills.item-list', ['search' => 'Exclusive']));
        $posList1->assertOk();
        $ids1 = collect($posList1->json('items'))->pluck('id')->all();
        $this->assertContains($b1Only->id, $ids1);
        $this->assertNotContains($b2Only->id, $ids1);

        $posList2 = $this->withSession(['active_branch_id' => $this->branch2->id])
            ->getJson(route('sales.sales-bills.item-list', ['search' => 'Exclusive']));
        $posList2->assertOk();
        $ids2 = collect($posList2->json('items'))->pluck('id')->all();
        $this->assertContains($b2Only->id, $ids2);
        $this->assertNotContains($b1Only->id, $ids2);

        // Purchase item-list isolation
        $purList1 = $this->withSession(['active_branch_id' => $this->branch1->id])
            ->getJson(route('purchase.purchase-invoices.item-list', ['search' => 'Exclusive']));
        $purList1->assertOk();
        $pIds1 = collect($purList1->json('items'))->pluck('id')->all();
        $this->assertContains($b1Only->id, $pIds1);
        $this->assertNotContains($b2Only->id, $pIds1);
    }

    public function test_suppliers_customers_and_ledgers_are_isolated_per_branch(): void
    {
        $this->actingAs($this->admin);

        $sup1 = Supplier::create([
            'branch_id' => $this->branch1->id,
            'name' => 'Ramdev Supplier Alpha',
            'status' => true,
        ]);
        $sup2 = Supplier::create([
            'branch_id' => $this->branch2->id,
            'name' => 'Shri Ramdev Supplier Beta',
            'status' => true,
        ]);

        $cust1 = Customer::create([
            'branch_id' => $this->branch1->id,
            'name' => 'Ramdev Customer One',
            'mobile' => '9876500001',
            'status' => true,
        ]);
        $cust2 = Customer::create([
            'branch_id' => $this->branch2->id,
            'name' => 'Shri Ramdev Customer Two',
            'mobile' => '9876500002',
            'status' => true,
        ]);

        // Ledgers inherit branch_id automatically
        $this->assertEquals($this->branch1->id, Ledger::where('supplier_id', $sup1->id)->value('branch_id'));
        $this->assertEquals($this->branch2->id, Ledger::where('supplier_id', $sup2->id)->value('branch_id'));
        $this->assertEquals($this->branch1->id, Ledger::where('customer_id', $cust1->id)->value('branch_id'));
        $this->assertEquals($this->branch2->id, Ledger::where('customer_id', $cust2->id)->value('branch_id'));

        // Supplier index isolation
        $this->withSession(['active_branch_id' => $this->branch1->id])
            ->get(route('master.suppliers.index'))
            ->assertOk()
            ->assertSee('Ramdev Supplier Alpha')
            ->assertDontSee('Shri Ramdev Supplier Beta');

        $this->withSession(['active_branch_id' => $this->branch2->id])
            ->get(route('master.suppliers.index'))
            ->assertOk()
            ->assertSee('Shri Ramdev Supplier Beta')
            ->assertDontSee('Ramdev Supplier Alpha');

        // Customer index & POS search isolation
        $this->withSession(['active_branch_id' => $this->branch1->id])
            ->get(route('master.customers.index'))
            ->assertOk()
            ->assertSee('Ramdev Customer One')
            ->assertDontSee('Shri Ramdev Customer Two');

        $custSearch2 = $this->withSession(['active_branch_id' => $this->branch2->id])
            ->getJson(route('sales.sales-bills.customer-search', ['q' => 'Customer']));
        $custSearch2->assertOk();
        $cIds2 = collect($custSearch2->json('results'))->pluck('id')->all();
        $this->assertContains($cust2->id, $cIds2);
        $this->assertNotContains($cust1->id, $cIds2);
    }

    public function test_sales_quick_item_creates_branch_scoped_negative_stock_item(): void
    {
        $this->actingAs($this->admin);

        $res = $this->withSession(['active_branch_id' => $this->branch2->id])
            ->postJson(route('sales.sales-bills.quick-item'), [
                'name' => 'Urgent Local Bumper Guard',
                'sell_price' => 450,
            ]);

        $res->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('item.name', 'Urgent Local Bumper Guard')
            ->assertJsonPath('item.allow_negative_stock', true);

        $created = Item::find($res->json('item.id'));
        $this->assertNotNull($created);
        $this->assertEquals($this->branch2->id, $created->branch_id);
        $this->assertTrue((bool) $created->allow_negative_stock);
    }
}
