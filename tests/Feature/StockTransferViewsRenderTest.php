<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Item;
use App\Models\StockTransfer;
use App\Models\User;
use App\Services\Inventory\StockLedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Confirms the actual Blade views render (200, no view-compile errors) — the other
 * Phase 3 tests only exercise POST endpoints, never GET, so a broken view could pass
 * everything else and still 500 for a real user.
 */
class StockTransferViewsRenderTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $user = User::factory()->create();
        $user->assignRole('Owner'); // Phase 4: store/create routes are now permission-gated.
        $this->actingAs($user);
    }

    public function test_index_create_and_pending_receipt_views_render(): void
    {
        $this->get(route('inventory.stock-transfers.index'))->assertOk();
        $this->get(route('inventory.stock-transfers.create'))
            ->assertOk()
            ->assertSee('id="st-main-save-btn"', false)
            ->assertSee('Save &amp; Dispatch Transfer', false);
        $this->get(route('inventory.stock-transfers.pending-receipt'))->assertOk();
        $this->get('/sales/aux/transfer-out-approval')->assertRedirect(route('inventory.stock-transfers.index', ['status' => 'Requested']));
        $this->get('/purchase/aux/transfer-in-touch')->assertRedirect(route('inventory.stock-transfers.pending-receipt'));
    }

    public function test_show_and_receive_views_render(): void
    {
        $branchA = Branch::create(['name' => 'View Test Branch A']);
        $branchB = Branch::create(['name' => 'View Test Branch B']);
        $item = Item::create(['name' => 'View Test Item']);

        app(StockLedgerService::class)->post(
            itemId: $item->id,
            branchId: $branchA->id,
            movementType: 'OPENING',
            qtyDelta: 5,
            unitCost: 20,
            referenceType: null,
            referenceId: null,
            documentDate: '2026-09-01',
        );

        $this->post(route('inventory.stock-transfers.store'), [
            'transfer_date' => '2026-09-13',
            'from_branch_id' => $branchA->id,
            'to_branch_id' => $branchB->id,
            'items' => [['item_id' => $item->id, 'qty' => 1]],
        ]);
        $transfer = StockTransfer::latest('id')->first();

        $receiveUrl = route('inventory.stock-transfers.receive-form', $transfer);

        $this->get(route('inventory.stock-transfers.show', $transfer))
            ->assertOk()
            ->assertSee('Receive / Confirm Receipt', false)
            ->assertSee($receiveUrl, false);

        $this->get($receiveUrl)
            ->assertOk()
            ->assertSee('Save & Confirm Receipt', false);

        // Source-branch manager cannot receive destination branch transfer; destination manager can.
        $sourceMgr = User::factory()->create(['branch_id' => $branchA->id]);
        $sourceMgr->assignRole('Manager');
        $this->actingAs($sourceMgr)
            ->get(route('inventory.stock-transfers.show', $transfer))
            ->assertOk()
            ->assertDontSee('Receive / Confirm Receipt', false);

        $destMgr = User::factory()->create(['branch_id' => $branchB->id]);
        $destMgr->assignRole('Manager');
        $this->actingAs($destMgr)
            ->get(route('inventory.stock-transfers.show', $transfer))
            ->assertOk()
            ->assertSee('Receive / Confirm Receipt', false)
            ->assertSee($receiveUrl, false)
            ->assertSee('Branch Available', false)
            ->assertDontSee('Edit / Adjust Qty', false);
    }

    public function test_stock_transfer_edit_adjusts_dispatched_and_requested_quantities_with_live_available_stock(): void
    {
        $branchA = Branch::create(['name' => 'Edit Source Branch']);
        $branchB = Branch::create(['name' => 'Edit Dest Branch']);
        $item = Item::create([
            'name' => 'Editable Transfer Item',
            'item_code' => 'EDIT-900',
            'cost_price' => 50,
            'sell_price' => 80,
            'mrp' => 100,
            'status' => true,
        ]);

        app(StockLedgerService::class)->post(
            itemId: $item->id,
            branchId: $branchA->id,
            movementType: 'OPENING',
            qtyDelta: 10,
            unitCost: 50,
            referenceType: null,
            referenceId: null,
            documentDate: '2026-09-01',
        );

        // Give branch B 3 units too so "My Branch" indicator can be verified
        app(StockLedgerService::class)->post(
            itemId: $item->id,
            branchId: $branchB->id,
            movementType: 'OPENING',
            qtyDelta: 3,
            unitCost: 50,
            referenceType: null,
            referenceId: null,
            documentDate: '2026-09-01',
        );

        // 1. Dispatched transfer with qty=4 (shelf stock at branchA becomes 6)
        $this->post(route('inventory.stock-transfers.store'), [
            'transfer_date' => '2026-09-13',
            'from_branch_id' => $branchA->id,
            'to_branch_id' => $branchB->id,
            'items' => [['item_id' => $item->id, 'qty' => 4]],
        ])->assertRedirect(route('inventory.stock-transfers.index'));

        $transfer = StockTransfer::latest('id')->first();
        $this->assertEquals(6, (float) \App\Models\ItemStock::where('item_id', $item->id)->where('branch_id', $branchA->id)->value('quantity'));

        // Index shows Edit link
        $this->get(route('inventory.stock-transfers.index', ['from_branch_id' => $branchA->id]))
            ->assertOk()
            ->assertSee(route('inventory.stock-transfers.edit', $transfer), false);

        // Show page shows Branch Available (6 at source) + My Branch (3 for destMgr) + Edit button for sourceMgr
        $sourceMgr = User::factory()->create(['branch_id' => $branchA->id]);
        $sourceMgr->assignRole('Manager');
        $destMgr = User::factory()->create(['branch_id' => $branchB->id]);
        $destMgr->assignRole('Manager');

        $this->actingAs($sourceMgr)
            ->get(route('inventory.stock-transfers.show', $transfer))
            ->assertOk()
            ->assertSee('Branch Available', false)
            ->assertSee(route('inventory.stock-transfers.edit', $transfer), false);

        $this->actingAs($destMgr)
            ->get(route('inventory.stock-transfers.show', $transfer))
            ->assertOk()
            ->assertSee('My Branch: 3', false);

        // Destination branch user cannot GET edit or PUT update on source branch transfer
        $this->actingAs($destMgr)->get(route('inventory.stock-transfers.edit', $transfer))->assertStatus(403);
        $this->actingAs($destMgr)->put(route('inventory.stock-transfers.update', $transfer), [
            'transfer_date' => '2026-09-13',
            'from_branch_id' => $branchA->id,
            'to_branch_id' => $branchB->id,
            'items' => [['item_id' => $item->id, 'qty' => 2]],
        ])->assertStatus(403);

        // Edit page for Dispatched shows + / - stepper buttons and restored available pool (6 + 4 = 10)
        $this->actingAs($sourceMgr)
            ->get(route('inventory.stock-transfers.edit', $transfer))
            ->assertOk()
            ->assertSee('st-qty-dec', false)
            ->assertSee('st-qty-inc', false)
            ->assertSee('name="items[0][available_qty]" class="form-control form-control-sm item-available text-right bg-light" value="10"', false)
            ->assertSee('Save Changes', false);

        // Lookup API with edit_transfer_id also reports 10 available
        $this->actingAs($sourceMgr)
            ->getJson(route('inventory.stock-transfers.item-by-code', [
                'code' => 'EDIT-900',
                'from_branch_id' => $branchA->id,
                'edit_transfer_id' => $transfer->id,
            ]))
            ->assertOk()
            ->assertJsonPath('found', true)
            ->assertJsonPath('item.available_qty', 10);

        // Adjust qty UP (+3 -> total 7): source stock becomes 10 - 7 = 3
        $this->actingAs($sourceMgr)
            ->put(route('inventory.stock-transfers.update', $transfer), [
                'transfer_date' => '2026-09-13',
                'from_branch_id' => $branchA->id,
                'to_branch_id' => $branchB->id,
                'items' => [['item_id' => $item->id, 'qty' => 7]],
            ])
            ->assertRedirect(route('inventory.stock-transfers.show', $transfer));

        $transfer->refresh();
        $this->assertEquals('Dispatched', $transfer->status);
        $this->assertEquals(7, (float) $transfer->total_qty);
        $this->assertEquals(3, (float) \App\Models\ItemStock::where('item_id', $item->id)->where('branch_id', $branchA->id)->value('quantity'));

        // Adjust qty DOWN (7 -> 2): source stock restores to 10 - 2 = 8
        $this->actingAs($sourceMgr)
            ->put(route('inventory.stock-transfers.update', $transfer), [
                'transfer_date' => '2026-09-13',
                'from_branch_id' => $branchA->id,
                'to_branch_id' => $branchB->id,
                'items' => [['item_id' => $item->id, 'qty' => 2]],
            ])
            ->assertRedirect(route('inventory.stock-transfers.show', $transfer));

        $this->assertEquals(8, (float) \App\Models\ItemStock::where('item_id', $item->id)->where('branch_id', $branchA->id)->value('quantity'));

        // Exceeding available pool (8 + 2 = 10 -> trying 11) must fail validation without corrupting stock
        $this->actingAs($sourceMgr)
            ->put(route('inventory.stock-transfers.update', $transfer), [
                'transfer_date' => '2026-09-13',
                'from_branch_id' => $branchA->id,
                'to_branch_id' => $branchB->id,
                'items' => [['item_id' => $item->id, 'qty' => 11]],
            ])
            ->assertSessionHasErrors('items');

        $this->assertEquals(8, (float) \App\Models\ItemStock::where('item_id', $item->id)->where('branch_id', $branchA->id)->value('quantity'));

        // 2. Requested transfer: Edit with save_action=save stays Requested (no deduction), then save_action=dispatch deducts stock
        $reqTransfer = StockTransfer::create([
            'transfer_number' => 'ST-REQ-EDIT-1',
            'transfer_date' => '2026-09-13',
            'from_branch_id' => $branchA->id,
            'to_branch_id' => $branchB->id,
            'status' => 'Requested',
            'total_qty' => 3,
            'total_value' => 150,
            'created_by' => $destMgr->id,
        ]);
        $reqTransfer->items()->create([
            'item_id' => $item->id,
            'qty' => 3,
            'requested_qty' => 3,
            'unit_cost' => 50,
            'sell_price' => 80,
            'mrp' => 100,
        ]);

        $this->actingAs($sourceMgr)
            ->get(route('inventory.stock-transfers.edit', $reqTransfer))
            ->assertOk()
            ->assertSee('Save Changes', false)
            ->assertSee('Save &amp; Dispatch Transfer', false);

        // Save Changes (keeps Requested)
        $this->actingAs($sourceMgr)
            ->put(route('inventory.stock-transfers.update', $reqTransfer), [
                'transfer_date' => '2026-09-13',
                'from_branch_id' => $branchA->id,
                'to_branch_id' => $branchB->id,
                'save_action' => 'save',
                'items' => [['item_id' => $item->id, 'qty' => 5]],
            ])
            ->assertRedirect(route('inventory.stock-transfers.show', $reqTransfer));

        $reqTransfer->refresh();
        $this->assertEquals('Requested', $reqTransfer->status);
        $this->assertEquals(5, (float) $reqTransfer->total_qty);
        $this->assertEquals(8, (float) \App\Models\ItemStock::where('item_id', $item->id)->where('branch_id', $branchA->id)->value('quantity'));

        // Save & Dispatch Transfer
        $this->actingAs($sourceMgr)
            ->put(route('inventory.stock-transfers.update', $reqTransfer), [
                'transfer_date' => '2026-09-13',
                'from_branch_id' => $branchA->id,
                'to_branch_id' => $branchB->id,
                'save_action' => 'dispatch',
                'items' => [['item_id' => $item->id, 'qty' => 4]],
            ])
            ->assertRedirect(route('inventory.stock-transfers.show', $reqTransfer));

        $reqTransfer->refresh();
        $this->assertEquals('Dispatched', $reqTransfer->status);
        $this->assertEquals(4, (float) $reqTransfer->total_qty);
        $this->assertEquals(4, (float) \App\Models\ItemStock::where('item_id', $item->id)->where('branch_id', $branchA->id)->value('quantity'));
    }
}
