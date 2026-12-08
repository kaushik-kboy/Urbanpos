<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Item;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PurchaseInvoiceSearchAndFilterTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Branch $branchA;

    private Branch $branchB;

    private Supplier $supplier;

    private Item $itemTarget;

    private Item $itemOther;

    private Item $itemInactive;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'Owner', 'guard_name' => 'web']);

        $this->branchA = Branch::create(['name' => 'Motera', 'status' => true]);
        $this->branchB = Branch::create(['name' => 'Satellite', 'status' => true]);
        $this->supplier = Supplier::create(['name' => 'Mahima Enterprise', 'phone' => '9999900001', 'status' => true]);

        $this->itemTarget = Item::create([
            'item_code' => '12333',
            'ean_upc_code' => '8010276041005',
            'part_number' => 'OEM-VF-12',
            'alias' => 'Fish Obesity 12kg',
            'name' => 'Vet Life Dog Fish Obesity 12kg',
            'cost_price' => 9146.44,
            'sell_price' => 14990,
            'mrp' => 14990,
            'status' => true,
        ]);

        $this->itemOther = Item::create([
            'item_code' => '7118',
            'ean_upc_code' => '8010276099999',
            'part_number' => 'OEM-ND-25',
            'name' => 'N and D Dog Ocean Adult 2.5kg',
            'cost_price' => 2166.10,
            'sell_price' => 3000,
            'mrp' => 3000,
            'status' => true,
        ]);

        $this->itemInactive = Item::create([
            'item_code' => '99001',
            'ean_upc_code' => '8909900100001',
            'name' => 'Legacy Discontinued Toy',
            'cost_price' => 100,
            'sell_price' => 150,
            'mrp' => 150,
            'status' => false,
        ]);

        $this->owner = User::factory()->create(['branch_id' => $this->branchA->id]);
        $this->owner->assignRole('Owner');
    }

    private function makeInvoice(array $headerOverrides, array $items): PurchaseInvoice
    {
        $pi = PurchaseInvoice::create(array_merge([
            'branch_id' => $this->branchA->id,
            'supplier_id' => $this->supplier->id,
            'invoice_date' => '2026-11-24',
            'purchase_type' => 'Local',
            'total' => 1000,
            'status' => 'Posted',
        ], $headerOverrides));

        foreach ($items as $itemData) {
            $pi->items()->create(array_merge([
                'qty' => 1,
                'free_qty' => 0,
                'cost_price' => 100,
                'sell_price' => 150,
                'mrp' => 150,
                'net_amount' => 100,
            ], $itemData));
        }

        return $pi;
    }

    public function test_search_finds_invoices_by_item_code_barcode_name_part_alias_and_po_without_duplicates_or_barcode_substring_false_positives(): void
    {
        $po = PurchaseOrder::create([
            'po_number' => 'PO-MTR-077',
            'po_date' => '2026-11-20',
            'supplier_id' => $this->supplier->id,
            'branch_id' => $this->branchA->id,
            'status' => 'Open',
            'total_amount' => 5000,
        ]);

        $invTarget = $this->makeInvoice([
            'branch_id' => $this->branchB->id,
            'invoice_number' => 'PI01/2627/000106',
            'grn_number' => 'GRN01/2627/00106',
            'supplier_inv_no' => 'A002577',
            'purchase_order_id' => $po->id,
            'total' => 31766.00,
        ], [
            ['item_id' => $this->itemTarget->id, 'net_amount' => 10792.80],
            ['item_id' => $this->itemOther->id, 'net_amount' => 2556.00],
        ]);

        $invOtherOnly = $this->makeInvoice([
            'branch_id' => $this->branchA->id,
            'invoice_number' => 'PI02/2627/000105',
            'grn_number' => 'GRN02/2627/00105',
            'supplier_inv_no' => 'SUP-999',
            'total' => 2556.00,
        ], [
            ['item_id' => $this->itemOther->id, 'net_amount' => 2556.00],
        ]);

        $invInactive = $this->makeInvoice([
            'branch_id' => $this->branchA->id,
            'invoice_number' => 'PI02/2627/000080',
            'grn_number' => 'GRN02/2627/00080',
            'supplier_inv_no' => 'OLD-123',
            'total' => 100.00,
        ], [
            ['item_id' => $this->itemInactive->id, 'net_amount' => 100.00],
        ]);

        $searchIds = fn (string $term) => $this->actingAs($this->owner)
            ->withSession(['active_branch_id' => 'all'])
            ->get(route('purchase.purchase-invoices.index', ['search' => $term, 'branch_id' => 'all']))
            ->assertOk()
            ->viewData('purchaseInvoices')
            ->pluck('id')
            ->all();

        // Exact & prefix item_code
        $this->assertSame([$invTarget->id], $searchIds('12333'));
        $this->assertSame([$invTarget->id], $searchIds('1233'));

        // Exact & prefix barcode (ean_upc_code)
        $this->assertSame([$invTarget->id], $searchIds('8010276041005'));
        $this->assertSame([$invOtherOnly->id, $invTarget->id], $searchIds('801027'));

        // Middle of 13-digit barcode must NOT false-positive match
        $this->assertSame([], $searchIds('02760'));

        // Single-word & multi-token item name search (non-adjacent words)
        $this->assertSame([$invTarget->id], $searchIds('Vet Life'));
        $this->assertSame([$invTarget->id], $searchIds('Vet Life 12kg'));

        // Part number & alias
        $this->assertSame([$invTarget->id], $searchIds('OEM-VF-12'));
        $this->assertSame([$invTarget->id], $searchIds('Fish Obesity'));

        // Purchase Order number
        $this->assertSame([$invTarget->id], $searchIds('PO-MTR-077'));

        // Multi-line match deduplication: both itemTarget & itemOther match 'kg' in invTarget -> still returns once
        $multiLineResp = $this->actingAs($this->owner)
            ->withSession(['active_branch_id' => 'all'])
            ->get(route('purchase.purchase-invoices.index', ['search' => 'kg', 'branch_id' => 'all']));
        $multiLineResp->assertOk();
        $paginator = $multiLineResp->viewData('purchaseInvoices');
        $this->assertSame(2, $paginator->total());
        $this->assertCount(2, $paginator->items());

        // Inactive item historical bill is still discoverable
        $this->assertSame([$invInactive->id], $searchIds('99001'));

        // Matched item badge appears when searching by item code
        $badgeResp = $this->actingAs($this->owner)
            ->withSession(['active_branch_id' => 'all'])
            ->get(route('purchase.purchase-invoices.index', ['search' => '12333', 'branch_id' => 'all']));
        $badgeResp->assertOk();
        $badgeResp->assertSee('[12333]', false);
        $badgeResp->assertSee('Vet Life Dog Fish Obesity 12kg', false);
    }

    public function test_index_leaves_dates_blank_syncs_active_branch_and_handles_total_and_legacy_final_amount_sorting(): void
    {
        $invA = $this->makeInvoice([
            'branch_id' => $this->branchA->id,
            'invoice_number' => 'PI01/2627/000001',
            'grn_number' => 'GRN01/2627/00001',
            'total' => 500,
        ], [['item_id' => $this->itemOther->id]]);

        $invB = $this->makeInvoice([
            'branch_id' => $this->branchB->id,
            'invoice_number' => 'PI02/2627/000002',
            'grn_number' => 'GRN02/2627/00002',
            'total' => 2500,
        ], [['item_id' => $this->itemTarget->id]]);

        // Active branch synced into dropdown & dates are not pre-filled with today
        $respBranch = $this->actingAs($this->owner)
            ->withSession(['active_branch_id' => $this->branchB->id])
            ->get(route('purchase.purchase-invoices.index'));
        $respBranch->assertOk();
        $this->assertSame([$invB->id], $respBranch->viewData('purchaseInvoices')->pluck('id')->all());
        $this->assertSame($this->branchB->id, $respBranch->viewData('effectiveBranchId'));
        $respBranch->assertDontSee('value="'.now()->format('Y-m-d').'"', false);
        $respBranch->assertSee('<option value="'.$this->branchB->id.'" selected>', false);

        // Both 'total' and legacy 'final_amount' sort keys map cleanly to 'total' without 500 SQL error
        foreach (['total', 'final_amount'] as $sortKey) {
            $sortResp = $this->actingAs($this->owner)
                ->withSession(['active_branch_id' => 'all'])
                ->get(route('purchase.purchase-invoices.index', [
                    'branch_id' => 'all',
                    'sort' => $sortKey,
                    'direction' => 'desc',
                ]));
            $sortResp->assertOk();
            $this->assertSame([$invB->id, $invA->id], $sortResp->viewData('purchaseInvoices')->pluck('id')->all());
        }
    }
}
