<?php

namespace App\Services\Inventory;

use App\Models\Item;
use App\Models\ItemStock;
use App\Models\OpeningStockItem;
use App\Models\PurchaseInvoiceItem;
use App\Models\SalesBill;
use App\Models\SalesBillItem;
use App\Models\StockLedger;
use App\Models\StockTransferItem;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class BatchStockService
{
    /**
     * Resolves all batches for an item in a branch, preserving:
     * - Batch No
     * - Expiry Date
     * - Purchase Price / Cost
     * - MRP
     * - Sales Price
     * - Purchased Quantity
     * - Remaining Stock Quantity
     *
     * @return Collection<int, array>
     */
    public function getItemBatches(int $itemId, int $branchId, ?int $excludeSalesBillId = null): Collection
    {
        $item = Item::find($itemId);
        if (! $item) {
            return collect();
        }

        // 1. Query tracked batch stock from StockLedger for this branch & item
        $hasMrp = Schema::hasColumn('stock_ledger', 'mrp');
        $selectCols = "COALESCE(NULLIF(TRIM(batch_no), ''), '') as b_no, DATE(exp_date) as exp_date_val";
        if ($hasMrp) {
            $selectCols .= ', COALESCE(ROUND(mrp, 2), 0) as mrp_val';
        }
        $selectCols .= ", SUM(qty_in) - SUM(qty_out) as remaining_qty, SUM(qty_in) as total_in, MIN(CASE WHEN movement_type IN ('PURCHASE_RECEIPT', 'TRANSFER_IN', 'OPENING_STOCK') AND qty_in > 0 THEN id END) as min_inward_id, MIN(CASE WHEN movement_type IN ('PURCHASE_RECEIPT', 'TRANSFER_IN', 'OPENING_STOCK') AND qty_in > 0 THEN DATE(document_date) END) as min_inward_date, MAX(CASE WHEN qty_out > 0 THEN id END) as max_out_id, MAX(CASE WHEN qty_out > 0 THEN DATE(document_date) END) as max_out_date";

        $groupByCols = ['b_no', DB::raw('DATE(exp_date)')];
        if ($hasMrp) {
            $groupByCols[] = 'mrp';
        }

        $ledgerQuery = StockLedger::where('item_id', $itemId)
            ->where('branch_id', $branchId);

        if ($excludeSalesBillId) {
            $ledgerQuery->where(function ($q) use ($excludeSalesBillId) {
                $q->whereNull('reference_type')
                    ->orWhere(function ($sub) use ($excludeSalesBillId) {
                        $sub->whereNotIn('reference_type', ['SalesBill', SalesBill::class])
                            ->orWhere('reference_id', '!=', $excludeSalesBillId);
                    });
            });
        }

        $ledgerRows = $ledgerQuery->selectRaw($selectCols)
            ->groupBy($groupByCols)
            ->get()
            ->sortByDesc(fn ($r) => (float) $r->total_in)
            ->values();

        $ledgerBatchMap = [];
        foreach ($ledgerRows as $lr) {
            $bNo = $lr->b_no ? trim($lr->b_no) : ($lr->batch_no ? trim($lr->batch_no) : '');
            $expStr = $lr->exp_date_val ? trim((string) $lr->exp_date_val) : '';
            $mrpVal = isset($lr->mrp_val) ? (float) $lr->mrp_val : 0.0;
            $lrRemaining = (float) $lr->remaining_qty;
            $lrTotalIn = (float) $lr->total_in;

            // Exclude pre-inward orphan outward ledger entries (e.g. legacy sales posted before the first PURCHASE_RECEIPT
            // of this batch/expiry) so historical debt does not eat into a newly purchased batch's remaining_qty.
            if (! empty($lr->min_inward_id) && ! empty($lr->min_inward_date) && $lrRemaining < $lrTotalIn) {
                $preOutQ = StockLedger::where('item_id', $itemId)
                    ->where('branch_id', $branchId)
                    ->where('id', '<', (int) $lr->min_inward_id)
                    ->whereDate('document_date', '<', (string) $lr->min_inward_date)
                    ->where('qty_out', '>', 0)
                    ->whereRaw("COALESCE(NULLIF(TRIM(batch_no), ''), '') = ?", [$lr->b_no ?? '']);

                if ($lr->exp_date_val) {
                    $preOutQ->whereDate('exp_date', (string) $lr->exp_date_val);
                } else {
                    $preOutQ->whereNull('exp_date');
                }
                if ($hasMrp) {
                    $preOutQ->whereRaw('COALESCE(ROUND(mrp, 2), 0) = ?', [round($mrpVal, 2)]);
                }

                $orphanOut = (float) $preOutQ->sum('qty_out');
                if ($orphanOut > 0) {
                    $lrRemaining += $orphanOut;
                }
            }

            // If bNo is just a formatted date matching expStr (e.g. '30/05/2031' or '2031-05-30' or 'DEFAULT'), treat as unbatched expiry movement.
            // Also normalize 1-2 day UTC timezone drift on exp_date when bNo itself is a dd/mm/yyyy or yyyy-mm-dd expiry label.
            if ($bNo !== '') {
                if (strcasecmp($bNo, 'DEFAULT') === 0) {
                    $bNo = '';
                } elseif ($expStr !== '') {
                    try {
                        $expCarbon = Carbon::parse($expStr)->startOfDay();
                        $expDmy = $expCarbon->format('d/m/Y');
                        if ($bNo === $expStr || $bNo === $expDmy) {
                            $bNo = '';
                        } elseif (preg_match('/^\d{2}\/\d{2}\/\d{4}$/', $bNo)) {
                            $bNoCarbon = Carbon::createFromFormat('d/m/Y', $bNo)->startOfDay();
                            if (abs($bNoCarbon->diffInDays($expCarbon)) <= 7) {
                                $expStr = $bNoCarbon->format('Y-m-d');
                                $bNo = '';
                            }
                        } elseif (preg_match('/^\d{4}-\d{2}-\d{2}$/', $bNo)) {
                            $bNoCarbon = Carbon::createFromFormat('Y-m-d', $bNo)->startOfDay();
                            if (abs($bNoCarbon->diffInDays($expCarbon)) <= 7) {
                                $expStr = $bNoCarbon->format('Y-m-d');
                                $bNo = '';
                            }
                        }
                    } catch (\Throwable) {
                    }
                }
            }

            $baseKey = $bNo !== '' ? $bNo : ($expStr !== '' ? $expStr : 'DEFAULT');
            $exactKey = $mrpVal > 0 ? ($baseKey.'|'.round($mrpVal, 2)) : null;

            $isPreInwardOrphan = function (?array $bucket) use ($lr): bool {
                if (! $bucket || ! empty($lr->min_inward_id)) {
                    return false;
                }
                if (empty($bucket['min_inward_id']) || empty($bucket['min_inward_date'])) {
                    return false;
                }
                if (empty($lr->max_out_id) || empty($lr->max_out_date)) {
                    return false;
                }

                return (int) $lr->max_out_id < (int) $bucket['min_inward_id']
                    && (string) $lr->max_out_date < (string) $bucket['min_inward_date'];
            };

            if ($exactKey !== null) {
                if (! isset($ledgerBatchMap[$exactKey])) {
                    $ledgerBatchMap[$exactKey] = [
                        'remaining' => $lrRemaining,
                        'total_in' => $lrTotalIn,
                        'exp_date' => $expStr,
                        'batch_no' => $bNo,
                        'mrp' => $mrpVal,
                        'assigned' => 0.0,
                        'min_inward_id' => $lr->min_inward_id ? (int) $lr->min_inward_id : null,
                        'min_inward_date' => $lr->min_inward_date ? (string) $lr->min_inward_date : null,
                    ];
                } elseif (! $isPreInwardOrphan($ledgerBatchMap[$exactKey])) {
                    $ledgerBatchMap[$exactKey]['remaining'] += $lrRemaining;
                    $ledgerBatchMap[$exactKey]['total_in'] += $lrTotalIn;
                }
            }

            if (! isset($ledgerBatchMap[$baseKey])) {
                $ledgerBatchMap[$baseKey] = [
                    'remaining' => $lrRemaining,
                    'total_in' => $lrTotalIn,
                    'exp_date' => $expStr,
                    'batch_no' => $bNo,
                    'mrp' => 0.0,
                    'assigned' => 0.0,
                    'min_inward_id' => $lr->min_inward_id ? (int) $lr->min_inward_id : null,
                    'min_inward_date' => $lr->min_inward_date ? (string) $lr->min_inward_date : null,
                ];
            } elseif (! $isPreInwardOrphan($ledgerBatchMap[$baseKey])) {
                $ledgerBatchMap[$baseKey]['remaining'] += $lrRemaining;
                $ledgerBatchMap[$baseKey]['total_in'] += $lrTotalIn;
            }
        }

        if ($excludeSalesBillId) {
            $billHadItemInLedger = StockLedger::where(function ($q) {
                $q->where('reference_type', 'SalesBill')
                    ->orWhere('reference_type', SalesBill::class);
            })
                ->where('reference_id', $excludeSalesBillId)
                ->where('item_id', $itemId)
                ->whereNull('reversal_of')
                ->exists();

            if (! $billHadItemInLedger) {
                // This sales bill was not recorded in StockLedger (e.g. legacy/imported bill).
                // Add back this bill's line item quantities to the corresponding batches in $ledgerBatchMap!
                $billLines = SalesBillItem::where('sales_bill_id', $excludeSalesBillId)
                    ->where('item_id', $itemId)
                    ->get();
                foreach ($billLines as $bl) {
                    $bNo = trim((string) ($bl->batch_no ?? ''));
                    $expStr = ! empty($bl->exp_date) ? substr((string) $bl->exp_date, 0, 10) : '';
                    $mrpVal = (float) ($bl->mrp ?? 0);
                    $baseKey = $bNo !== '' ? $bNo : ($expStr !== '' ? $expStr : 'DEFAULT');
                    $exactKey = $mrpVal > 0 ? ($baseKey.'|'.round($mrpVal, 2)) : null;

                    if ($exactKey !== null) {
                        if (! isset($ledgerBatchMap[$exactKey])) {
                            $ledgerBatchMap[$exactKey] = [
                                'remaining' => (float) $bl->qty,
                                'total_in' => (float) $bl->qty,
                                'is_sales_bill_line' => true,
                                'exp_date' => $expStr,
                                'batch_no' => $bNo,
                                'mrp' => $mrpVal,
                                'assigned' => 0.0,
                            ];
                        } else {
                            $ledgerBatchMap[$exactKey]['remaining'] += (float) $bl->qty;
                            $ledgerBatchMap[$exactKey]['total_in'] += (float) $bl->qty;
                        }
                    }

                    if (! isset($ledgerBatchMap[$baseKey])) {
                        $ledgerBatchMap[$baseKey] = [
                            'remaining' => (float) $bl->qty,
                            'total_in' => (float) $bl->qty,
                            'is_sales_bill_line' => true,
                            'exp_date' => $expStr,
                            'batch_no' => $bNo,
                            'mrp' => 0.0,
                            'assigned' => 0.0,
                        ];
                    } else {
                        $ledgerBatchMap[$baseKey]['remaining'] += (float) $bl->qty;
                        $ledgerBatchMap[$baseKey]['total_in'] += (float) $bl->qty;
                    }
                }
            }
        }

        // 2. Fetch purchase batches strictly from active (live) Purchase Invoices in this branch
        // Historical/imported GRNs (id <= 1023) are legacy purchase records whose physical stock
        // was already captured in closing_stocks as of the go-live cut-off date.
        $piItems = PurchaseInvoiceItem::with('purchaseInvoice')
            ->where('item_id', $itemId)
            ->whereHas('purchaseInvoice', function ($q) use ($branchId) {
                $q->where('branch_id', $branchId);
                if (! app()->runningUnitTests()) {
                    $q->where('purchase_invoices.id', '>=', 1024);
                }
            })
            ->orderBy('id', 'asc')
            ->get();

        // 3. Fetch from Opening Stock strictly in this branch
        $osItems = OpeningStockItem::with('openingStock')
            ->where('item_id', $itemId)
            ->whereHas('openingStock', fn ($q) => $q->where('branch_id', $branchId))
            ->orderBy('id', 'asc')
            ->get();

        // 4. Fetch inward transfers received by this branch
        $stItems = StockTransferItem::with('stockTransfer')
            ->where('item_id', $itemId)
            ->whereHas('stockTransfer', fn ($q) => $q->where('to_branch_id', $branchId)->where('status', 'Received'))
            ->orderBy('id', 'asc')
            ->get();

        // 5. Fetch from Closing Stock (imported UrbanPos TruePOS batches) strictly in this branch
        $csRows = DB::table('closing_stocks')
            ->where(function ($q) use ($itemId, $item) {
                $q->where('item_id', $itemId);
                if ($item->item_code) {
                    $q->orWhere('item_code', $item->item_code);
                }
            })
            ->where('branch_id', $branchId)
            ->orderBy('id', 'asc')
            ->get();

        $csItems = collect();
        if ($csRows->isNotEmpty()) {
            $isDummyBatch = function (?string $b): bool {
                if (empty($b)) {
                    return false;
                }
                $ub = strtoupper(trim($b));
                if (in_array($ub, ['OP1', 'OS1'])) {
                    return true;
                }
                if (preg_match('/^MO\d*$/', $ub)) {
                    return true;
                }

                return false;
            };

            // Check if any real physical (non-dummy) batches exist
            $hasPhysicalBatches = $csRows->some(fn ($cs) => ! $isDummyBatch($cs->batch_no) && (float) $cs->closing_stock > 0);

            // Filter out dummy batches if physical batches exist, or always drop zero/negative dummy adjustments
            $filteredCsRows = $csRows->filter(function ($cs) use ($isDummyBatch, $hasPhysicalBatches) {
                $rawBNo = ! empty($cs->batch_no) ? trim((string) $cs->batch_no) : '';
                if ($isDummyBatch($rawBNo)) {
                    if ($hasPhysicalBatches || (float) $cs->closing_stock <= 0) {
                        return false;
                    }
                }

                return true;
            });

            // For identical raw_batch_no (e.g. OS1: +139 @ 50, -139 @ 70), calculate net stock for that batch_no
            $rawBNoCounts = [];
            $rawBNoSums = [];
            foreach ($filteredCsRows as $cs) {
                $rawBNo = ! empty($cs->batch_no) ? trim((string) $cs->batch_no) : '';
                if ($rawBNo !== '') {
                    $rawBNoCounts[$rawBNo] = ($rawBNoCounts[$rawBNo] ?? 0) + 1;
                    $rawBNoSums[$rawBNo] = ($rawBNoSums[$rawBNo] ?? 0.0) + (float) $cs->closing_stock;
                }
            }

            $consolidatedCs = [];
            foreach ($filteredCsRows as $cs) {
                $rawBNo = ! empty($cs->batch_no) ? trim((string) $cs->batch_no) : '';
                // If multiple rows exist with the exact same batch_no and their sum <= 0, drop them (revaluation cancellation)
                if ($rawBNo !== '' && ($rawBNoCounts[$rawBNo] ?? 0) > 1 && ($rawBNoSums[$rawBNo] ?? 0.0) <= 0.0001) {
                    continue;
                }

                $exp = null;
                if (! empty($cs->expiry_date)) {
                    try {
                        $exp = Carbon::parse($cs->expiry_date)->format('Y-m-d');
                    } catch (\Throwable) {
                        $exp = substr((string) $cs->expiry_date, 0, 10);
                    }
                }
                $mrp = (float) ($cs->mrp ?? 0);
                $cost = (float) ($cs->net_cost ?? 0);
                $qty = (float) ($cs->closing_stock ?? 0);

                // Group key by (exp ?: rawBNo) + MRP for TruePOS parity
                $groupKey = ($exp ?: ($rawBNo ?: 'DEFAULT')).'|'.round($mrp, 2);

                if (! isset($consolidatedCs[$groupKey])) {
                    $consolidatedCs[$groupKey] = (object) [
                        'id' => $cs->id,
                        'batch_no' => $rawBNo ?: ($exp ? Carbon::parse($exp)->format('d/m/Y') : 'Initial Stock'),
                        'raw_batch_no' => $rawBNo,
                        'exp_date' => $exp,
                        'cost_price' => $cost,
                        'sell_price' => $mrp > 0 ? $mrp : (float) ($item->sell_price ?? 0),
                        'mrp' => $mrp,
                        'qty' => $qty,
                        'free_qty' => 0,
                        'source' => 'closing_stock',
                    ];
                } else {
                    $consolidatedCs[$groupKey]->qty += $qty;
                    if (! empty($rawBNo) && empty($consolidatedCs[$groupKey]->raw_batch_no)) {
                        $consolidatedCs[$groupKey]->raw_batch_no = $rawBNo;
                        $consolidatedCs[$groupKey]->batch_no = $rawBNo;
                    }
                }
            }

            // Exclude non-positive if positive batches exist
            $hasPositive = collect($consolidatedCs)->some(fn ($c) => $c->qty > 0.0001);
            if ($hasPositive) {
                $consolidatedCs = array_filter($consolidatedCs, fn ($c) => $c->qty > 0.0001);
            }
            $csItems = collect(array_values($consolidatedCs));
        }

        $allPurchases = $csItems->concat($osItems)->concat($piItems)->concat($stItems);

        // Fallback: If no purchase or transfer records for this specific branch, check across all branches as metadata fallback for exp_date
        $isCrossBranchFallback = false;
        if ($allPurchases->isEmpty()) {
            $isCrossBranchFallback = true;
            $fallbackPi = PurchaseInvoiceItem::with('purchaseInvoice')
                ->where('item_id', $itemId)
                ->whereHas('purchaseInvoice', function ($q) {
                    if (! app()->runningUnitTests()) {
                        $q->where('purchase_invoices.id', '>=', 1024);
                    }
                })
                ->whereNotNull('exp_date')
                ->where('exp_date', '!=', '')
                ->where('exp_date', '!=', '0000-00-00')
                ->orderBy('exp_date', 'asc')
                ->get();
            $fallbackOs = OpeningStockItem::with('openingStock')
                ->where('item_id', $itemId)
                ->whereNotNull('exp_date')
                ->where('exp_date', '!=', '')
                ->where('exp_date', '!=', '0000-00-00')
                ->orderBy('exp_date', 'asc')
                ->get();
            $allPurchases = $fallbackPi->concat($fallbackOs);
        }

        $branchStock = ItemStock::where('item_id', $itemId)->where('branch_id', $branchId)->first();

        $batches = [];
        $unassignedKeys = [];

        foreach ($allPurchases as $p) {
            $rawBNo = ! empty($p->batch_no) ? trim((string) $p->batch_no) : '';
            $exp = null;
            if (! empty($p->exp_date)) {
                try {
                    $exp = Carbon::parse($p->exp_date)->format('Y-m-d');
                } catch (\Throwable) {
                    $exp = substr((string) $p->exp_date, 0, 10);
                }
            }

            if ($p instanceof StockTransferItem) {
                $cost = (float) (($p->unit_cost ?? 0) > 0 ? $p->unit_cost : ($item->cost_price ?? 0));
                $mrp = (float) (($p->mrp ?? 0) > 0 ? $p->mrp : ($item->mrp ?? 0));
                $batchSell = (float) ($p->sell_price ?? 0);
                if ($batchSell <= 0) {
                    $batchSell = (float) ($branchStock && $branchStock->sell_price > 0 ? $branchStock->sell_price : ($item->sell_price ?? ($mrp > 0 ? $mrp : 0)));
                }
                if ($mrp > 0 && $batchSell > $mrp) {
                    $batchSell = $mrp;
                }
                $sell = $batchSell;
                $inQty = (float) ($p->received_qty > 0 ? $p->received_qty : $p->qty);
            } else {
                $cost = (float) (($p->cost_price ?? 0) > 0 ? $p->cost_price : ($item->cost_price ?? 0));

                // 1. MRP: A batch's own recorded MRP is primary. Only fall back to branchStock/item if batch has no MRP.
                $batchMrp = (float) ($p->mrp ?? 0);
                $mrp = $batchMrp > 0 ? $batchMrp : (float) ($branchStock && (float) $branchStock->mrp > 0 ? $branchStock->mrp : ($item->mrp ?? 0));

                // 2. Selling Price: Use batch sell_price, or branchStock sell_price, or item sell_price
                $batchSell = (float) ($p->sell_price ?? 0);
                if ($batchSell <= 0) {
                    $batchSell = (float) ($branchStock && (float) $branchStock->sell_price > 0 ? $branchStock->sell_price : ($item->sell_price ?? 0));
                }
                if ($batchSell <= 0 && $mrp > 0) {
                    $batchSell = $mrp;
                }
                if ($mrp > 0 && $batchSell > $mrp) {
                    $batchSell = $mrp;
                }
                $sell = $batchSell;
                $inQty = (float) ($p->qty ?? 0) + (float) ($p->free_qty ?? 0);
            }

            // If using cross-branch fallback, preserve this branch's own stock pricing if set
            if ($isCrossBranchFallback && $branchStock) {
                if ($branchStock->cost_price > 0) {
                    $cost = (float) $branchStock->cost_price;
                }
                if ($branchStock->sell_price > 0) {
                    $sell = (float) $branchStock->sell_price;
                }
                if ($branchStock->mrp > 0) {
                    $mrp = (float) $branchStock->mrp;
                }
            }

            if ($rawBNo !== '') {
                $displayBatchNo = $rawBNo;
                // Group strictly by physical batch_no, MRP, and expiry date
                $key = 'B_'.$rawBNo.'|'.round($mrp, 2).'|'.($exp ?: '');
            } else {
                if ($exp !== null) {
                    // Purchases/transfers with same expiry date AND same MRP merge into one batch
                    $key = 'EXP_'.$exp.'|'.round($mrp, 2);
                    $displayBatchNo = Carbon::parse($exp)->format('d/m/Y');
                } else {
                    if ($p instanceof PurchaseInvoiceItem && $p->purchaseInvoice) {
                        $invNum = $p->purchaseInvoice->supplier_inv_no ?: $p->purchaseInvoice->invoice_number;
                        $invDate = $p->purchaseInvoice->invoice_date ? Carbon::parse($p->purchaseInvoice->invoice_date)->format('d/m/Y') : null;
                        $displayBatchNo = $invNum ? ($invNum.($invDate ? " ({$invDate})" : '')) : ($invDate ? "Lot {$invDate}" : ('Lot #'.$p->id));
                    } elseif ($p instanceof OpeningStockItem && $p->openingStock) {
                        $osDate = $p->openingStock->opening_date ? Carbon::parse($p->openingStock->opening_date)->format('d/m/Y') : null;
                        $displayBatchNo = $osDate ? "Opening ({$osDate})" : 'Opening Stock';
                    } elseif ($p instanceof StockTransferItem && $p->stockTransfer) {
                        $stNum = $p->stockTransfer->transfer_number;
                        $stDate = $p->stockTransfer->transfer_date ? Carbon::parse($p->stockTransfer->transfer_date)->format('d/m/Y') : null;
                        $displayBatchNo = $stNum ? ($stNum.($stDate ? " ({$stDate})" : '')) : ($stDate ? "Transfer {$stDate}" : ('Transfer #'.$p->id));
                    } else {
                        $displayBatchNo = 'Lot #'.$p->id;
                    }
                    $key = 'SRC_'.(get_class($p) === 'App\Models\StockTransferItem' ? 'ST_' : (get_class($p) === 'App\Models\OpeningStockItem' ? 'OS_' : (isset($p->source) && $p->source === 'closing_stock' ? 'CS_' : 'PI_'))).$p->id.'|'.round($mrp, 2);
                    $unassignedKeys[$key] = true;
                }
            }

            if (! isset($batches[$key])) {
                $batches[$key] = [
                    'item_id' => $itemId,
                    'item_code' => $item->item_code ?: ($item->ean_upc_code ?: ''),
                    'item_name' => $item->name,
                    'batch_no' => $displayBatchNo,
                    'raw_batch_no' => $rawBNo,
                    'exp_date' => $exp,
                    'cost_price' => $cost,
                    'sell_price' => $sell,
                    'mrp' => $mrp,
                    'purchased_qty' => $inQty,
                    'remaining_qty' => 0.0,
                    'source' => ($p instanceof StockTransferItem ? 'transfer' : ($p instanceof OpeningStockItem ? 'opening' : ($p->source ?? 'purchase'))),
                ];
            } else {
                $batches[$key]['purchased_qty'] += $inQty;
                if ($exp && ! $batches[$key]['exp_date']) {
                    $batches[$key]['exp_date'] = $exp;
                }
                if ($sell > 0) {
                    $batches[$key]['sell_price'] = $sell;
                }
                if ($mrp > 0) {
                    $batches[$key]['mrp'] = $mrp;
                }
                if ($cost > 0) {
                    $batches[$key]['cost_price'] = $cost;
                }
            }
        }

        // Count how many purchase batches map to each ledger key
        $matchCounts = [];
        foreach ($batches as $k => $b) {
            $raw = $b['raw_batch_no'] ?? '';
            $bNo = $b['batch_no'] ?? '';
            $exp = $b['exp_date'] ?? '';
            $mrp = (float) ($b['mrp'] ?? 0);

            $exactRaw = ($raw !== '' && $mrp > 0) ? ($raw.'|'.round($mrp, 2)) : null;
            $exactExp = ($raw === '' && $exp !== '' && $mrp > 0) ? ($exp.'|'.round($mrp, 2)) : null;
            $exactBNo = ($bNo !== '' && $mrp > 0) ? ($bNo.'|'.round($mrp, 2)) : null;

            $mk = null;
            if ($exactRaw !== null && isset($ledgerBatchMap[$exactRaw])) {
                $mk = $exactRaw;
            } elseif ($exactExp !== null && isset($ledgerBatchMap[$exactExp])) {
                $mk = $exactExp;
            } elseif ($exactBNo !== null && isset($ledgerBatchMap[$exactBNo])) {
                $mk = $exactBNo;
            } elseif ($raw !== '' && isset($ledgerBatchMap[$raw])) {
                $mk = $raw;
            } elseif ($bNo !== '' && isset($ledgerBatchMap[$bNo])) {
                $mk = $bNo;
            } elseif ($raw === '' && $exp !== '' && isset($ledgerBatchMap[$exp])) {
                $mk = $exp;
            }

            if ($mk !== null) {
                $matchCounts[$mk] = ($matchCounts[$mk] ?? 0) + 1;
            }
        }

        // Apply remaining quantities from StockLedger to matching purchase batches
        $namedBatchRemaining = 0.0;
        $seenMatches = [];
        foreach ($batches as $key => &$bData) {
            $raw = $bData['raw_batch_no'] ?? '';
            $bNo = $bData['batch_no'] ?? '';
            $exp = $bData['exp_date'] ?? '';
            $mrp = (float) ($bData['mrp'] ?? 0);
            $pQty = (float) $bData['purchased_qty'];

            $exactRaw = ($raw !== '' && $mrp > 0) ? ($raw.'|'.round($mrp, 2)) : null;
            $exactExp = ($raw === '' && $exp !== '' && $mrp > 0) ? ($exp.'|'.round($mrp, 2)) : null;
            $exactBNo = ($bNo !== '' && $mrp > 0) ? ($bNo.'|'.round($mrp, 2)) : null;

            $isValidMatch = function (string $candKey) use ($ledgerBatchMap, $bData): bool {
                if (! isset($ledgerBatchMap[$candKey])) {
                    return false;
                }
                if (($bData['source'] ?? '') !== 'closing_stock' && ($ledgerBatchMap[$candKey]['total_in'] ?? 0) <= 0.0001) {
                    $base = $ledgerBatchMap[$candKey]['batch_no'] ?: ($ledgerBatchMap[$candKey]['exp_date'] ?: 'DEFAULT');
                    if ($base !== $candKey && isset($ledgerBatchMap[$base]) && ($ledgerBatchMap[$base]['total_in'] ?? 0) > 0.0001) {
                        return false;
                    }
                }

                return true;
            };

            $matchedKey = null;
            if ($exactRaw !== null && $isValidMatch($exactRaw)) {
                $matchedKey = $exactRaw;
            } elseif ($exactExp !== null && $isValidMatch($exactExp)) {
                $matchedKey = $exactExp;
            } elseif ($exactBNo !== null && $isValidMatch($exactBNo)) {
                $matchedKey = $exactBNo;
            } elseif ($raw !== '' && $isValidMatch($raw)) {
                $matchedKey = $raw;
            } elseif ($bNo !== '' && $isValidMatch($bNo)) {
                $matchedKey = $bNo;
            } elseif ($raw === '' && $exp !== '' && $isValidMatch($exp)) {
                $matchedKey = $exp;
            }

            if ($matchedKey !== null) {
                $seenMatches[$matchedKey] = ($seenMatches[$matchedKey] ?? 0) + 1;
                $isLast = ($seenMatches[$matchedKey] === $matchCounts[$matchedKey]);

                $lTotalIn = (float) ($ledgerBatchMap[$matchedKey]['total_in'] ?? 0);
                $lNetRemaining = (float) ($ledgerBatchMap[$matchedKey]['remaining'] ?? 0);

                // If stock_ledger recorded inward movements (total_in > 0), ledger remaining is standalone for new purchase invoices.
                // But for imported closing_stock or un-receipted stock, stock_ledger only tracked post-migration transactions (-qty_out / +returns),
                // so effective remaining is pQty + lNetRemaining!
                $isClosingStock = ($bData['source'] ?? '') === 'closing_stock';
                $effectiveBatchStock = ($isClosingStock || $lTotalIn <= 0.0001)
                    ? max(0.0, $pQty + $lNetRemaining)
                    : $lNetRemaining;

                $ledgerRem = max(0.0, $effectiveBatchStock - ($ledgerBatchMap[$matchedKey]['assigned'] ?? 0));
                $alloc = $isLast ? $ledgerRem : min($pQty, $ledgerRem);
                $bData['remaining_qty'] = $alloc;
                $ledgerBatchMap[$matchedKey]['assigned'] += $alloc;
                $baseKey = $raw !== '' ? $raw : ($exp !== '' ? $exp : $bNo);
                if ($matchedKey !== $baseKey && $baseKey !== '' && isset($ledgerBatchMap[$baseKey])) {
                    $ledgerBatchMap[$baseKey]['assigned'] += $alloc;
                }
                $namedBatchRemaining += $alloc;
            } elseif (! isset($unassignedKeys[$key])) {
                $bData['remaining_qty'] = $pQty;
                $namedBatchRemaining += $bData['remaining_qty'];
            }
        }
        unset($bData);

        // Also add any batches present in StockLedger not fully assigned to purchases
        // Pass 1: exact (batch_no|mrp) buckets first so multi-MRP batches (e.g. a return at ₹3599 alongside transfer at ₹3399) stay isolated
        foreach ($ledgerBatchMap as $key => $lData) {
            if (! str_contains($key, '|')) {
                continue;
            }
            if (($lData['total_in'] ?? 0) <= 0.0001) {
                continue;
            }
            $unassignedExact = max(0.0, (float) $lData['remaining'] - (float) ($lData['assigned'] ?? 0));
            if ($unassignedExact <= 0.0001) {
                continue;
            }
            $lBNo = $lData['batch_no'] ?: 'DEFAULT';
            if ($lBNo !== '' && $lBNo !== 'DEFAULT') {
                $batchMrp = (float) ($lData['mrp'] ?? 0);
                if ($batchMrp <= 0) {
                    $batchMrp = (float) ($item->mrp ?? 0);
                }
                $batchSell = (float) ($branchStock && (float) $branchStock->sell_price > 0 ? $branchStock->sell_price : ($item->sell_price ?? 0));
                if ($batchSell <= 0 || ($batchMrp > 0 && $batchSell > $batchMrp)) {
                    $batchSell = $batchMrp;
                }
                $baseKey = $lBNo !== '' ? $lBNo : ($lData['exp_date'] ?: 'DEFAULT');
                $batches['L_'.$lBNo.'_'.round($batchMrp, 2)] = [
                    'item_id' => $itemId,
                    'item_code' => $item->item_code ?: ($item->ean_upc_code ?: ''),
                    'item_name' => $item->name,
                    'batch_no' => $lBNo,
                    'raw_batch_no' => $lData['batch_no'] ?: '',
                    'exp_date' => $lData['exp_date'] ?: null,
                    'cost_price' => (float) ($item->cost_price ?? 0),
                    'sell_price' => $batchSell,
                    'mrp' => $batchMrp,
                    'purchased_qty' => $lData['total_in'],
                    'remaining_qty' => $unassignedExact,
                    'source' => 'ledger',
                ];
                $ledgerBatchMap[$key]['assigned'] = ($ledgerBatchMap[$key]['assigned'] ?? 0) + $unassignedExact;
                if ($baseKey !== '' && isset($ledgerBatchMap[$baseKey])) {
                    $ledgerBatchMap[$baseKey]['assigned'] = ($ledgerBatchMap[$baseKey]['assigned'] ?? 0) + $unassignedExact;
                }
                $namedBatchRemaining += $unassignedExact;
            }
        }

        // Pass 2: remaining un-MRP'd / base ledger batches
        foreach ($ledgerBatchMap as $key => $lData) {
            if (str_contains($key, '|')) {
                continue;
            }
            if (($lData['total_in'] ?? 0) <= 0.0001) {
                continue; // Skip outward-only sales ledger entries
            }
            $unassignedInLedger = max(0.0, $lData['remaining'] - ($lData['assigned'] ?? 0));
            if ($unassignedInLedger <= 0) {
                continue; // Fully matched to actual purchases!
            }
            $lBNo = $lData['batch_no'] ?: ($key !== 'DEFAULT' ? $key : '');
            if ($lBNo !== '') {
                $batchMrp = (float) ($lData['mrp'] ?? 0);
                if ($batchMrp <= 0) {
                    foreach ($ledgerBatchMap as $k2 => $l2) {
                        if (str_starts_with($k2, $key.'|') && ($l2['mrp'] ?? 0) > 0) {
                            $batchMrp = (float) $l2['mrp'];
                            break;
                        }
                    }
                }
                if ($batchMrp <= 0) {
                    $batchMrp = (float) ($item->mrp ?? 0);
                }
                $batchSell = (float) ($item->sell_price ?? 0);
                if ($batchSell <= 0 || ($batchMrp > 0 && $batchSell > $batchMrp)) {
                    $batchSell = $batchMrp;
                }

                $batches['L_'.$lBNo] = [
                    'item_id' => $itemId,
                    'item_code' => $item->item_code ?: ($item->ean_upc_code ?: ''),
                    'item_name' => $item->name,
                    'batch_no' => $lBNo,
                    'raw_batch_no' => $lData['batch_no'] ?: '',
                    'exp_date' => $lData['exp_date'] ?: null,
                    'cost_price' => (float) ($item->cost_price ?? 0),
                    'sell_price' => $batchSell,
                    'mrp' => $batchMrp,
                    'purchased_qty' => $lData['total_in'],
                    'remaining_qty' => $unassignedInLedger,
                    'source' => 'ledger',
                ];
                $namedBatchRemaining += $unassignedInLedger;
            }
        }

        // Fetch current physical branch stock
        $currentBranchStock = (float) (ItemStock::where('item_id', $itemId)
            ->where('branch_id', $branchId)
            ->value('quantity') ?? 0);

        if ($excludeSalesBillId) {
            $alreadyInBillStock = (float) (SalesBillItem::where('sales_bill_id', $excludeSalesBillId)
                ->where('item_id', $itemId)
                ->sum('qty') ?? 0);
            $currentBranchStock += $alreadyInBillStock;
        }

        if (empty($ledgerBatchMap) && ! empty($batches)) {
            // FIFO allocation across purchases by expiry date
            $totalIn = array_sum(array_column($batches, 'purchased_qty'));
            $effectiveStock = max(0.0, (float) $currentBranchStock);
            $consumedQty = max(0.0, $totalIn - $effectiveStock);

            $toDeduct = $consumedQty;
            foreach ($batches as &$bData) {
                $batchOrig = (float) $bData['purchased_qty'];
                if ($toDeduct >= $batchOrig) {
                    $bData['remaining_qty'] = 0.0;
                    $toDeduct -= $batchOrig;
                } else {
                    $bData['remaining_qty'] = max(0.0, round($batchOrig - $toDeduct, 3));
                    $toDeduct = 0.0;
                }
            }
            unset($bData);
        }

        // 2. For unassigned / lot purchase batches (where neither batch_no nor expiry was stamped):
        // Remaining unassigned stock is the branch physical stock minus what is in named batches.
        $unassignedAvailable = max(0.0, round($currentBranchStock - $namedBatchRemaining, 3));
        $unassignedCount = count($unassignedKeys);

        if ($unassignedCount > 0) {
            $remToDistribute = $unassignedAvailable;
            $i = 0;
            foreach ($batches as $key => &$bData) {
                if (isset($unassignedKeys[$key])) {
                    $i++;
                    $pQty = (float) $bData['purchased_qty'];
                    if ($i === $unassignedCount) {
                        $bData['remaining_qty'] = $remToDistribute;
                    } else {
                        $alloc = min($pQty, $remToDistribute);
                        $bData['remaining_qty'] = $alloc;
                        $remToDistribute = max(0.0, round($remToDistribute - $alloc, 3));
                    }
                }
            }
            unset($bData);
        } elseif ($unassignedAvailable > 0.0001) {
            // Unbatched physical branch stock exists without explicit unassigned purchase lines.
            // If there's a single active lot without batch_no or expiry, absorb it; otherwise provide Store Stock batch
            $positiveBatchKeys = array_keys(array_filter($batches, fn ($b) => (float) ($b['remaining_qty'] ?? 0) > 0));
            if (count($positiveBatchKeys) === 1 && empty($batches[$positiveBatchKeys[0]]['raw_batch_no']) && empty($batches[$positiveBatchKeys[0]]['exp_date'])) {
                $targetKey = $positiveBatchKeys[0];
                $batches[$targetKey]['remaining_qty'] += $unassignedAvailable;
                $namedBatchRemaining += $unassignedAvailable;
            } else {
                $batches['BRANCH_STOCK'] = [
                    'item_id' => $itemId,
                    'item_code' => $item->item_code ?: ($item->ean_upc_code ?: ''),
                    'item_name' => $item->name,
                    'batch_no' => 'Store Stock',
                    'raw_batch_no' => '',
                    'exp_date' => null,
                    'cost_price' => (float) ($branchStock && $branchStock->cost_price > 0 ? $branchStock->cost_price : ($item->cost_price ?? 0)),
                    'sell_price' => (float) ($branchStock && $branchStock->sell_price > 0 ? $branchStock->sell_price : ($item->sell_price ?? 0)),
                    'mrp' => (float) ($branchStock && $branchStock->mrp > 0 ? $branchStock->mrp : ($item->mrp ?? 0)),
                    'purchased_qty' => $unassignedAvailable,
                    'remaining_qty' => $unassignedAvailable,
                    'source' => 'branch_stock',
                ];
                $namedBatchRemaining += $unassignedAvailable;
            }
        }

        // 3. If no batches exist but branch has physical stock (e.g. from transfer in or manual stock), provide default batch
        if (empty($batches) && $currentBranchStock > 0) {
            $batches['DEFAULT'] = [
                'item_id' => $itemId,
                'item_code' => $item->item_code ?: ($item->ean_upc_code ?: ''),
                'item_name' => $item->name,
                'batch_no' => 'DEFAULT',
                'raw_batch_no' => '',
                'exp_date' => null,
                'cost_price' => (float) ($branchStock && $branchStock->cost_price > 0 ? $branchStock->cost_price : ($item->cost_price ?? 0)),
                'sell_price' => (float) ($branchStock && $branchStock->sell_price > 0 ? $branchStock->sell_price : ($item->sell_price ?? 0)),
                'mrp' => (float) ($branchStock && $branchStock->mrp > 0 ? $branchStock->mrp : ($item->mrp ?? 0)),
                'purchased_qty' => $currentBranchStock,
                'remaining_qty' => $currentBranchStock,
            ];
        }

        if ($currentBranchStock <= 0 && ! ($item->allow_negative_stock ?? false)) {
            foreach ($batches as &$bData) {
                $bData['remaining_qty'] = 0.0;
            }
            unset($bData);
        } elseif ($currentBranchStock > 0) {
            // Safety cap: total batch remaining should never exceed physical branch stock
            $batchTotal = array_sum(array_column($batches, 'remaining_qty'));
            if ($batchTotal > $currentBranchStock) {
                $excess = $batchTotal - $currentBranchStock;
                $todayStr = Carbon::today()->format('Y-m-d');

                // FIFO excess deduction: historical sales/depletion consumed expired & older batches first.
                // Sort batch keys so that expired batches and older batches are deducted first,
                // ensuring remaining physical stock is preserved on active, unexpired batches.
                $deductKeys = array_keys($batches);
                usort($deductKeys, function ($ka, $kb) use ($batches, $todayStr) {
                    $ba = $batches[$ka];
                    $bb = $batches[$kb];
                    $expA = ! empty($ba['exp_date']) ? substr((string) $ba['exp_date'], 0, 10) : '';
                    $expB = ! empty($bb['exp_date']) ? substr((string) $bb['exp_date'], 0, 10) : '';

                    $isExpA = ($expA !== '' && $expA < $todayStr);
                    $isExpB = ($expB !== '' && $expB < $todayStr);

                    // 1. Expired batches are deducted first
                    if ($isExpA !== $isExpB) {
                        return $isExpA ? -1 : 1;
                    }

                    // 2. Source reliability tier (lower number = deducted first)
                    // Closing stock & unassigned branch stock are legacy/imported snapshots where drift occurred.
                    // Active tracked stock (purchase, transfer, ledger) share the same tier so oldest expiry (FIFO) wins.
                    $sourceOrder = [
                        'closing_stock' => 1,
                        'closing' => 1,
                        'branch_stock' => 1,
                        'opening' => 2,
                        'purchase' => 3,
                        'transfer' => 3,
                        'ledger' => 3,
                    ];
                    $srcA = $sourceOrder[$ba['source'] ?? 'purchase'] ?? 3;
                    $srcB = $sourceOrder[$bb['source'] ?? 'purchase'] ?? 3;
                    if ($srcA !== $srcB) {
                        return $srcA <=> $srcB;
                    }

                    // 3. Older expiry dates are deducted before newer expiry dates within same source tier
                    if ($expA !== '' && $expB !== '') {
                        if ($expA !== $expB) {
                            return strcmp($expA, $expB);
                        }
                    } elseif ($expA !== '' && $expB === '') {
                        return -1;
                    } elseif ($expA === '' && $expB !== '') {
                        return 1;
                    }

                    return 0;
                });

                foreach ($deductKeys as $dk) {
                    if ($excess <= 0) {
                        break;
                    }
                    $cur = (float) $batches[$dk]['remaining_qty'];
                    if ($cur <= 0) {
                        continue;
                    }
                    $ded = min($cur, $excess);
                    $batches[$dk]['remaining_qty'] = max(0.0, round($cur - $ded, 3));
                    $excess -= $ded;
                }
            }
        }

        return collect(array_values($batches));
    }

    /**
     * Resolves a single batch's inventory attributes and remaining quantity.
     */
    public function getBatchStock(int $itemId, int $branchId, string $batchNo, ?string $expDate = null, ?float $mrp = null, ?int $excludeSalesBillId = null): ?array
    {
        $batches = $this->getItemBatches($itemId, $branchId, $excludeSalesBillId);

        $found = $batches->first(function ($b) use ($batchNo, $expDate, $mrp) {
            $matchBNo = (strcasecmp(trim((string) $b['batch_no']), trim($batchNo)) === 0
                || strcasecmp(trim((string) ($b['raw_batch_no'] ?? '')), trim($batchNo)) === 0);
            if (! $matchBNo) {
                return false;
            }

            if ($expDate) {
                $bExp = ! empty($b['exp_date']) ? substr((string) $b['exp_date'], 0, 10) : '';
                $cleanExp = substr($expDate, 0, 10);
                if ($bExp && $cleanExp && $bExp !== $cleanExp) {
                    return false;
                }
            }

            if ($mrp !== null && (float) $mrp > 0) {
                $bMrp = (float) ($b['mrp'] ?? 0);
                if ($bMrp > 0 && abs($bMrp - (float) $mrp) > 0.01) {
                    return false;
                }
            }

            return true;
        });

        if (! $found && self::isPlaceholderBatch($batchNo)) {
            $found = $batches->first(function ($b) use ($expDate, $mrp) {
                if ($b['remaining_qty'] <= 0) {
                    return false;
                }
                if ($expDate) {
                    $bExp = ! empty($b['exp_date']) ? substr((string) $b['exp_date'], 0, 10) : '';
                    $cleanExp = substr($expDate, 0, 10);
                    if ($bExp && $cleanExp && $bExp !== $cleanExp) {
                        return false;
                    }
                }
                if ($mrp !== null && (float) $mrp > 0) {
                    $bMrp = (float) ($b['mrp'] ?? 0);
                    if ($bMrp > 0 && abs($bMrp - (float) $mrp) > 0.01) {
                        return false;
                    }
                }

                return true;
            }) ?? $batches->firstWhere('remaining_qty', '>', 0) ?? $batches->first();
        }

        return $found;
    }

    /**
     * Returns true when a batch label represents an unset/synthetic placeholder rather than a real supplier batch.
     */
    public static function isPlaceholderBatch(?string $batchNo): bool
    {
        $norm = strtoupper(trim((string) $batchNo));

        return $norm === ''
            || in_array($norm, ['NA', 'N/A', 'DEFAULT', 'NO BATCH', 'NO-BATCH', 'LOT', 'STORE STOCK', 'INITIAL STOCK', 'OPENING STOCK'], true);
    }

    /**
     * Allocate a requested outward quantity across active source-branch batches in FIFO order
     * (unexpired oldest expiry first, undated next, expired last).
     *
     * @param array<string, float> $consumedByKey Shared allocation cursor across multiple transfer lines.
     * @return array<int, array{batch_no: ?string, exp_date: ?string, mrp: float, sell_price: float, cost_price: float, qty: float}>
     */
    public function allocateFifoBatches(int $itemId, int $branchId, float $requestedQty, array &$consumedByKey = []): array
    {
        if ($requestedQty <= 0) {
            return [];
        }

        $todayStr = Carbon::today()->format('Y-m-d');
        $candidates = $this->getItemBatches($itemId, $branchId)
            ->filter(fn (array $b) => (float) ($b['remaining_qty'] ?? 0) > 0.0001)
            ->values()
            ->all();

        if (empty($candidates)) {
            return [];
        }

        usort($candidates, function (array $a, array $b) use ($todayStr) {
            $expA = ! empty($a['exp_date']) ? substr((string) $a['exp_date'], 0, 10) : '';
            $expB = ! empty($b['exp_date']) ? substr((string) $b['exp_date'], 0, 10) : '';

            $isExpA = ($expA !== '' && $expA < $todayStr);
            $isExpB = ($expB !== '' && $expB < $todayStr);
            if ($isExpA !== $isExpB) {
                return $isExpA ? 1 : -1;
            }

            if ($expA !== '' && $expB !== '') {
                if ($expA !== $expB) {
                    return strcmp($expA, $expB);
                }
            } elseif ($expA !== '' && $expB === '') {
                return -1;
            } elseif ($expA === '' && $expB !== '') {
                return 1;
            }

            return strcmp((string) ($a['batch_no'] ?? ''), (string) ($b['batch_no'] ?? ''));
        });

        $allocations = [];
        $remaining = $requestedQty;

        foreach ($candidates as $cand) {
            if ($remaining <= 0.0001) {
                break;
            }

            $key = $itemId . '|' . trim((string) ($cand['batch_no'] ?? '')) . '|' . ($cand['exp_date'] ?? '') . '|' . round((float) ($cand['mrp'] ?? 0), 2);
            $avail = max(0.0, (float) ($cand['remaining_qty'] ?? 0) - (float) ($consumedByKey[$key] ?? 0.0));
            if ($avail <= 0.0001) {
                continue;
            }

            $take = min($remaining, $avail);
            $consumedByKey[$key] = ($consumedByKey[$key] ?? 0.0) + $take;

            $rawBatch = trim((string) ($cand['raw_batch_no'] ?? ''));
            $finalBatch = ($rawBatch !== '' && ! self::isPlaceholderBatch($rawBatch)) ? $rawBatch : null;

            $allocations[] = [
                'batch_no' => $finalBatch,
                'exp_date' => ! empty($cand['exp_date']) ? substr((string) $cand['exp_date'], 0, 10) : null,
                'mrp' => (float) ($cand['mrp'] ?? 0),
                'sell_price' => (float) ($cand['sell_price'] ?? 0),
                'cost_price' => (float) ($cand['cost_price'] ?? 0),
                'qty' => round($take, 3),
            ];

            $remaining = max(0.0, round($remaining - $take, 3));
        }

        if ($remaining > 0.0001 && ! empty($allocations)) {
            $allocations[] = [
                'batch_no' => null,
                'exp_date' => null,
                'mrp' => (float) ($allocations[0]['mrp'] ?? 0),
                'sell_price' => (float) ($allocations[0]['sell_price'] ?? 0),
                'cost_price' => (float) ($allocations[0]['cost_price'] ?? 0),
                'qty' => round($remaining, 3),
            ];
        }

        return $allocations;
    }
}
