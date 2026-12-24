<?php

namespace App\Console\Commands;

use App\Models\GstTax;
use App\Models\Item;
use App\Models\ItemStock;
use App\Models\StockUpdate;
use App\Services\Inventory\StockLedgerService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;

class SyncMiracleDesktopUpdate extends Command
{
    protected $signature = 'miracle:sync-desktop
        {folder=C:\Users\Prem\Desktop\ramdev : Folder containing ProductList with alis number.XLS and ProductLedger stock.XLS}
        {--branch=1 : Target branch ID}
        {--date=2026-12-17 : Sync date (YYYY-MM-DD)}';

    protected $description = 'Sync updated items, aliases, purchase/sale rates, and 17-Dec closing stock from client Desktop/ramdev files';

    public function handle(StockLedgerService $stockLedger): int
    {
        $folder = rtrim((string) $this->argument('folder'), "\\/");
        $branchId = (int) $this->option('branch');
        $syncDate = (string) $this->option('date');

        $listPath = $folder . DIRECTORY_SEPARATOR . 'ProductList with alis number.XLS';
        $stockPath = $folder . DIRECTORY_SEPARATOR . 'ProductLedger stock.XLS';

        if (! file_exists($listPath) || ! file_exists($stockPath)) {
            $this->error("Missing required XLS files in: {$folder}");
            return 1;
        }

        $listRows = $this->readXlsxRows($listPath);
        $stockRows = $this->readXlsxRows($stockPath);

        DB::beginTransaction();
        try {
            $zeroGst = GstTax::firstOrCreate(
                ['percentage' => 0],
                ['description' => 'Nil Rated / Estimate (0%)', 'status' => true]
            );

            $existingItems = [];
            foreach (Item::all() as $it) {
                $existingItems[mb_strtolower(trim($it->name))] = $it;
            }
            $nextSeq = Item::count() + 1;

            $created = 0;
            $updated = 0;

            foreach (array_slice($listRows, 5) as $r) {
                $name = trim((string) ($r[1] ?? ''));
                if ($name === '' || strcasecmp($name, 'Total') === 0) {
                    continue;
                }
                $alias = trim((string) ($r[2] ?? ''));
                $purchRate = $this->toFloat($r[3] ?? 0);
                $salesRate = $this->toFloat($r[4] ?? 0);
                if ($salesRate <= 0 && $purchRate > 0) {
                    $salesRate = $purchRate;
                }

                $key = mb_strtolower($name);
                if (isset($existingItems[$key])) {
                    $item = $existingItems[$key];
                    $changes = ['status' => true];
                    if ($alias !== '') {
                        $changes['alias'] = $alias;
                        if (empty($item->part_number)) {
                            $changes['part_number'] = $alias;
                        }
                    }
                    if ($purchRate > 0) {
                        $changes['cost_price'] = $purchRate;
                        $changes['landing_cost'] = $purchRate;
                    }
                    if ($salesRate > 0) {
                        $changes['sell_price'] = $salesRate;
                        $changes['mrp'] = $salesRate;
                    }
                    $item->update($changes);
                    $updated++;
                } else {
                    $code = 'RCA-' . str_pad((string) $nextSeq, 4, '0', STR_PAD_LEFT);
                    while (Item::where('item_code', $code)->exists()) {
                        $nextSeq++;
                        $code = 'RCA-' . str_pad((string) $nextSeq, 4, '0', STR_PAD_LEFT);
                    }
                    $item = Item::create([
                        'item_code' => $code,
                        'name' => $name,
                        'alias' => $alias !== '' ? $alias : null,
                        'part_number' => $alias !== '' ? $alias : null,
                        'product_type' => 'Standard',
                        'cost_price' => $purchRate,
                        'landing_cost' => $purchRate,
                        'sell_price' => $salesRate,
                        'mrp' => $salesRate,
                        'gst_tax_id' => $zeroGst->id,
                        'tax_inclusive' => true,
                        'allow_negative_stock' => false,
                        'status' => true,
                    ]);
                    $nextSeq++;
                    $existingItems[$key] = $item;
                    $created++;
                }

                // Sync branch stock price snapshot if stock row exists
                ItemStock::where('item_id', $item->id)
                    ->where('branch_id', $branchId)
                    ->update(array_filter([
                        'cost_price' => $purchRate > 0 ? $purchRate : null,
                        'landing_cost' => $purchRate > 0 ? $purchRate : null,
                        'sell_price' => $salesRate > 0 ? $salesRate : null,
                        'mrp' => $salesRate > 0 ? $salesRate : null,
                    ], fn ($v) => $v !== null));
            }

            // Reconcile Closing Stock from ProductLedger stock.XLS
            $targetStocks = [];
            $negCount = 0;
            foreach (array_slice($stockRows, 6) as $r) {
                $name = trim((string) ($r[0] ?? ''));
                if ($name === '' || strcasecmp($name, 'Total') === 0) {
                    continue;
                }
                $qty = $this->toFloat($r[4] ?? 0);
                if ($qty < 0) {
                    $negCount++;
                    $qty = 0.0;
                }
                $targetStocks[mb_strtolower($name)] = ['name' => $name, 'qty' => $qty];
            }

            $stockAdjusted = 0;
            $excessQty = 0.0;
            $shortageQty = 0.0;

            foreach ($targetStocks as $key => $info) {
                if (! isset($existingItems[$key])) {
                    $code = 'RCA-' . str_pad((string) $nextSeq, 4, '0', STR_PAD_LEFT);
                    while (Item::where('item_code', $code)->exists()) {
                        $nextSeq++;
                        $code = 'RCA-' . str_pad((string) $nextSeq, 4, '0', STR_PAD_LEFT);
                    }
                    $existingItems[$key] = Item::create([
                        'item_code' => $code,
                        'name' => $info['name'],
                        'product_type' => 'Standard',
                        'cost_price' => 0,
                        'landing_cost' => 0,
                        'sell_price' => 0,
                        'mrp' => 0,
                        'gst_tax_id' => $zeroGst->id,
                        'tax_inclusive' => true,
                        'allow_negative_stock' => false,
                        'status' => true,
                    ]);
                    $nextSeq++;
                    $created++;
                }

                $item = $existingItems[$key];
                $currentQty = (float) (ItemStock::where('item_id', $item->id)->where('branch_id', $branchId)->value('quantity') ?? 0.0);
                $delta = round($info['qty'] - $currentQty, 4);

                if (abs($delta) > 0.0001) {
                    $stockLedger->post(
                        itemId: $item->id,
                        branchId: $branchId,
                        movementType: $delta > 0 ? 'EXCESS' : 'SHORTAGE',
                        qtyDelta: $delta,
                        unitCost: (float) $item->cost_price,
                        referenceType: StockUpdate::class,
                        referenceId: null,
                        documentDate: $syncDate,
                        reasonCode: 'MIRACLE_17DEC_SYNC',
                    );
                    $stockAdjusted++;
                    if ($delta > 0) {
                        $excessQty += $delta;
                    } else {
                        $shortageQty += abs($delta);
                    }
                }
            }

            DB::commit();
            $finalStockSum = (float) ItemStock::where('branch_id', $branchId)->sum('quantity');
            $this->info("Items Created={$created}, Updated={$updated}");
            $this->info("Stock Adjusted Items={$stockAdjusted} (+{$excessQty} / -{$shortageQty}), Negatives clamped={$negCount}");
            $this->info("Final Branch #{$branchId} Stock Qty Sum={$finalStockSum}");
            return 0;
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->error('Sync failed: ' . $e->getMessage());
            return 1;
        }
    }

    private function readXlsxRows(string $path): array
    {
        $reader = new Xlsx();
        $reader->setReadDataOnly(true);
        $spreadsheet = $reader->load($path);
        $rows = $spreadsheet->getActiveSheet()->toArray(null, true, true, false);
        $spreadsheet->disconnectWorksheets();
        unset($spreadsheet);
        return $rows;
    }

    private function toFloat(mixed $val): float
    {
        if ($val === null || $val === '') {
            return 0.0;
        }
        if (is_numeric($val)) {
            return (float) $val;
        }
        $clean = str_replace(',', '', trim((string) $val));
        return is_numeric($clean) ? (float) $clean : 0.0;
    }
}
