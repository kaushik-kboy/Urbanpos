<?php

namespace App\Console\Commands;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\CustomerCategory;
use App\Models\GstTax;
use App\Models\Item;
use App\Models\Ledger;
use App\Models\OpeningStock;
use App\Models\OpeningStockItem;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseInvoiceItem;
use App\Models\SalesBill;
use App\Models\SalesBillItem;
use App\Models\Supplier;
use App\Services\Inventory\StockLedgerService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

class ImportMiracleReports extends Command
{
    protected $signature = 'miracle:import
        {folder=C:\Users\Prem\Downloads\miraclereports : Folder containing Miracle .XLS exports}
        {--branch=1 : Target branch ID}
        {--date=2026-11-25 : Cutover opening date (YYYY-MM-DD)}
        {--with-history : Also import historical Sales & Purchase bills (no stock/ledger impact)}
        {--dry-run : Parse and validate without writing to database}';

    protected $description = 'Import Miracle Accounting (R C A) masters, closing stock, and opening balances into RamdevAccount (Option A Cutover)';

    private const SYSTEM_ACCOUNTS = [
        'cash account rp',
        'cash acount retail',
        'cash',
        'profit & loss a/c',
        'purchase a/c. (other)',
        'sales a/c. (other)',
        'kasar a/c.',
    ];

    public function handle(StockLedgerService $stockLedger): int
    {
        $folder = rtrim((string) $this->argument('folder'), "\\/");
        $branchId = (int) $this->option('branch');
        $cutoverDate = Carbon::parse((string) $this->option('date'))->toDateString();
        $dryRun = (bool) $this->option('dry-run');

        if (! is_dir($folder)) {
            $this->error("Folder not found: {$folder}");
            return 1;
        }

        $branch = Branch::find($branchId);
        if (! $branch) {
            $this->error("Branch ID {$branchId} not found.");
            return 1;
        }

        $this->info("Miracle Option-A Cutover Import");
        $this->info("Source: {$folder}");
        $this->info("Branch: [{$branch->id}] {$branch->name}");
        $this->info("Cutover Date: {$cutoverDate}" . ($dryRun ? ' [DRY-RUN]' : ''));

        // 1. Parse all required Miracle files
        $productRows = $this->readXlsxRows($folder . DIRECTORY_SEPARATOR . '1 ProductLedger.XLS');
        $purchaseDetailRows = $this->readXlsxRows($folder . DIRECTORY_SEPARATOR . '3. Purchase Reg (Product Detail).XLS');
        $salesDetailRows = $this->readXlsxRows($folder . DIRECTORY_SEPARATOR . '3. Sales Reg (Product Details).XLS');
        $partywiseRows = $this->readXlsxRows($folder . DIRECTORY_SEPARATOR . '2 PartywiseReport.XLS');
        $accountLedgerRows = $this->readXlsxRows($folder . DIRECTORY_SEPARATOR . '1. AccountLedger.XLS');
        $receivableRows = $this->readXlsxRows($folder . DIRECTORY_SEPARATOR . '1. AccountReceivable.XLS');
        $payableRows = $this->readXlsxRows($folder . DIRECTORY_SEPARATOR . '2. AccountPayable.XLS');
        $salesRegRows = $this->readXlsxRows($folder . DIRECTORY_SEPARATOR . '1. Sales Register (With GST & Expense).XLS');
        $purchaseRegRows = $this->readXlsxRows($folder . DIRECTORY_SEPARATOR . '1. Purchase Register (With GST & Expense).XLS');
        $cashListRows = $this->readXlsxRows($folder . DIRECTORY_SEPARATOR . '4. CashList.XLS');
        $whatsappPath = $folder . DIRECTORY_SEPARATOR . 'WhatsAppLogList.XLS';
        $whatsappRows = file_exists($whatsappPath) ? $this->readXlsxRows($whatsappPath) : [];

        // 2. Build latest Purchase & Sale rates per product
        $purchaseRates = [];
        foreach (array_slice($purchaseDetailRows, 6) as $r) {
            $pName = trim((string) ($r[6] ?? ''));
            $rate = $this->toFloat($r[8] ?? null);
            if ($pName !== '' && $rate > 0) {
                $purchaseRates[mb_strtolower($pName)] = $rate;
            }
        }

        $saleRates = [];
        foreach (array_slice($salesDetailRows, 6) as $r) {
            $pName = trim((string) ($r[6] ?? ''));
            $rate = $this->toFloat($r[8] ?? null);
            if ($pName !== '' && $rate > 0) {
                $saleRates[mb_strtolower($pName)] = $rate;
            }
        }

        // 3. Parse Products from ProductLedger
        $products = [];
        $negativeStockItems = [];
        foreach (array_slice($productRows, 6) as $r) {
            $name = trim((string) ($r[0] ?? ''));
            if ($name === '' || strcasecmp($name, 'Total') === 0) {
                continue;
            }
            $closingQty = $this->toFloat($r[4] ?? 0);
            if ($closingQty < 0) {
                $negativeStockItems[] = ['name' => $name, 'qty' => $closingQty];
                $closingQty = 0.0;
            }
            $key = mb_strtolower($name);
            $costPrice = $purchaseRates[$key] ?? 0.0;
            $sellPrice = $saleRates[$key] ?? 0.0;
            if ($sellPrice <= 0 && $costPrice > 0) {
                $sellPrice = $costPrice;
            }

            $products[$key] = [
                'name' => $name,
                'closing_qty' => $closingQty,
                'cost_price' => $costPrice,
                'sell_price' => $sellPrice,
                'mrp' => $sellPrice,
            ];
        }

        // 4. Parse Parties (City, Mobile, Receivable, Payable, Role)
        $partyMeta = []; // key => ['name', 'city', 'mobile', 'is_customer', 'is_supplier', 'receivable', 'payable']
        $ensureParty = function (string $rawName) use (&$partyMeta): ?string {
            $name = trim($rawName);
            if ($name === '' || strcasecmp($name, 'Total') === 0) {
                return null;
            }
            $key = mb_strtolower($name);
            if (in_array($key, self::SYSTEM_ACCOUNTS, true)) {
                return null;
            }
            if (! isset($partyMeta[$key])) {
                $partyMeta[$key] = [
                    'name' => $name,
                    'city' => '',
                    'mobile' => null,
                    'is_customer' => false,
                    'is_supplier' => false,
                    'receivable' => 0.0,
                    'payable' => 0.0,
                ];
            }
            return $key;
        };

        foreach (array_slice($partywiseRows, 6) as $r) {
            if ($key = $ensureParty((string) ($r[0] ?? ''))) {
                $city = trim((string) ($r[1] ?? ''));
                if ($city !== '' && $partyMeta[$key]['city'] === '') {
                    $partyMeta[$key]['city'] = $city;
                }
            }
        }

        foreach (array_slice($accountLedgerRows, 6) as $r) {
            if ($key = $ensureParty((string) ($r[0] ?? ''))) {
                $city = trim((string) ($r[1] ?? ''));
                if ($city !== '' && $partyMeta[$key]['city'] === '') {
                    $partyMeta[$key]['city'] = $city;
                }
            }
        }

        foreach (array_slice($salesRegRows, 6) as $r) {
            if ($key = $ensureParty((string) ($r[3] ?? ''))) {
                $partyMeta[$key]['is_customer'] = true;
                $city = trim((string) ($r[4] ?? ''));
                if ($city !== '' && $partyMeta[$key]['city'] === '') {
                    $partyMeta[$key]['city'] = $city;
                }
            }
        }

        foreach (array_slice($purchaseRegRows, 6) as $r) {
            if ($key = $ensureParty((string) ($r[3] ?? ''))) {
                $partyMeta[$key]['is_supplier'] = true;
                $city = trim((string) ($r[4] ?? ''));
                if ($city !== '' && $partyMeta[$key]['city'] === '') {
                    $partyMeta[$key]['city'] = $city;
                }
            }
        }

        $totalReceivable = 0.0;
        foreach (array_slice($receivableRows, 6) as $r) {
            if ($key = $ensureParty((string) ($r[0] ?? ''))) {
                $amt = $this->toFloat($r[2] ?? 0);
                $partyMeta[$key]['is_customer'] = true;
                $partyMeta[$key]['receivable'] = $amt;
                $totalReceivable += $amt;
                $city = trim((string) ($r[1] ?? ''));
                if ($city !== '' && $partyMeta[$key]['city'] === '') {
                    $partyMeta[$key]['city'] = $city;
                }
            }
        }

        $totalPayable = 0.0;
        foreach (array_slice($payableRows, 6) as $r) {
            if ($key = $ensureParty((string) ($r[0] ?? ''))) {
                $amt = $this->toFloat($r[2] ?? 0);
                $partyMeta[$key]['is_supplier'] = true;
                $partyMeta[$key]['payable'] = $amt;
                $totalPayable += $amt;
                $city = trim((string) ($r[1] ?? ''));
                if ($city !== '' && $partyMeta[$key]['city'] === '') {
                    $partyMeta[$key]['city'] = $city;
                }
            }
        }

        // Attach mobile numbers from WhatsAppLogList where available
        foreach (array_slice($whatsappRows, 6) as $r) {
            $pName = trim((string) ($r[4] ?? ''));
            $mobile = preg_replace('/\D+/', '', (string) ($r[6] ?? ''));
            if ($pName !== '' && strlen($mobile) >= 10) {
                $key = mb_strtolower($pName);
                if (isset($partyMeta[$key]) && empty($partyMeta[$key]['mobile'])) {
                    $partyMeta[$key]['mobile'] = substr($mobile, -10);
                }
            }
        }

        // Default remaining uncategorized Partywise entries as Customers
        foreach ($partyMeta as $key => &$meta) {
            if (! $meta['is_customer'] && ! $meta['is_supplier']) {
                $meta['is_customer'] = true;
            }
        }
        unset($meta);

        // 5. Parse Cash Balances
        $cashLedgers = [];
        $totalCash = 0.0;
        foreach (array_slice($cashListRows, 5) as $r) {
            $cName = trim((string) ($r[0] ?? ''));
            if ($cName === '' || strcasecmp($cName, 'Total') === 0) {
                continue;
            }
            $rawAmt = trim((string) ($r[1] ?? ''));
            $amt = $this->toFloat(preg_replace('/[^0-9.\-]/', '', $rawAmt));
            $type = str_contains(strtoupper($rawAmt), 'CR') ? 'Credit' : 'Debit';
            $cashLedgers[] = ['name' => $cName, 'amount' => $amt, 'type' => $type];
            $totalCash += ($type === 'Debit' ? $amt : -$amt);
        }

        $positiveStockCount = count(array_filter($products, fn ($p) => $p['closing_qty'] > 0));
        $customerCount = count(array_filter($partyMeta, fn ($m) => $m['is_customer']));
        $supplierCount = count(array_filter($partyMeta, fn ($m) => $m['is_supplier']));

        $this->table(
            ['Entity', 'Count / Value'],
            [
                ['Products (Total)', count($products)],
                ['Products (Closing Qty > 0)', $positiveStockCount],
                ['Products (Negative clamped to 0)', count($negativeStockItems)],
                ['Customers', $customerCount],
                ['Suppliers', $supplierCount],
                ['Total Receivable (DB)', number_format($totalReceivable, 2)],
                ['Total Payable (CR)', number_format($totalPayable, 2)],
                ['Cash-in-Hand Ledgers', count($cashLedgers) . ' (Total: ' . number_format($totalCash, 2) . ')'],
            ]
        );

        if ($dryRun) {
            $this->info('Dry-run complete. No database changes were made.');
            return 0;
        }

        DB::beginTransaction();
        try {
            // Ensure default GST 0% and CustomerCategory
            $zeroGst = GstTax::firstOrCreate(
                ['percentage' => 0],
                ['description' => 'Nil Rated / Estimate (0%)', 'status' => true]
            );
            $defaultCustCat = CustomerCategory::firstOrCreate(
                ['name' => 'REGULAR'],
                ['status' => true]
            );

            // A. Import / Update Items (Branch-scoped)
            $itemMap = [];
            $itemSeq = 1;
            foreach ($products as $key => $p) {
                $item = Item::where('branch_id', $branch->id)->whereRaw('LOWER(name) = ?', [$key])->first();
                if (! $item) {
                    $code = 'RCA-' . str_pad((string) $itemSeq, 4, '0', STR_PAD_LEFT);
                    while (Item::where('branch_id', $branch->id)->where('item_code', $code)->exists()) {
                        $itemSeq++;
                        $code = 'RCA-' . str_pad((string) $itemSeq, 4, '0', STR_PAD_LEFT);
                    }
                    $item = Item::create([
                        'branch_id' => $branch->id,
                        'item_code' => $code,
                        'name' => $p['name'],
                        'product_type' => 'Standard',
                        'cost_price' => $p['cost_price'],
                        'landing_cost' => $p['cost_price'],
                        'sell_price' => $p['sell_price'],
                        'mrp' => $p['mrp'],
                        'gst_tax_id' => $zeroGst->id,
                        'tax_inclusive' => true,
                        'allow_negative_stock' => false,
                        'status' => true,
                    ]);
                    $itemSeq++;
                } else {
                    $updates = [];
                    if ($p['cost_price'] > 0) {
                        $updates['cost_price'] = $p['cost_price'];
                        $updates['landing_cost'] = $p['cost_price'];
                    }
                    if ($p['sell_price'] > 0) {
                        $updates['sell_price'] = $p['sell_price'];
                        $updates['mrp'] = max((float) $item->mrp, $p['mrp']);
                    }
                    if (! empty($updates)) {
                        $item->update($updates);
                    }
                }
                $itemMap[$key] = $item;
            }

            // B. Import Opening Stock (Closing Qty as of Cutover Date) via StockLedgerService
            $osNumber = 'OS-MIRACLE-B' . $branch->id . '-001';
            $existingOs = OpeningStock::where('branch_id', $branch->id)
                ->where(function ($q) use ($osNumber) {
                    $q->where('entry_number', $osNumber)
                        ->orWhere('entry_number', 'OS-MIRACLE-001');
                })
                ->first();
            if (! $existingOs) {
                $totalQty = 0.0;
                $totalVal = 0.0;
                foreach ($products as $p) {
                    if ($p['closing_qty'] > 0) {
                        $totalQty += $p['closing_qty'];
                        $totalVal += ($p['closing_qty'] * $p['cost_price']);
                    }
                }

                $os = OpeningStock::create([
                    'entry_number' => $osNumber,
                    'branch_id' => $branch->id,
                    'entry_date' => $cutoverDate,
                    'total_qty' => $totalQty,
                    'total' => round($totalVal, 2),
                    'status' => 'posted',
                    'remarks' => 'Miracle Cutover Closing Stock as on ' . $cutoverDate,
                    'message' => 'Imported via miracle:import (Option A)',
                ]);

                foreach ($products as $key => $p) {
                    if ($p['closing_qty'] <= 0) {
                        continue;
                    }
                    $item = $itemMap[$key];
                    $lineNet = round($p['closing_qty'] * $p['cost_price'], 2);

                    OpeningStockItem::create([
                        'opening_stock_id' => $os->id,
                        'item_id' => $item->id,
                        'qty' => $p['closing_qty'],
                        'cost_price' => $p['cost_price'],
                        'sell_price' => $p['sell_price'],
                        'mrp' => $p['mrp'],
                        'disc_percent' => 0,
                        'disc_amount' => 0,
                        'scheme_disc_percent' => 0,
                        'scheme_amount' => 0,
                        'scheme_others' => 0,
                        'gst_percent' => 0,
                        'gst_tax_amount' => 0,
                        'net_amount' => $lineNet,
                    ]);

                    $stockLedger->post(
                        itemId: $item->id,
                        branchId: $branch->id,
                        movementType: 'OPENING',
                        qtyDelta: (float) $p['closing_qty'],
                        unitCost: (float) $p['cost_price'],
                        referenceType: OpeningStock::class,
                        referenceId: $os->id,
                        documentDate: $cutoverDate,
                        mrp: $p['mrp'] > 0 ? (float) $p['mrp'] : null,
                    );
                }
            } else {
                $this->warn('OpeningStock OS-MIRACLE-001 already exists; skipping stock posting.');
            }

            // C. Import / Update Customers & Receivable Ledgers (Branch-scoped)
            $custSeq = 1;
            foreach ($partyMeta as $key => $m) {
                if ($m['is_customer']) {
                    $customer = Customer::where('branch_id', $branch->id)->whereRaw('LOWER(name) = ?', [$key])->first();
                    if (! $customer) {
                        $cCode = 'CUS-B' . $branch->id . '-' . str_pad((string) $custSeq, 4, '0', STR_PAD_LEFT);
                        while (Customer::where('customer_code', $cCode)->exists()) {
                            $custSeq++;
                            $cCode = 'CUS-B' . $branch->id . '-' . str_pad((string) $custSeq, 4, '0', STR_PAD_LEFT);
                        }
                        $customer = Customer::create([
                            'name' => $m['name'],
                            'customer_category_id' => $defaultCustCat->id,
                            'customer_code' => $cCode,
                            'branch_id' => $branch->id,
                            'city' => $m['city'] ?: null,
                            'state' => 'Gujarat',
                            'mobile' => $m['mobile'],
                            'credit_balance' => $m['receivable'],
                            'gst_type' => 'Un Register',
                            'status' => true,
                        ]);
                        $custSeq++;
                    } else {
                        $customer->update(array_filter([
                            'city' => $m['city'] ?: null,
                            'mobile' => $m['mobile'] ?: null,
                        ]) + ['credit_balance' => $m['receivable']]);
                    }
                    Ledger::updateOrCreate(
                        ['customer_id' => $customer->id],
                        [
                            'branch_id' => $branch->id,
                            'name' => $customer->name,
                            'ledger_group' => 'Sundry Debtors',
                            'opening_balance' => $m['receivable'],
                            'opening_balance_type' => 'Debit',
                            'status' => true,
                        ]
                    );
                }

                if ($m['is_supplier']) {
                    $supplier = Supplier::where('branch_id', $branch->id)->whereRaw('LOWER(name) = ?', [$key])->first();
                    if (! $supplier) {
                        $supplier = Supplier::create([
                            'branch_id' => $branch->id,
                            'name' => $m['name'],
                            'city' => $m['city'] ?: null,
                            'state' => 'Gujarat',
                            'mobile' => $m['mobile'],
                            'credit_balance' => $m['payable'],
                            'gst_type' => 'Un Register',
                            'status' => true,
                        ]);
                    } else {
                        $supplier->update(array_filter([
                            'city' => $m['city'] ?: null,
                            'mobile' => $m['mobile'] ?: null,
                        ]) + ['credit_balance' => $m['payable']]);
                    }
                    Ledger::updateOrCreate(
                        ['supplier_id' => $supplier->id],
                        [
                            'branch_id' => $branch->id,
                            'name' => $supplier->name,
                            'ledger_group' => 'Sundry Creditors',
                            'opening_balance' => $m['payable'],
                            'opening_balance_type' => 'Credit',
                            'status' => true,
                        ]
                    );
                }
            }

            // D. Import Cash-in-Hand Ledgers
            foreach ($cashLedgers as $cl) {
                Ledger::updateOrCreate(
                    ['name' => $cl['name'], 'ledger_group' => 'Cash in Hand', 'branch_id' => $branch->id],
                    [
                        'opening_balance' => $cl['amount'],
                        'opening_balance_type' => $cl['type'],
                        'status' => true,
                    ]
                );
            }

            // E. Optional Historical Sales & Purchase Bills (Reference only: no stock/ledger impact)
            if ($this->option('with-history')) {
                $histStats = $this->importHistoricalBills(
                    $branch->id,
                    $zeroGst->id,
                    $defaultCustCat->id,
                    $salesDetailRows,
                    $purchaseDetailRows
                );
                $this->info("Historical Bills Imported: Sales={$histStats['sales_bills']} ({$histStats['sales_items']} items, Total ₹" . number_format($histStats['sales_total'], 2) . "), Purchases={$histStats['purchase_bills']} ({$histStats['purchase_items']} items, Total ₹" . number_format($histStats['purchase_total'], 2) . ").");
            }

            DB::commit();
            $this->info('SUCCESS! Miracle Option-A cutover import completed.');

            if (count($negativeStockItems) > 0) {
                $this->warn(count($negativeStockItems) . ' items had negative stock in Miracle and were clamped to 0.');
            }

            return 0;
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->error('Import failed and rolled back: ' . $e->getMessage());
            return 1;
        }
    }

    private function readXlsxRows(string $path): array
    {
        if (! file_exists($path)) {
            throw new \RuntimeException("File not found: {$path}");
        }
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

    private function parseExcelDate(mixed $val): Carbon
    {
        if (is_numeric($val)) {
            return Carbon::instance(ExcelDate::excelToDateTimeObject((float) $val));
        }
        return Carbon::parse(trim((string) $val));
    }

    private function importHistoricalBills(
        int $branchId,
        int $zeroGstId,
        int $defaultCustCatId,
        array $salesDetailRows,
        array $purchaseDetailRows
    ): array {
        $stats = [
            'sales_bills' => 0,
            'sales_items' => 0,
            'sales_total' => 0.0,
            'purchase_bills' => 0,
            'purchase_items' => 0,
            'purchase_total' => 0.0,
        ];

        $itemCache = [];
        foreach (Item::all(['id', 'name', 'cost_price', 'sell_price', 'mrp']) as $it) {
            $itemCache[mb_strtolower(trim($it->name))] = $it;
        }
        $nextItemSeq = Item::count() + 1;

        $resolveItem = function (string $name, float $rate, bool $isSale) use (&$itemCache, &$nextItemSeq, $zeroGstId): Item {
            $key = mb_strtolower(trim($name));
            if (isset($itemCache[$key])) {
                return $itemCache[$key];
            }
            $isService = in_array(strtoupper(trim($name)), ['P', 'FITTING CHARGE', 'PACKING & FORWARDING', 'DIWALI GIFT'], true);
            $code = 'RCA-H' . str_pad((string) $nextItemSeq, 4, '0', STR_PAD_LEFT);
            while (Item::where('item_code', $code)->exists()) {
                $nextItemSeq++;
                $code = 'RCA-H' . str_pad((string) $nextItemSeq, 4, '0', STR_PAD_LEFT);
            }
            $item = Item::create([
                'item_code' => $code,
                'name' => trim($name),
                'product_type' => $isService ? 'Service' : 'Standard',
                'cost_price' => $isSale ? 0 : $rate,
                'landing_cost' => $isSale ? 0 : $rate,
                'sell_price' => $isSale ? $rate : 0,
                'mrp' => $isSale ? $rate : 0,
                'gst_tax_id' => $zeroGstId,
                'tax_inclusive' => true,
                'allow_negative_stock' => false,
                'status' => false,
            ]);
            $nextItemSeq++;
            $itemCache[$key] = $item;
            return $item;
        };

        // 1. Historical Sales Bills
        if (! SalesBill::where('bill_number', 'like', 'HIST-S-%')->exists()) {
            $custCache = [];
            foreach (Customer::all(['id', 'name']) as $c) {
                $custCache[mb_strtolower(trim($c->name))] = $c->id;
            }
            $nextCustSeq = Customer::count() + 1;
            $resolveCustomer = function (string $name, string $city) use (&$custCache, &$nextCustSeq, $defaultCustCatId, $branchId): int {
                $cleanName = trim($name) !== '' ? trim($name) : 'CASH';
                $key = mb_strtolower($cleanName);
                if (isset($custCache[$key])) {
                    return $custCache[$key];
                }
                $cCode = 'CUS-H' . str_pad((string) $nextCustSeq, 4, '0', STR_PAD_LEFT);
                while (Customer::where('customer_code', $cCode)->exists()) {
                    $nextCustSeq++;
                    $cCode = 'CUS-H' . str_pad((string) $nextCustSeq, 4, '0', STR_PAD_LEFT);
                }
                $c = Customer::create([
                    'name' => $cleanName,
                    'customer_category_id' => $defaultCustCatId,
                    'customer_code' => $cCode,
                    'branch_id' => $branchId,
                    'city' => trim($city) ?: null,
                    'state' => 'Gujarat',
                    'gst_type' => 'Un Register',
                    'status' => true,
                ]);
                $nextCustSeq++;
                $custCache[$key] = $c->id;
                return $c->id;
            };

            $currentBill = null;
            $usedNumbers = [];
            $flushSale = function () use (&$currentBill, &$stats, $branchId, &$usedNumbers, $resolveCustomer, $resolveItem) {
                if (! $currentBill || empty($currentBill['items'])) {
                    return;
                }
                $baseNo = 'HIST-S-' . ($currentBill['bill_no'] !== '' ? $currentBill['bill_no'] : ($stats['sales_bills'] + 1));
                $billNo = $baseNo;
                $dup = 2;
                while (isset($usedNumbers[$billNo]) || SalesBill::where('bill_number', $billNo)->exists()) {
                    $billNo = $baseNo . '-' . $dup++;
                }
                $usedNumbers[$billNo] = true;

                $custId = $resolveCustomer($currentBill['party'], $currentBill['city']);
                $totalQty = array_sum(array_column($currentBill['items'], 'qty'));
                $billTotal = $currentBill['bill_amount'] > 0
                    ? $currentBill['bill_amount']
                    : array_sum(array_column($currentBill['items'], 'amount'));

                $bill = SalesBill::create([
                    'bill_number' => $billNo,
                    'bill_date' => $currentBill['date'],
                    'customer_id' => $custId,
                    'branch_id' => $branchId,
                    'invoice_type' => 'Retail Invoice',
                    'payment_type' => $currentBill['cd'] ?: 'Cash',
                    'total_qty' => $totalQty,
                    'total_gst' => 0,
                    'total' => round($billTotal, 2),
                    'status' => 'Posted',
                    'remarks' => 'Historical Miracle Import (Original Bill #' . $currentBill['bill_no'] . ')',
                ]);

                foreach ($currentBill['items'] as $li) {
                    $item = $resolveItem($li['product'], $li['rate'], true);
                    SalesBillItem::create([
                        'sales_bill_id' => $bill->id,
                        'item_id' => $item->id,
                        'qty' => $li['qty'],
                        'sell_price' => $li['rate'],
                        'cost_at_sale' => (float) $item->cost_price,
                        'mrp' => $li['rate'],
                        'disc_percent' => 0,
                        'disc_amount' => 0,
                        'gst_percent' => 0,
                        'gst_tax_amount' => 0,
                        'net_amount' => round($li['amount'], 2),
                    ]);
                    $stats['sales_items']++;
                }
                $stats['sales_bills']++;
                $stats['sales_total'] += $billTotal;
            };

            foreach (array_slice($salesDetailRows, 6) as $r) {
                $col0 = trim((string) ($r[0] ?? ''));
                if (strcasecmp($col0, 'Total') === 0) {
                    break;
                }
                if ($col0 !== '') {
                    $flushSale();
                    $currentBill = [
                        'date' => $this->parseExcelDate($r[0])->format('Y-m-d H:i:s'),
                        'bill_no' => trim((string) ($r[1] ?? '')),
                        'cd' => trim((string) ($r[2] ?? '')),
                        'party' => trim((string) ($r[3] ?? '')),
                        'city' => trim((string) ($r[4] ?? '')),
                        'bill_amount' => $this->toFloat($r[5] ?? 0),
                        'items' => [],
                    ];
                }
                $prod = trim((string) ($r[6] ?? ''));
                if ($currentBill && $prod !== '' && strcasecmp($prod, 'Total') !== 0) {
                    $qty = $this->toFloat($r[7] ?? 0);
                    $amt = $this->toFloat($r[9] ?? 0);
                    $rate = $this->toFloat($r[8] ?? 0);
                    if ($qty <= 0 && $amt > 0) {
                        $qty = 1.0;
                        $rate = $rate > 0 ? $rate : $amt;
                    }
                    $currentBill['items'][] = [
                        'product' => $prod,
                        'qty' => $qty,
                        'rate' => $rate,
                        'amount' => $amt,
                    ];
                }
            }
            $flushSale();
        } else {
            $this->warn('Historical Sales Bills (HIST-S-*) already exist; skipping.');
        }

        // 2. Historical Purchase Invoices
        if (! PurchaseInvoice::where('invoice_number', 'like', 'HIST-P-%')->exists()) {
            $suppCache = [];
            foreach (Supplier::all(['id', 'name']) as $s) {
                $suppCache[mb_strtolower(trim($s->name))] = $s->id;
            }
            $resolveSupplier = function (string $name, string $city) use (&$suppCache): int {
                $cleanName = trim($name) !== '' ? trim($name) : 'CASH SUPPLIER';
                $key = mb_strtolower($cleanName);
                if (isset($suppCache[$key])) {
                    return $suppCache[$key];
                }
                $s = Supplier::create([
                    'name' => $cleanName,
                    'city' => trim($city) ?: null,
                    'state' => 'Gujarat',
                    'gst_type' => 'Un Register',
                    'status' => true,
                ]);
                $suppCache[$key] = $s->id;
                return $s->id;
            };

            $currentPur = null;
            $flushPur = function () use (&$currentPur, &$stats, $branchId, $resolveSupplier, $resolveItem) {
                if (! $currentPur || empty($currentPur['items'])) {
                    return;
                }
                $seq = $stats['purchase_bills'] + 1;
                $invNo = 'HIST-P-' . str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
                $suppId = $resolveSupplier($currentPur['party'], $currentPur['city']);
                $totalQty = array_sum(array_column($currentPur['items'], 'qty'));
                $invTotal = $currentPur['bill_amount'] > 0
                    ? $currentPur['bill_amount']
                    : array_sum(array_column($currentPur['items'], 'amount'));

                $inv = PurchaseInvoice::create([
                    'invoice_number' => $invNo,
                    'invoice_date' => $currentPur['date'],
                    'supplier_id' => $suppId,
                    'branch_id' => $branchId,
                    'supplier_inv_no' => $currentPur['bill_no'] ?: null,
                    'supplier_inv_date' => $currentPur['date'],
                    'supplier_inv_amount' => round($invTotal, 2),
                    'purchase_type' => 'Local',
                    'c_form' => 'No Forms',
                    'total_qty' => $totalQty,
                    'total_gst' => 0,
                    'total' => round($invTotal, 2),
                    'status' => 'Posted',
                    'remarks' => 'Historical Miracle Import (Supplier Bill #' . $currentPur['bill_no'] . ')',
                ]);

                foreach ($currentPur['items'] as $li) {
                    $item = $resolveItem($li['product'], $li['rate'], false);
                    PurchaseInvoiceItem::create([
                        'purchase_invoice_id' => $inv->id,
                        'item_id' => $item->id,
                        'qty' => $li['qty'],
                        'free_qty' => 0,
                        'cost_price' => $li['rate'],
                        'effective_cost' => $li['rate'],
                        'sell_price' => (float) $item->sell_price,
                        'mrp' => (float) $item->mrp,
                        'disc_percent' => 0,
                        'disc_amount' => 0,
                        'gst_percent' => 0,
                        'gst_tax_amount' => 0,
                        'net_amount' => round($li['amount'], 2),
                    ]);
                    $stats['purchase_items']++;
                }
                $stats['purchase_bills']++;
                $stats['purchase_total'] += $invTotal;
            };

            foreach (array_slice($purchaseDetailRows, 6) as $r) {
                $col0 = trim((string) ($r[0] ?? ''));
                if (strcasecmp($col0, 'Total') === 0) {
                    break;
                }
                if ($col0 !== '') {
                    $flushPur();
                    $currentPur = [
                        'date' => $this->parseExcelDate($r[0])->toDateString(),
                        'bill_no' => trim((string) ($r[1] ?? '')),
                        'cd' => trim((string) ($r[2] ?? '')),
                        'party' => trim((string) ($r[3] ?? '')),
                        'city' => trim((string) ($r[4] ?? '')),
                        'bill_amount' => $this->toFloat($r[5] ?? 0),
                        'items' => [],
                    ];
                }
                $prod = trim((string) ($r[6] ?? ''));
                if ($currentPur && $prod !== '' && strcasecmp($prod, 'Total') !== 0) {
                    $qty = $this->toFloat($r[7] ?? 0);
                    $amt = $this->toFloat($r[9] ?? 0);
                    $rate = $this->toFloat($r[8] ?? 0);
                    if ($qty <= 0 && $amt > 0) {
                        $qty = 1.0;
                        $rate = $rate > 0 ? $rate : $amt;
                    }
                    $currentPur['items'][] = [
                        'product' => $prod,
                        'qty' => $qty,
                        'rate' => $rate,
                        'amount' => $amt,
                    ];
                }
            }
            $flushPur();
        } else {
            $this->warn('Historical Purchase Invoices (HIST-P-*) already exist; skipping.');
        }

        return $stats;
    }
}
