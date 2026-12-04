<?php

namespace App\Console\Commands;

use App\Services\Inventory\BatchStockService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class AuditBatchMrpIntegrity extends Command
{
    protected $signature = 'inventory:audit-batch-mrp
                            {--branch_id= : Limit checks to a single branch ID}
                            {--limit=50 : Maximum rows printed per mismatch table}
                            {--strict : Return non-zero exit code when any mismatch is found}';

    protected $description = 'Read-only integrity audit comparing Stock Transfer, Sales Return, Stock Ledger, and Batch MRP totals';

    public function handle(BatchStockService $batchStockService): int
    {
        $branchId = $this->option('branch_id') ? (int) $this->option('branch_id') : null;
        $limit = max(1, (int) ($this->option('limit') ?: 50));

        $transferMismatches = $this->auditStockTransfers($branchId);
        $returnMismatches = $this->auditSalesReturns($branchId);
        $stockDivergences = $this->auditBranchStockTotals($batchStockService, $branchId);

        $this->line('');
        $this->info('=== Inventory Batch / MRP Integrity Audit (Read-Only) ===');
        if ($branchId) {
            $this->comment("Branch Filter: #{$branchId}");
        }

        $this->reportSection(
            '1. Stock Transfer Items vs Stock Ledger MRP Mismatches',
            ['Transfer #', 'Item ID', 'Movement', 'Transfer Item MRPs', 'Stock Ledger MRPs'],
            $transferMismatches,
            $limit
        );

        $this->reportSection(
            '2. Sales Return Items vs Stock Ledger MRP Mismatches',
            ['Return #', 'Item ID', 'Branch ID', 'Return Item MRPs', 'Stock Ledger MRPs'],
            $returnMismatches,
            $limit
        );

        $this->reportSection(
            '3. ItemStock Quantity vs BatchStockService Total Divergence',
            ['Branch ID', 'Item ID', 'Item Code', 'ItemStock Qty', 'Batch Sum Qty', 'Diff'],
            $stockDivergences,
            $limit
        );

        $totalFindings = count($transferMismatches) + count($returnMismatches) + count($stockDivergences);

        $this->line('');
        if ($totalFindings === 0) {
            $this->info('Audit clean: 0 MRP or batch-stock integrity mismatches found.');
        } else {
            $this->warn(sprintf(
                'Audit found %d total issue(s): transfer_mrp=%d, return_mrp=%d, stock_vs_batch=%d',
                $totalFindings,
                count($transferMismatches),
                count($returnMismatches),
                count($stockDivergences)
            ));
        }

        if ($totalFindings > 0 && $this->option('strict')) {
            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * @return array<int, array<int, string|int>>
     */
    private function auditStockTransfers(?int $branchId): array
    {
        $itemQuery = DB::table('stock_transfer_items as sti')
            ->join('stock_transfers as st', 'st.id', '=', 'sti.stock_transfer_id')
            ->where('st.status', '!=', 'Cancelled')
            ->select([
                'st.id as transfer_id',
                'st.transfer_number',
                'st.status',
                'st.from_branch_id',
                'st.to_branch_id',
                'sti.item_id',
                'sti.batch_no',
                'sti.qty',
                'sti.mrp',
            ]);

        if ($branchId) {
            $itemQuery->where(function ($q) use ($branchId) {
                $q->where('st.from_branch_id', $branchId)
                    ->orWhere('st.to_branch_id', $branchId);
            });
        }

        $itemRows = $itemQuery->get();
        if ($itemRows->isEmpty()) {
            return [];
        }

        $itemBuckets = [];
        $transferMeta = [];
        foreach ($itemRows as $row) {
            $key = $row->transfer_id . '|' . $row->item_id;
            $transferMeta[$key] = [
                'transfer_number' => (string) $row->transfer_number,
                'status' => (string) $row->status,
                'item_id' => (int) $row->item_id,
            ];
            $bucketKey = $this->bucketKey($row->batch_no, (float) ($row->mrp ?? 0));
            $itemBuckets[$key][$bucketKey] = ($itemBuckets[$key][$bucketKey] ?? 0.0) + (float) ($row->qty ?? 0);
        }

        $ledgerQuery = DB::table('stock_ledger as sl')
            ->leftJoin('stock_ledger as rev', 'rev.reversal_of', '=', 'sl.id')
            ->whereNull('sl.reversal_of')
            ->whereNull('rev.id')
            ->where('sl.reference_type', 'App\\Models\\StockTransfer')
            ->whereIn('sl.movement_type', ['TRANSFER_OUT', 'TRANSFER_IN'])
            ->select([
                'sl.reference_id as transfer_id',
                'sl.item_id',
                'sl.movement_type',
                'sl.branch_id',
                'sl.batch_no',
                'sl.mrp',
                'sl.qty_in',
                'sl.qty_out',
            ]);

        if ($branchId) {
            $ledgerQuery->where('sl.branch_id', $branchId);
        }

        $ledgerRows = $ledgerQuery->get();
        $ledgerBuckets = [];
        foreach ($ledgerRows as $row) {
            $key = $row->transfer_id . '|' . $row->item_id;
            $movement = (string) $row->movement_type;
            $qty = $movement === 'TRANSFER_OUT' ? (float) ($row->qty_out ?? 0) : (float) ($row->qty_in ?? 0);
            $bucketKey = $this->bucketKey($row->batch_no, (float) ($row->mrp ?? 0));
            $ledgerBuckets[$key][$movement][$bucketKey] = ($ledgerBuckets[$key][$movement][$bucketKey] ?? 0.0) + $qty;
        }

        $mismatches = [];
        foreach ($itemBuckets as $key => $expectedBuckets) {
            $meta = $transferMeta[$key];
            foreach (['TRANSFER_OUT', 'TRANSFER_IN'] as $movement) {
                if ($movement === 'TRANSFER_IN' && $meta['status'] !== 'Received') {
                    continue;
                }
                if (empty($ledgerBuckets[$key][$movement])) {
                    continue;
                }
                $actualBuckets = $ledgerBuckets[$key][$movement];
                if (!$this->bucketsMatch($expectedBuckets, $actualBuckets)) {
                    $mismatches[] = [
                        $meta['transfer_number'],
                        $meta['item_id'],
                        $movement,
                        $this->formatBuckets($expectedBuckets),
                        $this->formatBuckets($actualBuckets),
                    ];
                }
            }
        }

        return $mismatches;
    }

    /**
     * @return array<int, array<int, string|int>>
     */
    private function auditSalesReturns(?int $branchId): array
    {
        $itemQuery = DB::table('sales_return_items as sri')
            ->join('sales_returns as sr', 'sr.id', '=', 'sri.sales_return_id')
            ->where('sr.status', '!=', 'Cancelled')
            ->select([
                'sr.id as return_id',
                'sr.return_number',
                'sr.branch_id',
                'sri.item_id',
                'sri.batch_no',
                'sri.qty',
                'sri.mrp',
            ]);

        if ($branchId) {
            $itemQuery->where('sr.branch_id', $branchId);
        }

        $itemRows = $itemQuery->get();
        if ($itemRows->isEmpty()) {
            return [];
        }

        $itemBuckets = [];
        $returnMeta = [];
        foreach ($itemRows as $row) {
            $key = $row->return_id . '|' . $row->item_id;
            $returnMeta[$key] = [
                'return_number' => (string) $row->return_number,
                'branch_id' => (int) $row->branch_id,
                'item_id' => (int) $row->item_id,
            ];
            $bucketKey = $this->bucketKey($row->batch_no, (float) ($row->mrp ?? 0));
            $itemBuckets[$key][$bucketKey] = ($itemBuckets[$key][$bucketKey] ?? 0.0) + (float) ($row->qty ?? 0);
        }

        $ledgerQuery = DB::table('stock_ledger as sl')
            ->leftJoin('stock_ledger as rev', 'rev.reversal_of', '=', 'sl.id')
            ->whereNull('sl.reversal_of')
            ->whereNull('rev.id')
            ->where('sl.reference_type', 'App\\Models\\SalesReturn')
            ->where('sl.movement_type', 'SALE_RETURN')
            ->select([
                'sl.reference_id as return_id',
                'sl.item_id',
                'sl.batch_no',
                'sl.mrp',
                'sl.qty_in',
            ]);

        if ($branchId) {
            $ledgerQuery->where('sl.branch_id', $branchId);
        }

        $ledgerRows = $ledgerQuery->get();
        $ledgerBuckets = [];
        foreach ($ledgerRows as $row) {
            $key = $row->return_id . '|' . $row->item_id;
            $bucketKey = $this->bucketKey($row->batch_no, (float) ($row->mrp ?? 0));
            $ledgerBuckets[$key][$bucketKey] = ($ledgerBuckets[$key][$bucketKey] ?? 0.0) + (float) ($row->qty_in ?? 0);
        }

        $mismatches = [];
        foreach ($itemBuckets as $key => $expectedBuckets) {
            if (empty($ledgerBuckets[$key])) {
                continue;
            }
            $actualBuckets = $ledgerBuckets[$key];
            if (!$this->bucketsMatch($expectedBuckets, $actualBuckets)) {
                $meta = $returnMeta[$key];
                $mismatches[] = [
                    $meta['return_number'],
                    $meta['item_id'],
                    $meta['branch_id'],
                    $this->formatBuckets($expectedBuckets),
                    $this->formatBuckets($actualBuckets),
                ];
            }
        }

        return $mismatches;
    }

    /**
     * @return array<int, array<int, string|int>>
     */
    private function auditBranchStockTotals(BatchStockService $batchStockService, ?int $branchId): array
    {
        $query = DB::table('item_stocks as ist')
            ->join('items as it', 'it.id', '=', 'ist.item_id')
            ->where('ist.quantity', '>', 0)
            ->select([
                'ist.id',
                'ist.branch_id',
                'ist.item_id',
                'ist.quantity',
                'it.item_code',
            ]);

        if ($branchId) {
            $query->where('ist.branch_id', $branchId);
        }

        $divergences = [];
        $query->chunkById(500, function ($rows) use ($batchStockService, &$divergences) {
            foreach ($rows as $row) {
                $stockQty = (float) $row->quantity;
                $batchSum = (float) $batchStockService
                    ->getItemBatches((int) $row->item_id, (int) $row->branch_id)
                    ->sum('remaining_qty');

                $diff = $stockQty - $batchSum;
                if (abs($diff) > 0.01) {
                    $divergences[] = [
                        (int) $row->branch_id,
                        (int) $row->item_id,
                        (string) ($row->item_code ?? ''),
                        number_format($stockQty, 2, '.', ''),
                        number_format($batchSum, 2, '.', ''),
                        number_format($diff, 2, '.', ''),
                    ];
                }
            }
        }, 'ist.id', 'id');

        return $divergences;
    }

    private function bucketKey(?string $batchNo, float $mrp): string
    {
        $normalizedBatch = trim((string) $batchNo);
        $normalizedMrp = number_format(round($mrp, 2), 2, '.', '');

        return $normalizedBatch . '@' . $normalizedMrp;
    }

    /**
     * @param array<string, float> $expected
     * @param array<string, float> $actual
     */
    private function bucketsMatch(array $expected, array $actual): bool
    {
        $allKeys = array_unique(array_merge(array_keys($expected), array_keys($actual)));
        foreach ($allKeys as $key) {
            $expQty = (float) ($expected[$key] ?? 0.0);
            $actQty = (float) ($actual[$key] ?? 0.0);
            if (abs($expQty - $actQty) > 0.01) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, float> $buckets
     */
    private function formatBuckets(array $buckets): string
    {
        ksort($buckets);
        $parts = [];
        foreach ($buckets as $key => $qty) {
            [$batch, $mrp] = explode('@', $key, 2);
            $batchLabel = $batch !== '' ? $batch : 'NO-BATCH';
            $parts[] = "{$batchLabel}: ₹{$mrp} x " . rtrim(rtrim(number_format($qty, 2, '.', ''), '0'), '.');
        }

        return implode('; ', $parts);
    }

    /**
     * @param array<int, string> $headers
     * @param array<int, array<int, string|int>> $rows
     */
    private function reportSection(string $title, array $headers, array $rows, int $limit): void
    {
        $this->line('');
        $this->info($title . ' (' . count($rows) . ')');
        if (empty($rows)) {
            $this->line('  OK - None found.');
            return;
        }

        $this->table($headers, array_slice($rows, 0, $limit));
        if (count($rows) > $limit) {
            $this->comment('  Showing first ' . $limit . ' of ' . count($rows) . ' rows (pass --limit= to view more).');
        }
    }
}
