<?php

namespace App\Http\Controllers\Master;

use App\Http\Controllers\Controller;
use App\Models\Item;
use App\Models\PurchaseInvoice;
use Illuminate\Http\Request;
use Illuminate\View\View;

class BarcodePrintController extends Controller
{
    /**
     * Render the barcode labels print view.
     */
    /**
     * Render the barcode labels print view.
     */
    public function printLabels(Request $request): View
    {
        [$labels, $storeName, $format, $options] = $this->resolveLabelsAndStore($request);
        $tspl = !empty($labels) ? $this->generateTspl($labels, $storeName, $format) : '';

        return view('master.barcodes.print-labels', [
            'labels'    => $labels,
            'format'    => $format,
            'storeName' => $storeName,
            'options'   => $options,
            'tspl'      => $tspl,
        ]);
    }

    /**
     * Export raw TSPL (TSC Printer Language) for TSC TE244 / TSPL direct printing.
     */
    public function downloadTspl(Request $request)
    {
        [$labels, $storeName, $format] = $this->resolveLabelsAndStore($request);
        $output = $this->generateTspl($labels, $storeName, $format);

        if ($request->wantsJson() || $request->query('raw') === '1' || $request->ajax()) {
            return response()->json([
                'success' => true,
                'tspl'    => $output,
                'format'  => $format,
                'count'   => count($labels),
            ]);
        }

        return response($output, 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="labels_tsc_te244.prn"',
        ]);
    }

    /**
     * Send TSPL directly to local TSC TE244 printer (1-click printing).
     */
    public function directPrint(Request $request)
    {
        [$labels, $storeName, $format] = $this->resolveLabelsAndStore($request);

        if (empty($labels)) {
            return response()->json(['success' => false, 'message' => 'No items selected for printing.'], 422);
        }

        $tspl = $this->generateTspl($labels, $storeName, $format);

        // Check if running on Windows (Local Laragon / Store PC)
        $isWindows = (PHP_OS_FAMILY === 'Windows');
        $isShellDisabled = !function_exists('shell_exec') || stripos((string) ini_get('disable_functions'), 'shell_exec') !== false;

        if ($isWindows && !$isShellDisabled) {
            $tempFile = tempnam(sys_get_temp_dir(), 'tsc_');
            file_put_contents($tempFile, $tspl);

            $scriptPath = base_path('scripts/print_tspl_direct.py');
            $cmd = "python " . escapeshellarg($scriptPath) . " " . escapeshellarg($tempFile);
            $output = '';
            try {
                $output = (string) @shell_exec($cmd . " 2>&1");
            } catch (\Throwable $e) {
                $output = $e->getMessage();
            }
            @unlink($tempFile);

            if ($output && str_contains($output, 'SUCCESS')) {
                return response()->json([
                    'success' => true,
                    'is_local' => true,
                    'message' => 'Printed ' . count($labels) . ' stickers directly to TSC TE244 on USB001!',
                    'count'   => count($labels),
                ]);
            }

            return response()->json([
                'success' => false,
                'message' => 'Printer error: ' . ($output ?: 'Printer communication failed'),
            ], 500);
        }

        // On Cloud / Linux servers, return TSPL payload for browser / local bridge
        return response()->json([
            'success'  => true,
            'is_cloud' => true,
            'tspl'     => $tspl,
            'count'    => count($labels),
            'message'  => 'Cloud environment: print via local bridge or browser dialog.',
        ]);
    }

    /**
     * Generate raw TSPL commands calibrated for TSC TE244 (Standard 50x38 2-Up Horizontal or 102x64 1-Up).
     */
    public function generateTspl(array $labels, string $storeName, string $format = '50x38_2up'): string
    {
        if (empty($labels)) {
            return '';
        }

        if ($format === '38x38_2up') {
            $output = "SIZE 78 mm, 38 mm\r\n";
            $output .= "GAP 2 mm, 0 mm\r\n";
            $output .= "DIRECTION 1\r\n";
            $output .= "REFERENCE 0,0\r\n";
            $output .= "OFFSET 0 mm\r\n";
            $output .= "SET PEEL OFF\r\n";
            $output .= "SET CUTTER OFF\r\n";
            $output .= "SET TEAR ON\r\n";

            $build38Label = function (array $lbl, int $offsetX) use ($storeName): string {
                $cleanStore = substr(preg_replace('/[^A-Za-z0-9 \-]/', '', $storeName), 0, 18);
                $cleanName  = substr(trim(preg_replace('/[^A-Za-z0-9 \-\.\,\&\/]/', '', $lbl['name'])), 0, 20);
                $cleanCode  = preg_replace('/[^A-Za-z0-9]/', '', $lbl['barcode']);
                $mrpDec     = ($lbl['mrp'] == (int)$lbl['mrp']) ? 0 : 2;
                $sellDec    = ($lbl['sell_price'] == (int)$lbl['sell_price']) ? 0 : 2;
                $mrpText    = 'MRP: Rs.' . number_format($lbl['mrp'], $mrpDec);
                $sellText   = 'Rs. ' . number_format($lbl['sell_price'], $sellDec);

                $t  = "TEXT " . ($offsetX + 12) . ",12,\"2\",0,1,1,\"{$cleanStore}\"\r\n";
                $t .= "TEXT " . ($offsetX + 12) . ",42,\"2\",0,1,1,\"{$cleanName}\"\r\n";
                $t .= "BARCODE " . ($offsetX + 14) . ",78,\"128\",78,1,0,2,2,\"{$cleanCode}\"\r\n";
                if ($lbl['mrp'] > $lbl['sell_price']) {
                    $t .= "TEXT " . ($offsetX + 12) . ",195,\"2\",0,1,1,\"{$mrpText}\"\r\n";
                    $t .= "TEXT " . ($offsetX + 12) . ",225,\"3\",0,1,1,\"SALE: {$sellText}\"\r\n";
                } else {
                    $t .= "TEXT " . ($offsetX + 12) . ",205,\"3\",0,1,1,\"{$sellText}\"\r\n";
                }
                return $t;
            };

            $chunks = array_chunk($labels, 2);
            foreach ($chunks as $pair) {
                $output .= "CLS\r\n";
                $output .= $build38Label($pair[0], 0);
                $rightLbl = $pair[1] ?? $pair[0];
                $output .= $build38Label($rightLbl, 320);
                $output .= "PRINT 1\r\n";
            }

            return $output;
        }

        if ($format === '38x38') {
            $output = "SIZE 38 mm, 38 mm\r\n";
            $output .= "GAP 2 mm, 0 mm\r\n";
            $output .= "DIRECTION 1\r\n";
            $output .= "REFERENCE 0,0\r\n";
            $output .= "OFFSET 0 mm\r\n";
            $output .= "SET PEEL OFF\r\n";
            $output .= "SET CUTTER OFF\r\n";
            $output .= "SET TEAR ON\r\n";

            foreach ($labels as $lbl) {
                $cleanStore = substr(preg_replace('/[^A-Za-z0-9 \-]/', '', $storeName), 0, 20);
                $cleanName  = substr(trim(preg_replace('/[^A-Za-z0-9 \-\.\,\&\/]/', '', $lbl['name'])), 0, 22);
                $cleanCode  = preg_replace('/[^A-Za-z0-9]/', '', $lbl['barcode']);
                $mrpDec     = ($lbl['mrp'] == (int)$lbl['mrp']) ? 0 : 2;
                $sellDec    = ($lbl['sell_price'] == (int)$lbl['sell_price']) ? 0 : 2;
                $mrpText    = 'MRP: Rs.' . number_format($lbl['mrp'], $mrpDec);
                $sellText   = 'Rs. ' . number_format($lbl['sell_price'], $sellDec);

                $output .= "CLS\r\n";
                $output .= "TEXT 12,12,\"2\",0,1,1,\"{$cleanStore}\"\r\n";
                $output .= "TEXT 12,42,\"2\",0,1,1,\"{$cleanName}\"\r\n";
                $output .= "BARCODE 16,78,\"128\",80,1,0,2,2,\"{$cleanCode}\"\r\n";
                if ($lbl['mrp'] > $lbl['sell_price']) {
                    $output .= "TEXT 12,195,\"2\",0,1,1,\"{$mrpText}\"\r\n";
                    $output .= "TEXT 12,225,\"3\",0,1,1,\"SALE: {$sellText}\"\r\n";
                } else {
                    $output .= "TEXT 12,205,\"3\",0,1,1,\"{$sellText}\"\r\n";
                }
                $output .= "PRINT 1\r\n";
            }

            return $output;
        }

        if ($format === '102x64') {
            $output = "SIZE 102 mm, 63.5 mm\r\n";
            $output .= "GAP 2 mm, 0 mm\r\n";
            $output .= "DIRECTION 1\r\n";
            $output .= "REFERENCE 0,0\r\n";
            $output .= "OFFSET 0 mm\r\n";
            $output .= "SET PEEL OFF\r\n";
            $output .= "SET CUTTER OFF\r\n";
            $output .= "SET TEAR ON\r\n";

            foreach ($labels as $lbl) {
                $cleanStore = substr(preg_replace('/[^A-Za-z0-9 \-]/', '', $storeName), 0, 36);
                $cleanName  = substr(preg_replace('/[^A-Za-z0-9 \-]/', '', $lbl['name']), 0, 38);
                $cleanCode  = preg_replace('/[^A-Za-z0-9]/', '', $lbl['barcode']);
                $mrpText    = 'MRP: Rs. ' . number_format($lbl['mrp'], 2);
                $priceText  = 'PRICE: Rs. ' . number_format($lbl['sell_price'], 2);

                $output .= "CLS\r\n";
                $output .= "TEXT 408,24,\"3\",0,1,1,2,\"{$cleanStore}\"\r\n";
                $output .= "TEXT 50,70,\"3\",0,1,1,\"{$cleanName}\"\r\n";
                $output .= "BARCODE 80,125,\"128\",90,1,0,2,4,\"{$cleanCode}\"\r\n";
                if ($lbl['mrp'] > $lbl['sell_price']) {
                    $output .= "TEXT 50,250,\"3\",0,1,1,\"{$mrpText}\"\r\n";
                }
                $output .= "TEXT 450,245,\"4\",0,1,1,\"{$priceText}\"\r\n";
                if (!empty($lbl['exp_date'])) {
                    $output .= "TEXT 50,300,\"2\",0,1,1,\"EXP: {$lbl['exp_date']}\"\r\n";
                }
                $output .= "PRINT 1\r\n";
            }

            return $output;
        }

        if ($format === '50x50_2up') {
            $output = "SIZE 102 mm, 50 mm\r\n";
            $output .= "GAP 2 mm, 0 mm\r\n";
            $output .= "DIRECTION 1\r\n";
            $output .= "REFERENCE 0,0\r\n";
            $output .= "OFFSET 0 mm\r\n";
            $output .= "SET PEEL OFF\r\n";
            $output .= "SET CUTTER OFF\r\n";
            $output .= "SET TEAR ON\r\n";

            $chunks = array_chunk($labels, 2);
            foreach ($chunks as $pair) {
                $output .= "CLS\r\n";

                $lbl1 = $pair[0];
                $name1 = substr(preg_replace('/[^A-Za-z0-9 \-]/', '', $lbl1['name']), 0, 24);
                $code1 = preg_replace('/[^A-Za-z0-9]/', '', $lbl1['barcode']);
                $price1 = 'Rs. ' . number_format($lbl1['sell_price'], 2);

                $output .= "TEXT 20,10,\"2\",0,1,1,\"{$name1}\"\r\n";
                $output .= "BARCODE 20,35,\"128\",45,1,0,2,2,\"{$code1}\"\r\n";
                $output .= "TEXT 20,115,\"3\",0,1,1,\"{$price1}\"\r\n";

                if (isset($pair[1])) {
                    $lbl2 = $pair[1];
                    $name2 = substr(preg_replace('/[^A-Za-z0-9 \-]/', '', $lbl2['name']), 0, 24);
                    $code2 = preg_replace('/[^A-Za-z0-9]/', '', $lbl2['barcode']);
                    $price2 = 'Rs. ' . number_format($lbl2['sell_price'], 2);

                    $output .= "TEXT 430,10,\"2\",0,1,1,\"{$name2}\"\r\n";
                    $output .= "BARCODE 430,35,\"128\",45,1,0,2,2,\"{$code2}\"\r\n";
                    $output .= "TEXT 430,115,\"3\",0,1,1,\"{$price2}\"\r\n";
                }
                $output .= "PRINT 1\r\n";
            }

            return $output;
        }

        $rowHeight = '38 mm';
        if (in_array($format, ['38x25', '50x25_2up', '50x25'])) {
            $rowHeight = '25 mm';
        }

        $output = "SIZE 102 mm, {$rowHeight}\r\n";
        $output .= "GAP 2 mm, 0 mm\r\n";
        $output .= "DIRECTION 1\r\n";
        $output .= "REFERENCE 0,20\r\n";
        $output .= "OFFSET 0 mm\r\n";
        $output .= "SET PEEL OFF\r\n";
        $output .= "SET CUTTER OFF\r\n";
        $output .= "SET TEAR ON\r\n";

        // Build a calibrated 90° horizontal label on the 2-Up thermal roll
        $buildLabel = function (array $lbl, int $baseX) use ($storeName): string {
            $cleanStore = substr(preg_replace('/[^A-Za-z0-9 \-]/', '', $storeName), 0, 20);
            $cleanName  = trim(preg_replace('/[^A-Za-z0-9 \-\.\,\&\/]/', '', $lbl['name']));
            $code       = preg_replace('/[^A-Za-z0-9]/', '', $lbl['barcode']);

            $mrpDecimals  = ($lbl['mrp'] == (int)$lbl['mrp']) ? 0 : 2;
            $sellDecimals = ($lbl['sell_price'] == (int)$lbl['sell_price']) ? 0 : 2;
            $mrpStr  = 'Rs. ' . number_format($lbl['mrp'], $mrpDecimals);
            $sellStr = 'Rs. ' . number_format($lbl['sell_price'], $sellDecimals);

            // Verified Calibrated Hardware Offsets:
            // Store: base+0, Name: base-35, Barcode: base-75, MRP: base-195, Tax/Offer: base-230
            $xStore   = $baseX;
            $xName    = $baseX - 35;
            $xBarcode = $baseX - 75;
            $xMrp     = $baseX - 195;
            $xBottom  = $baseX - 230;

            $t = "TEXT {$xStore},15,\"3\",90,1,1,\"{$cleanStore}\"\r\n";

            // If name is <= 18 chars, use bold Font 3; if longer, use compact Font 2
            if (strlen($cleanName) <= 18) {
                $t .= "TEXT {$xName},15,\"3\",90,1,1,\"{$cleanName}\"\r\n";
            } else {
                $shortName = substr($cleanName, 0, 26);
                $t .= "TEXT {$xName},15,\"2\",90,1,1,\"{$shortName}\"\r\n";
            }

            // Wide scannable barcode rotated 90° with human-readable text
            $t .= "BARCODE {$xBarcode},15,\"128\",75,1,90,3,3,\"{$code}\"\r\n";

            // Price & Tax / Offer line
            if ($lbl['mrp'] > $lbl['sell_price']) {
                $t .= "TEXT {$xMrp},15,\"3\",90,1,1,\"MRP: {$mrpStr}\"\r\n";
                $t .= "TEXT {$xBottom},15,\"3\",90,1,1,\"SALE: {$sellStr}\"\r\n";
            } else {
                $t .= "TEXT {$xMrp},15,\"3\",90,1,1,\"MRP : {$mrpStr}\"\r\n";
                $t .= "TEXT {$xBottom},15,\"2\",90,1,1,\"(Incl. TAX)\"\r\n";
            }

            return $t;
        };

        $chunks = array_chunk($labels, 2);
        foreach ($chunks as $pair) {
            $output .= "CLS\r\n";

            // Left Sticker Base X = 359 (2mm top margin from 400-dot edge)
            $output .= $buildLabel($pair[0], 359);

            // Right Sticker Base X = 699 (shifted by +340 dots)
            // If only 1 label provided in pair, duplicate onto right sticker
            $lbl2 = $pair[1] ?? $pair[0];
            $output .= $buildLabel($lbl2, 699);

            $output .= "PRINT 1,1\r\n";
        }

        return $output;
    }

    /**
     * Resolve labels, store branding, and format options from request.
     */
    private function resolveLabelsAndStore(Request $request): array
    {
        $format = $request->query('format', $request->input('format', '38x38_2up'));
        $storeName = 'RAMDEV CAR';
        $labels = [];
        $branchId = $request->input('branch_id');

        $isPost = $request->isMethod('post');
        $options = [
            'show_store' => $isPost ? $request->boolean('show_store') : filter_var($request->input('show_store', true), FILTER_VALIDATE_BOOLEAN),
            'show_mrp'   => $isPost ? $request->boolean('show_mrp') : filter_var($request->input('show_mrp', true), FILTER_VALIDATE_BOOLEAN),
            'show_sell'  => $isPost ? $request->boolean('show_sell') : filter_var($request->input('show_sell', true), FILTER_VALIDATE_BOOLEAN),
            'show_exp'   => $isPost ? $request->boolean('show_exp') : filter_var($request->input('show_exp', true), FILTER_VALIDATE_BOOLEAN),
            'show_code'  => $isPost ? $request->boolean('show_code') : filter_var($request->input('show_code', true), FILTER_VALIDATE_BOOLEAN),
        ];

        // Scenario 1: Print from Purchase Invoice
        if ($request->filled('purchase_invoice_id')) {
            $pi = PurchaseInvoice::with(['items.item', 'branch'])->findOrFail($request->input('purchase_invoice_id'));
            $branchId = $pi->branch_id ?? null;

            if ($branchId) {
                $setting = \App\Models\ReceiptSetting::forDocument('purchase_invoice', $branchId);
                $storeName = $setting->store_name ?: ($pi->branch?->name ?: $storeName);
            }

            foreach ($pi->items as $piItem) {
                $item = $piItem->item;
                if (! $item) continue;

                $barcode = $item->ean_upc_code ?: $item->item_code ?: (string) $item->id;
                $qty = max(1, (int) round($piItem->qty ?? $piItem->quantity ?? 1));

                for ($i = 0; $i < $qty; $i++) {
                    $labels[] = [
                        'item_id'    => $item->id,
                        'name'       => $item->name,
                        'code'       => $item->item_code ?: ('#' . $item->id),
                        'barcode'    => $barcode,
                        'mrp'        => (float) ($piItem->mrp > 0 ? $piItem->mrp : $item->mrp),
                        'sell_price' => (float) ($piItem->sell_price > 0 ? $piItem->sell_price : $item->sell_price),
                        'exp_date'   => $piItem->exp_date ? substr($piItem->exp_date, 0, 10) : null,
                        'batch_no'   => $piItem->batch_no ?? null,
                    ];
                }
            }
        }
        // Scenario 2: Print from Print Queue Array (POST or GET)
        elseif ($request->has('items') && is_array($request->input('items'))) {
            $itemsList = $request->input('items');
            // If items is a map with { id: { ... } } or list of items
            foreach ($itemsList as $raw) {
                if (empty($raw) || !is_array($raw)) continue;
                $qty = max(1, (int) ($raw['qty'] ?? 1));
                $barcode = !empty($raw['barcode']) ? $raw['barcode'] : ($raw['code'] ?? '00000000');
                
                for ($i = 0; $i < $qty; $i++) {
                    $labels[] = [
                        'item_id'    => $raw['id'] ?? null,
                        'name'       => $raw['name'] ?? ($raw['item_name'] ?? 'Item'),
                        'code'       => $raw['code'] ?? ($raw['item_code'] ?? ''),
                        'barcode'    => $barcode,
                        'mrp'        => (float) ($raw['mrp'] ?? 0),
                        'sell_price' => (float) ($raw['sell_price'] ?? 0),
                        'exp_date'   => !empty($raw['exp_date']) ? substr($raw['exp_date'], 0, 10) : null,
                        'batch_no'   => $raw['batch_no'] ?? null,
                    ];
                }
            }
        }
        // Scenario 3: Print single Item with quantity
        elseif ($request->filled('item_id')) {
            $item = Item::findOrFail($request->input('item_id'));
            $barcode = $item->ean_upc_code ?: $item->item_code ?: (string) $item->id;
            $qty = max(1, (int) $request->input('qty', 1));

            for ($i = 0; $i < $qty; $i++) {
                $labels[] = [
                    'item_id'    => $item->id,
                    'name'       => $item->name,
                    'code'       => $item->item_code ?: ('#' . $item->id),
                    'barcode'    => $barcode,
                    'mrp'        => (float) $item->mrp,
                    'sell_price' => (float) $item->sell_price,
                    'exp_date'   => null,
                    'batch_no'   => null,
                ];
            }
        }

        return [$labels, $storeName, $format, $options];
    }
}
