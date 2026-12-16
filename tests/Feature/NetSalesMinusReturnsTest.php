<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\SalesBill;
use App\Models\SalesReturn;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class NetSalesMinusReturnsTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_and_sales_summary_and_gst_hub_subtract_sales_returns(): void
    {
        $this->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class]);
        User::factory()->create();
        $user = User::factory()->create();
        $user->assignRole('Owner');
        $this->actingAs($user);

        $branch = Branch::create([
            'name' => 'Urban Pets Motera',
            'state' => 'Gujarat',
            'gst_no' => '24AAECU0338G1ZN',
            'address_line1' => 'Main Road',
            'city' => 'Ahmedabad',
            'postal_code' => '380015',
            'status' => true,
        ]);

        $customer = Customer::create([
            'name' => 'Test Customer',
            'state' => 'Gujarat',
            'status' => true,
        ]);

        $today = now()->format('Y-m-d');

        $bill = SalesBill::create([
            'bill_number' => 'SI02/2627/990001',
            'bill_date' => $today,
            'customer_id' => $customer->id,
            'branch_id' => $branch->id,
            'total_qty' => 1,
            'total_gst' => 180.00,
            'total' => 1180.00,
            'status' => 'Completed',
        ]);

        SalesReturn::create([
            'return_number' => 'CN02/2627/990001',
            'return_date' => $today,
            'sales_bill_id' => $bill->id,
            'customer_id' => $customer->id,
            'branch_id' => $branch->id,
            'return_mode' => 'Cash',
            'total_qty' => 1,
            'total_gst' => 18.00,
            'total' => 180.00,
            'status' => 'Posted',
        ]);

        // 1. Dashboard KPIs: 1180 - 180 = 1000
        $home = $this->withSession(['active_branch_id' => $branch->id])->get(route('home'))->assertOk();
        $this->assertEquals(1000.00, $home->viewData('todaySales'));
        $this->assertEquals(1000.00, $home->viewData('monthSales'));
        $this->assertEquals(180.00, $home->viewData('monthReturns'));

        // 2. Sales Summary Report: 1180 - 180 = 1000
        $summary = $this->get(route('reports.sales-summary', [
            'from_date' => $today,
            'to_date' => $today,
            'branch_id' => $branch->id,
        ]))->assertOk();
        $this->assertEquals(1000.00, $summary->viewData('totals')->bill_amount);

        // 3. GST Hub top summary cards: Tax 180 - 18 = 162, Taxable 1000 - 162 = 838
        $gst = $this->get(route('tools.integrations-gst', [
            'from_date' => $today,
            'to_date' => $today,
        ]))->assertOk();
        $this->assertEquals(162.00, $gst->viewData('gstr1TaxCollected'));
        $this->assertEquals(838.00, $gst->viewData('gstr1Taxable'));
    }
}
