<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Item;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ServiceItemPosStockTest extends TestCase
{
    use RefreshDatabase;

    public function test_service_item_passes_verify_stock_with_zero_inventory_and_auto_enables_negative_stock(): void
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

        // Creating a Service item automatically sets allow_negative_stock = true
        $service = Item::create([
            'item_code' => '10424',
            'name' => 'Labrador Retriever Deluxe Spa',
            'product_type' => 'Service',
            'cost_price' => 1,
            'landing_cost' => 1,
            'sell_price' => 1100,
            'mrp' => 1100,
            'status' => true,
        ]);
        $this->assertTrue((bool) $service->allow_negative_stock);

        // Even if a legacy DB row has allow_negative_stock = 0 and 0 stock, verify-stock must allow Service items
        DB::table('items')->where('id', $service->id)->update(['allow_negative_stock' => 0]);

        $resp = $this->postJson('/sales/sales-bills/verify-stock', [
            'branch_id' => $branch->id,
            'items' => [
                ['item_id' => $service->id, 'qty' => 1],
            ],
        ]);

        $resp->assertOk()->assertJson(['success' => true]);
    }
}
