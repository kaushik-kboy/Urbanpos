<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Non-Moving Stock Report — {{ $asOnDate }}</title>
    <style>
        @page { size: A4 landscape; margin: 10mm; }
        * { box-sizing: border-box; font-family: Arial, Helvetica, sans-serif; }
        body { margin: 0; color: #1e293b; font-size: 10px; }
        .header { display: flex; justify-content: space-between; align-items: flex-end; border-bottom: 2px solid #1f497d; padding-bottom: 6px; margin-bottom: 10px; }
        .header h1 { margin: 0; font-size: 16px; color: #1f497d; }
        .meta { font-size: 10px; color: #475569; text-align: right; }
        .summary-grid { display: table; width: 100%; border-collapse: collapse; margin-bottom: 10px; }
        .summary-cell { display: table-cell; border: 1px solid #cbd5e1; padding: 5px 7px; background: #f8fafc; vertical-align: top; }
        .summary-title { font-size: 8.5px; text-transform: uppercase; color: #64748b; font-weight: bold; }
        .summary-val { font-size: 11px; font-weight: bold; color: #0f172a; margin-top: 2px; }
        table.report-table { width: 100%; border-collapse: collapse; }
        table.report-table th, table.report-table td { border: 1px solid #cbd5e1; padding: 4px 5px; }
        table.report-table th { background: #1f497d; color: #ffffff; text-align: left; font-size: 9px; }
        table.report-table th.num, table.report-table td.num { text-align: right; }
        table.report-table tfoot td { background: #eef2ff; font-weight: bold; }
        .no-print { margin-bottom: 10px; }
        @media print { .no-print { display: none; } }
    </style>
</head>
<body onload="window.print()">
    <div class="no-print">
        <button onclick="window.print()">Print / Save PDF</button>
    </div>

    <div class="header">
        <div>
            <h1>Non-Moving Stock Report ({{ $viewMode === 'category' ? 'Summary by Category' : 'Item-wise Detail' }})</h1>
            <div>Identify products not sold for a number of days (based on last sale date &amp; cost price valuation)</div>
        </div>
        <div class="meta">
            <div><strong>As On Date:</strong> {{ \Carbon\Carbon::parse($asOnDate)->format('d M Y') }}</div>
            <div><strong>Branch:</strong> {{ $branchTitle }} &middot; <strong>Bucket:</strong> {{ $selectedBucket === 'all' ? 'All' : ($bucketMeta[$selectedBucket]['label'] ?? $selectedBucket) }}</div>
            <div><strong>Stock Filter:</strong> {{ $onlyInStock ? 'Only In-Stock (> 0)' : 'All Stock Rows' }}</div>
        </div>
    </div>

    <div class="summary-grid">
        <div class="summary-cell">
            <div class="summary-title">Total Stock ({{ $overallSummary['count'] }} SKUs)</div>
            <div class="summary-val">Qty: {{ number_format($overallSummary['qty']) }} | ₹ {{ number_format($overallSummary['value'], 2) }}</div>
        </div>
        @foreach ($bucketSummary as $bCard)
            <div class="summary-cell">
                <div class="summary-title">{{ $bCard['label'] }} ({{ $bCard['count'] }})</div>
                <div class="summary-val">{{ number_format($bCard['qty']) }} | ₹ {{ number_format($bCard['value'], 0) }}</div>
            </div>
        @endforeach
    </div>

    @if ($viewMode === 'category')
        <table class="report-table">
            <thead>
                <tr>
                    <th>#</th>
                    <th>Category</th>
                    <th class="num">Items</th>
                    <th class="num">Total Qty</th>
                    <th class="num">Total Value (₹)</th>
                    <th class="num">0–30 (₹)</th>
                    <th class="num">31–60 (₹)</th>
                    <th class="num">61–90 (₹)</th>
                    <th class="num">91–180 (₹)</th>
                    <th class="num">&gt; 180 (₹)</th>
                    <th class="num">Never Sold (₹)</th>
                    <th class="num">% Share</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($categoryRows as $cat)
                    <tr>
                        <td>{{ $loop->iteration }}</td>
                        <td>{{ $cat['category'] }}</td>
                        <td class="num">{{ number_format($cat['item_count']) }}</td>
                        <td class="num">{{ number_format($cat['qty']) }}</td>
                        <td class="num">{{ number_format($cat['stock_value'], 2) }}</td>
                        @foreach (array_keys($bucketMeta) as $bKey)
                            <td class="num">{{ number_format($cat['bucket_amounts'][$bKey] ?? 0, 2) }}</td>
                        @endforeach
                        <td class="num">{{ number_format($cat['share_pct'], 1) }}%</td>
                    </tr>
                @endforeach
            </tbody>
            <tfoot>
                <tr>
                    <td colspan="2" class="num">Total ({{ $filteredTotals['count'] }} items):</td>
                    <td class="num">{{ number_format($filteredTotals['count']) }}</td>
                    <td class="num">{{ number_format($filteredTotals['qty']) }}</td>
                    <td class="num">{{ number_format($filteredTotals['value'], 2) }}</td>
                    @foreach (array_keys($bucketMeta) as $bKey)
                        <td class="num">{{ number_format($filteredTotals['buckets'][$bKey] ?? 0, 2) }}</td>
                    @endforeach
                    <td class="num">100.0%</td>
                </tr>
            </tfoot>
        </table>
    @else
        <table class="report-table">
            <thead>
                <tr>
                    <th>#</th>
                    <th>Item Code</th>
                    <th>Item Name</th>
                    <th>Brand</th>
                    <th>Category</th>
                    <th>Branch</th>
                    <th class="num">Qty</th>
                    <th class="num">Avg Cost</th>
                    <th class="num">Stock Value</th>
                    <th>Last Sale</th>
                    <th>Days</th>
                    <th class="num">0–30</th>
                    <th class="num">31–60</th>
                    <th class="num">61–90</th>
                    <th class="num">91–180</th>
                    <th class="num">&gt; 180</th>
                    <th class="num">Never Sold</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($filtered as $row)
                    <tr>
                        <td>{{ $loop->iteration }}</td>
                        <td>{{ $row['item_code'] }}</td>
                        <td>{{ $row['item_name'] }}</td>
                        <td>{{ $row['brand'] }}</td>
                        <td>{{ $row['category'] }}</td>
                        <td>{{ $row['branch_name'] }}</td>
                        <td class="num">{{ number_format($row['qty']) }}</td>
                        <td class="num">{{ number_format($row['avg_cost'], 2) }}</td>
                        <td class="num">{{ number_format($row['stock_value'], 2) }}</td>
                        <td>{{ $row['last_sale_display'] }}</td>
                        <td>{{ $row['days_since_sale'] !== null ? ($row['days_since_sale'] . 'd') : 'Never Sold' }}</td>
                        @foreach (array_keys($bucketMeta) as $bKey)
                            <td class="num">{{ ($row['bucket_amounts'][$bKey] ?? 0) > 0 ? number_format($row['bucket_amounts'][$bKey], 2) : '—' }}</td>
                        @endforeach
                    </tr>
                @endforeach
            </tbody>
            <tfoot>
                <tr>
                    <td colspan="6" class="num">Total ({{ $filteredTotals['count'] }} items):</td>
                    <td class="num">{{ number_format($filteredTotals['qty']) }}</td>
                    <td class="num">—</td>
                    <td class="num">{{ number_format($filteredTotals['value'], 2) }}</td>
                    <td colspan="2"></td>
                    @foreach (array_keys($bucketMeta) as $bKey)
                        <td class="num">{{ number_format($filteredTotals['buckets'][$bKey] ?? 0, 2) }}</td>
                    @endforeach
                </tr>
            </tfoot>
        </table>
    @endif
</body>
</html>
