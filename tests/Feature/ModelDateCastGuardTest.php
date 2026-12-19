<?php

namespace Tests\Feature;

use App\Models\DamageStockItem;
use App\Models\InventoryObservation;
use App\Models\OpeningStockItem;
use App\Models\PurchaseInvoiceItem;
use App\Models\PurchaseReceiptNoteItem;
use App\Models\PurchaseReturnItem;
use App\Models\SalesBillItem;
use App\Models\SalesDeliveryNoteItem;
use App\Models\SalesReturnItem;
use App\Models\StockLedger;
use App\Models\StockTransferItem;
use App\Models\StockUpdateItem;
use Carbon\Carbon;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class ModelDateCastGuardTest extends TestCase
{
    public function test_no_model_uses_plain_date_cast_for_exp_date(): void
    {
        $modelFiles = File::glob(app_path('Models/*.php'));
        $this->assertNotEmpty($modelFiles);

        $offenders = [];
        foreach ($modelFiles as $file) {
            $contents = File::get($file);
            if (preg_match("/'(exp_date|exp_date_observed)'\s*=>\s*'date'\s*[,\\n\\r]/", $contents)) {
                $offenders[] = basename($file);
            }
        }

        $this->assertSame(
            [],
            $offenders,
            'Models must cast exp_date as date:Y-m-d (not plain date) to prevent UTC -1 day serialization shifts: '.implode(', ', $offenders)
        );
    }

    public function test_all_inventory_models_serialize_exp_date_without_utc_shift_in_ist(): void
    {
        $prevTz = date_default_timezone_get();
        config(['app.timezone' => 'Asia/Kolkata']);
        date_default_timezone_set('Asia/Kolkata');

        try {
            $models = [
                SalesBillItem::class,
                StockLedger::class,
                DamageStockItem::class,
                OpeningStockItem::class,
                PurchaseInvoiceItem::class,
                PurchaseReceiptNoteItem::class,
                PurchaseReturnItem::class,
                SalesDeliveryNoteItem::class,
                SalesReturnItem::class,
                StockTransferItem::class,
                StockUpdateItem::class,
            ];

            foreach ($models as $modelClass) {
                $serialized = (new $modelClass(['exp_date' => '2028-07-30']))->toArray();
                $this->assertSame(
                    '2028-07-30',
                    $serialized['exp_date'] ?? null,
                    "{$modelClass} must serialize exp_date as Y-m-d without -1 day UTC shift"
                );
            }

            $obs = (new InventoryObservation(['exp_date_observed' => '2028-07-30']))->toArray();
            $this->assertSame('2028-07-30', $obs['exp_date_observed'] ?? null);

            // Round-trip simulation: serialized JSON value -> Carbon::parse -> toDateString() must remain 2028-07-30
            $billItemArr = (new SalesBillItem(['exp_date' => '2028-07-30']))->toArray();
            $roundTripped = Carbon::parse($billItemArr['exp_date'])->toDateString();
            $this->assertSame('2028-07-30', $roundTripped);
        } finally {
            date_default_timezone_set($prevTz);
        }
    }
}
