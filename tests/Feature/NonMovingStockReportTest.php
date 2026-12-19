<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Brand;
use App\Models\Customer;
use App\Models\Item;
use App\Models\ItemCategory;
use App\Models\ItemCategoryValue;
use App\Models\ItemStock;
use App\Models\SalesBill;
use App\Models\SalesBillItem;
use App\Models\StockLedger;
use App\Models\Supplier;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class NonMovingStockReportTest extends TestCase
{
    use RefreshDatabase;

    private function seedReportFixtures(): array
    {
        $motera = Branch::create(['name' => 'Motera', 'erp_code' => 'MOT', 'status' => true]);
        $satellite = Branch::create(['name' => 'Satellite', 'erp_code' => 'SAT', 'status' => true]);

        $owner = User::factory()->create(['branch_id' => $motera->id]);
        $owner->assignRole('Owner');

        $staffRole = Role::firstOrCreate(['name' => 'Staff', 'guard_name' => 'web']);
        $viewPerm = Permission::firstOrCreate(['name' => 'reports-non-moving-stock.view', 'guard_name' => 'web']);
        $staffRole->givePermissionTo($viewPerm);

        $staffMotera = User::factory()->create(['branch_id' => $motera->id]);
        $staffMotera->assignRole('Staff');

        $categoryDef = ItemCategory::firstOrCreate(['name' => 'CATEGORY']);
        $catFood = ItemCategoryValue::create(['item_category_id' => $categoryDef->id, 'name' => 'Dog Food']);
        $catAcc = ItemCategoryValue::create(['item_category_id' => $categoryDef->id, 'name' => 'Accessories']);

        $brandRc = Brand::create(['name' => 'Royal Canin']);
        $brandTrixie = Brand::create(['name' => 'Trixie']);
        $supplier = Supplier::create(['name' => 'Pet Supply Co', 'state' => 'Gujarat']);
        $customer = Customer::create(['name' => 'Walk-in Guest', 'mobile' => '9999988888', 'branch_id' => $motera->id]);

        // 1. Dead stock (> 180 days: 200 days ago), cost = 600, qty = 10 => value = 6000
        $itemDead = Item::create([
            'item_code'         => 'DH-XL-001',
            'name'              => 'Dog Harness XL',
            'brand_id'          => $brandTrixie->id,
            'category_value_id' => $catAcc->id,
            'supplier_id'       => $supplier->id,
            'cost_price'        => 600,
            'sell_price'        => 900,
            'product_type'      => 'Standard',
        ]);
        ItemStock::create(['item_id' => $itemDead->id, 'branch_id' => $satellite->id, 'quantity' => 10, 'cost_price' => 600, 'sell_price' => 900]);

        $deadBill = SalesBill::create([
            'bill_number' => 'POS-DEAD-1',
            'bill_date'   => Carbon::today()->subDays(200),
            'customer_id' => $customer->id,
            'branch_id'   => $satellite->id,
            'user_id'     => $owner->id,
            'status'      => 'Posted',
            'total'       => 900,
        ]);
        SalesBillItem::create(['sales_bill_id' => $deadBill->id, 'item_id' => $itemDead->id, 'qty' => 1, 'sell_price' => 900, 'net_amount' => 900]);

        // 2. Active stock (0-30 days: 5 days ago), cost = 1000, qty = 5 => value = 5000
        $itemActive = Item::create([
            'item_code'         => 'RC-MAX-4',
            'name'              => 'Royal Canin Maxi 4kg',
            'brand_id'          => $brandRc->id,
            'category_value_id' => $catFood->id,
            'supplier_id'       => $supplier->id,
            'cost_price'        => 1000,
            'sell_price'        => 1400,
            'product_type'      => 'Standard',
        ]);
        ItemStock::create(['item_id' => $itemActive->id, 'branch_id' => $motera->id, 'quantity' => 5, 'cost_price' => 1000, 'sell_price' => 1400]);

        $activeBill = SalesBill::create([
            'bill_number' => 'POS-ACT-1',
            'bill_date'   => Carbon::today()->subDays(5),
            'customer_id' => $customer->id,
            'branch_id'   => $motera->id,
            'user_id'     => $owner->id,
            'status'      => 'Posted',
            'total'       => 1400,
        ]);
        SalesBillItem::create(['sales_bill_id' => $activeBill->id, 'item_id' => $itemActive->id, 'qty' => 1, 'sell_price' => 1400, 'net_amount' => 1400]);

        // Cancelled bill AFTER active bill must NOT make it active if older, or override
        $cancelledBill = SalesBill::create([
            'bill_number' => 'POS-CAN-1',
            'bill_date'   => Carbon::today(),
            'customer_id' => $customer->id,
            'branch_id'   => $satellite->id,
            'user_id'     => $owner->id,
            'status'      => 'Cancelled',
            'total'       => 900,
        ]);
        SalesBillItem::create(['sales_bill_id' => $cancelledBill->id, 'item_id' => $itemDead->id, 'qty' => 1, 'sell_price' => 900, 'net_amount' => 900]);

        // 3. Never Sold stock at Motera, cost = 120, qty = 20 => value = 2400
        $itemNever = Item::create([
            'item_code'         => 'BWL-SS',
            'name'              => 'Steel Feeding Bowl (S)',
            'brand_id'          => $brandTrixie->id,
            'category_value_id' => $catAcc->id,
            'supplier_id'       => $supplier->id,
            'cost_price'        => 120,
            'sell_price'        => 220,
            'product_type'      => 'Standard',
        ]);
        ItemStock::create(['item_id' => $itemNever->id, 'branch_id' => $motera->id, 'quantity' => 20, 'cost_price' => 120, 'sell_price' => 220]);

        // 4. Zero stock item (hidden when only_in_stock=1, visible when only_in_stock=0)
        $itemZero = Item::create([
            'item_code'    => 'ZERO-1',
            'name'         => 'Out Of Stock Toy',
            'cost_price'   => 200,
            'sell_price'   => 300,
            'product_type' => 'Standard',
        ]);
        ItemStock::create(['item_id' => $itemZero->id, 'branch_id' => $motera->id, 'quantity' => 0, 'cost_price' => 200, 'sell_price' => 300]);

        // 5. Service item (must be excluded)
        $serviceItem = Item::create([
            'item_code'    => 'SRV-01',
            'name'         => 'Grooming Bath Service',
            'cost_price'   => 500,
            'sell_price'   => 800,
            'product_type' => 'Service',
        ]);
        ItemStock::create(['item_id' => $serviceItem->id, 'branch_id' => $motera->id, 'quantity' => 10, 'cost_price' => 500, 'sell_price' => 800]);

        return [$motera, $satellite, $owner, $staffMotera, $catFood, $catAcc, $brandTrixie, $itemActive];
    }

    public function test_non_moving_stock_report_calculates_buckets_valuation_excludes_services_and_supports_filters(): void
    {
        [$motera, $satellite, $owner, , , $catAcc, $brandTrixie] = $this->seedReportFixtures();

        $resp = $this->actingAs($owner)->get(route('reports.non-moving-stock', ['branch_id' => 'all']));
        $resp->assertOk();
        $resp->assertSee('Non-Moving Stock Report');
        $resp->assertSee('Dog Harness XL');
        $resp->assertSee('Royal Canin Maxi 4kg');
        $resp->assertSee('Steel Feeding Bowl (S)');
        $resp->assertDontSee('Out Of Stock Toy');
        $resp->assertDontSee('Grooming Bath Service');
        $resp->assertSee('200 days');
        $resp->assertSee('5 days');

        // Total stock = 10 + 5 + 20 = 35 qty; Value = 6000 + 5000 + 2400 = 13400
        $resp->assertViewHas('overallSummary', function (array $sum): bool {
            return (int) $sum['count'] === 3
                && (float) $sum['qty'] === 35.0
                && (float) $sum['value'] === 13400.0;
        });

        $resp->assertViewHas('bucketSummary', function (array $buckets): bool {
            return (float) $buckets['0_30']['value'] === 5000.0
                && (float) $buckets['gt_180']['value'] === 6000.0
                && (float) $buckets['never_sold']['value'] === 2400.0;
        });

        // Bucket filter (> 180 days) shows only Dog Harness XL
        $deadResp = $this->actingAs($owner)->get(route('reports.non-moving-stock', ['branch_id' => 'all', 'bucket' => 'gt_180']));
        $deadResp->assertOk();
        $deadResp->assertSee('Dog Harness XL');
        $deadResp->assertDontSee('Royal Canin Maxi 4kg');
        $deadResp->assertDontSee('Steel Feeding Bowl (S)');

        // only_in_stock=0 brings in Out Of Stock Toy
        $zeroResp = $this->actingAs($owner)->get(route('reports.non-moving-stock', ['branch_id' => 'all', 'only_in_stock' => '0']));
        $zeroResp->assertOk();
        $zeroResp->assertSee('Out Of Stock Toy');

        // Brand & Category filters work
        $filterResp = $this->actingAs($owner)->get(route('reports.non-moving-stock', [
            'brand_id'          => $brandTrixie->id,
            'category_value_id' => $catAcc->id,
            'branch_id'         => $satellite->id,
        ]));
        $filterResp->assertOk();
        $filterResp->assertSee('Dog Harness XL');
        $filterResp->assertDontSee('Steel Feeding Bowl (S)');

        // Category Summary tab renders aggregated category breakdown
        $catView = $this->actingAs($owner)->get(route('reports.non-moving-stock', ['branch_id' => 'all', 'view' => 'category']));
        $catView->assertOk();
        $catView->assertSee('Accessories');
        $catView->assertSee('Dog Food');
        $catView->assertViewHas('categoryRows', fn ($rows): bool => $rows->count() === 2);
    }

    public function test_non_moving_stock_historical_as_on_date_and_exports_and_permissions(): void
    {
        [$motera, , $owner, $staffMotera, , , , $itemActive] = $this->seedReportFixtures();

        // Suppose 3 units of itemActive came in AFTER yesterday (so yesterday stock was 2, not 5)
        StockLedger::create([
            'item_id'       => $itemActive->id,
            'branch_id'     => $motera->id,
            'movement_type' => 'PURCHASE_RECEIPT',
            'qty_in'        => 3,
            'qty_out'       => 0,
            'unit_cost'     => 1000,
            'document_date' => Carbon::today()->toDateString(),
            'posted_at'     => now(),
        ]);

        $yesterday = Carbon::yesterday()->format('Y-m-d');
        $histResp = $this->actingAs($owner)->get(route('reports.non-moving-stock', [
            'branch_id'  => 'all',
            'as_on_date' => $yesterday,
            'search'     => 'RC-MAX-4',
        ]));
        $histResp->assertOk();
        $histResp->assertViewHas('isHistoricalAsOn', true);
        // Yesterday qty = 5 - 3 = 2 => value = 2000
        $histResp->assertViewHas('overallSummary', fn (array $sum): bool => (float) $sum['qty'] === 2.0 && (float) $sum['value'] === 2000.0);

        // Excel / CSV / PDF exports succeed for Owner
        $xlsxResp = $this->actingAs($owner)->get(route('reports.non-moving-stock', ['branch_id' => 'all', 'export' => 'excel']));
        $xlsxResp->assertOk();
        $this->assertStringContainsString(
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            (string) $xlsxResp->headers->get('content-type')
        );

        $csvResp = $this->actingAs($owner)->get(route('reports.non-moving-stock', ['branch_id' => 'all', 'export' => 'csv']));
        $csvResp->assertOk();
        $this->assertStringContainsString('text/csv', (string) $csvResp->headers->get('content-type'));

        $pdfResp = $this->actingAs($owner)->get(route('reports.non-moving-stock', ['branch_id' => 'all', 'export' => 'pdf']));
        $pdfResp->assertOk();
        $pdfResp->assertSee('Non-Moving Stock Report');

        // Staff scoped to Motera (cannot see Satellite Dog Harness XL even with branch_id=all) and blocked from export
        $staffResp = $this->actingAs($staffMotera)->get(route('reports.non-moving-stock', ['branch_id' => 'all']));
        $staffResp->assertOk();
        $staffResp->assertSee('Royal Canin Maxi 4kg');
        $staffResp->assertDontSee('Dog Harness XL');
        $staffResp->assertDontSee('Export Excel');

        $this->actingAs($staffMotera)
            ->get(route('reports.non-moving-stock', ['export' => 'excel']))
            ->assertForbidden();
    }
}
