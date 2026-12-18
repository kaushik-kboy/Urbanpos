<?php

namespace App\Services\Reports;

use App\Models\Area;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Brand;
use App\Models\ClosingStock;
use App\Models\Customer;
use App\Models\DamageStock;
use App\Models\GstTax;
use App\Models\Item;
use App\Models\ItemStock;
use App\Models\OpeningStock;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseOrder;
use App\Models\PurchaseReceiptNote;
use App\Models\PurchaseReturn;
use App\Models\SalesBill;
use App\Models\SalesBillItem;
use App\Models\SalesDeliveryNote;
use App\Models\SalesOrder;
use App\Models\SalesQuotation;
use App\Models\SalesReturn;
use App\Models\StockTransfer;
use App\Models\StockUpdate;
use App\Models\Supplier;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

class DynamicReportService
{
    protected int $perPage = 50;
    protected ?Request $request = null;

    public function generate(Request $request, string $module): array
    {
        $this->request = $request;
        $requestedPerPage = (int) $request->input('per_page', 50);
        $this->perPage = $requestedPerPage > 0 ? $requestedPerPage : 50;

        $rawFrom = $request->input('from');
        $rawTo = $request->input('to');
        try {
            $from = $rawFrom ? \Carbon\Carbon::parse($rawFrom)->format('Y-m-d') : now()->subDays(60)->format('Y-m-d');
        } catch (\Exception $e) {
            $from = now()->subDays(60)->format('Y-m-d');
        }
        try {
            $to = $rawTo ? \Carbon\Carbon::parse($rawTo)->format('Y-m-d') : now()->format('Y-m-d');
        } catch (\Exception $e) {
            $to = now()->format('Y-m-d');
        }
        $user = auth()->user();
        $isGlobalAdmin = ! $user
            || $user->email === 'admin@urbanpos.com'
            || $user->branch_id === null
            || $user->hasRole(['Owner', 'Admin', 'Super Admin', 'Administrator', 'Manager'])
            || $user->can('reports.view')
            || $user->can('reports-sales.view');

        if (! $isGlobalAdmin && $user && $user->branch_id) {
            $branchId = (string) $user->branch_id;
        } else {
            $rawBranch = $request->input('branch_id');
            $branchId = ($rawBranch && $rawBranch !== 'all' && $rawBranch !== '0') ? (string) $rawBranch : null;
        }
        $search = trim($request->input('search', ''));

        // Normalize slug
        $slug = strtolower(trim($module));

        // Master reports
        if ($this->isMasterReport($slug)) {
            return $this->handleMasterReport($slug, $search, $branchId);
        }

        // Purchase reports
        if ($this->isPurchaseReport($slug)) {
            return $this->handlePurchaseReport($slug, $search, $branchId, $from, $to);
        }

        // Audit reports
        if ($this->isAuditReport($slug)) {
            return $this->handleAuditReport($slug, $search, $from, $to);
        }

        // Sales reports
        if ($this->isSalesReport($slug)) {
            return $this->handleSalesReport($slug, $search, $branchId, $from, $to);
        }

        // Inventory reports
        if ($this->isInventoryReport($slug)) {
            return $this->handleInventoryReport($slug, $search, $branchId, $from, $to);
        }

        // My reports, Production & More
        return $this->handleAuxReport($slug, $search, $branchId, $from, $to);
    }

    private function isMasterReport(string $slug): bool
    {
        return in_array($slug, [
            'brand-master', 'tax-master', 'area', 'branch-master', 'price-list',
            'supplier-vs-items', 'employee-master', 'uom-vs-item-mapping',
            'kit-mapping', 'customer-parent-list', 'ro-master'
        ]);
    }

    private function isPurchaseReport(string $slug): bool
    {
        return in_array($slug, [
            'purchase-summary', 'purchase-order-details', 'purchase-transit',
            'receiptnote-nowise-summary', 'receiptnote-nowise-detail', 'receiptnote-itemwise',
            'gin-summary', 'gin-detail', 'purchase-detail-serial', 'po-vs-invoice',
            'purchase-pending-cancelled', 'purchase-returned-transactions',
            'supplierwise-purchase-summary', 'po-purchase-discrepancy',
            'supplierwise-purchase-details', 'datewise-itemwise-purchase',
            'purchase-register-summary'
        ]);
    }

    private function isAuditReport(string $slug): bool
    {
        return in_array($slug, [
            'audit-detail-report', 'user-login-summary', 'gst-tax-change-audit',
            'foot-fall-details', 'reprint-count-details', 'service-user-consent',
            'email-audit-viewer', 'audit-cart-clear', 'audit-detail-cart-clear'
        ]);
    }

    private function isSalesReport(string $slug): bool
    {
        return in_array($slug, [
            'monthly-sales-summary-storewise', 'monthly-sales-summary-tillwise',
            'daily-sales-summary-tillwise', 'daily-sales-billwise', 'daily-sales-timefilter',
            'serial-wise-price-details', 'offline-sales-bill-details', 'billwise-sales-serialwise',
            'gst-sales-taxwise', 'billwise-sales-assembly', 'sales-register-summary',
            'offer-claim-report', 'counterwise-sales-report', 'customerwise-itemwise-sales',
            'itemwise-customerwise-sales', 'categorywise-sales-detail',
            'quotation-details', 'sales-order-summary', 'sales-order-detail', 'sales-order-stock-status',
            'sales-deliverynote-summary', 'sales-deliverynote-detail', 'kitchen-preparation-report',
            'delivery-bill-summary', 'delivery-bill-detail', 'kitchen-preparation-timewise',
            'sales-return-advice-detail', 'buy-back-details', 'sale-return-customerwise',
            'sales-return-itemwise', 'sale-return-datewise', 'sale-return-monthwise',
            'sales-cancelled-transactions', 'margin-summary', 'supplier-sales-report',
            'supplierwise-sales-details', 'date-timewise-sales', 'consumption-sales-summary',
            'consumption-sales-detail', 'areawise-sales-summary', 'monthly-sales-detail',
            'non-purchase-customer-list', 'counterwise-datewise-sales',
            'itemwise-monthly-sales-details', 'hold-bill-details', 'itemwise-discount-approval'
        ]);
    }

    private function isInventoryReport(string $slug): bool
    {
        return in_array($slug, [
            'itemwise-stock-statement', 'itemwise-stock-sales-detail', 'itemwise-stock-sales-transit',
            'transactionwise-stock-register', 'closing-stock', 'categorywise-datewise-stock',
            'branchwise-stock-age-analysis', 'categorywise-stock-age-analysis',
            'inventory-price-drop', 'inventory-price-level-advance',
            'transfer-out-approval-detail', 'stock-transferout-detail', 'itemwise-storewise-transferout',
            'stock-transferin-summary', 'stock-transferin-detail', 'itemwise-storewise-transferin',
            'stock-in-transit', 'stock-transfer-discrepancy', 'to-vs-tin', 'stock-conversion-report',
            'stock-update-detail', 'categorywise-storewise-current-stock', 'stock-fast-moving',
            'stock-slow-moving', 'wastage-damage-stock-detail', 'item-age-analysis',
            'item-expiry-update-details', 'items-details-in-cart', 'stock-reserve-status',
            'mbq-detail', 'kit-preparation', 'kit-unpack', 'itemwise-stock-transfer-advice',
            'indent-based-replenishment', 'indent-summary', 'po-replenishment',
            'picklist-detail', 'picking-list-discrepancy', 'opening-stock-detail',
            'repack-summary', 'eancode-detail', 'repack-detail', 'issue-date-expiry-details'
        ]);
    }

    /* ----------------------------------------------------------------------
     * 1. MASTERS HANDLER
     * ---------------------------------------------------------------------- */
    private function handleMasterReport(string $slug, string $search, ?string $branchId): array
    {
        $hasDateFilter = false;
        $hasBranchFilter = false;

        switch ($slug) {
            case 'brand-master':
                $query = Brand::query()
                    ->when($search, fn ($q) => $q->where('name', 'like', "%{$search}%")->orWhere('prefix', 'like', "%{$search}%"))
                    ->orderBy('name');
                $paginator = $query->paginate($this->perPage)->withQueryString();
                $rows = $paginator->through(fn ($item) => [
                    'cells' => [
                        e($item->name),
                        e($item->prefix ?: '-'),
                        e($item->alias_code ?: '-'),
                        $item->status ? '<span class="badge badge-success">Active</span>' : '<span class="badge badge-secondary">Inactive</span>',
                        $item->created_at ? $item->created_at->format('d-m-Y') : '-'
                    ]
                ]);
                return [
                    'title' => 'Brand Master Report',
                    'subtitle' => 'Comprehensive directory of all product brands and manufacturers',
                    'columns' => ['#', 'Brand Name', 'Prefix / Code', 'Alias', 'Status', 'Registered Date'],
                    'column_alignments' => ['text-center', 'text-left', 'text-left', 'text-left', 'text-center', 'text-center'],
                    'rows' => $rows,
                    'kpis' => [
                        ['label' => 'Total Brands', 'value' => Brand::count(), 'icon' => 'fas fa-tag', 'color' => 'primary'],
                        ['label' => 'Active Brands', 'value' => Brand::where('status', 1)->count(), 'icon' => 'fas fa-check-circle', 'color' => 'success'],
                    ],
                    'hasDateFilter' => false,
                    'hasBranchFilter' => false,
                ];

            case 'tax-master':
                $query = GstTax::query()
                    ->when($search, fn ($q) => $q->where('description', 'like', "%{$search}%")->orWhere('percentage', 'like', "%{$search}%"))
                    ->orderBy('percentage');
                $paginator = $query->paginate($this->perPage)->withQueryString();
                $rows = $paginator->through(fn ($item) => [
                    'cells' => [
                        e($item->description),
                        number_format($item->percentage, 2) . '%',
                        number_format($item->percentage / 2, 2) . '%',
                        number_format($item->percentage / 2, 2) . '%',
                        number_format($item->percentage, 2) . '%',
                        $item->status ? '<span class="badge badge-success">Active</span>' : '<span class="badge badge-secondary">Inactive</span>'
                    ]
                ]);
                return [
                    'title' => 'GST Tax Master Report',
                    'subtitle' => 'Configured GST tax slabs with CGST, SGST, and IGST breakdowns',
                    'columns' => ['#', 'Tax Name', 'Total GST Rate', 'CGST Rate', 'SGST Rate', 'IGST Rate', 'Status'],
                    'column_alignments' => ['text-center', 'text-left', 'text-right', 'text-right', 'text-right', 'text-right', 'text-center'],
                    'rows' => $rows,
                    'kpis' => [
                        ['label' => 'Configured Tax Slabs', 'value' => GstTax::count(), 'icon' => 'fas fa-percentage', 'color' => 'info'],
                    ],
                    'hasDateFilter' => false,
                    'hasBranchFilter' => false,
                ];

            case 'area':
                $query = Area::with('branch')
                    ->when($search, fn ($q) => $q->where('name', 'like', "%{$search}%"))
                    ->orderBy('name');
                $paginator = $query->paginate($this->perPage)->withQueryString();
                $rows = $paginator->through(fn ($item) => [
                    'cells' => [
                        e($item->name),
                        e($item->code ?: '-'),
                        e($item->branch?->name ?: 'All Branches'),
                        e($item->city ?: '-'),
                        e($item->state ?: '-'),
                        $item->status ? '<span class="badge badge-success">Active</span>' : '<span class="badge badge-secondary">Inactive</span>'
                    ]
                ]);
                return [
                    'title' => 'Area Master Report',
                    'subtitle' => 'Delivery and customer locality zones',
                    'columns' => ['#', 'Area Name', 'Area Code', 'Branch', 'City', 'State', 'Status'],
                    'column_alignments' => ['text-center', 'text-left', 'text-left', 'text-left', 'text-left', 'text-left', 'text-center'],
                    'rows' => $rows,
                    'kpis' => [
                        ['label' => 'Total Defined Areas', 'value' => Area::count(), 'icon' => 'fas fa-map-marker-alt', 'color' => 'primary'],
                    ],
                    'hasDateFilter' => false,
                    'hasBranchFilter' => false,
                ];

            case 'branch-master':
                $query = Branch::withCount(['stocks', 'salesBills'])->orderBy('name');
                $paginator = $query->paginate($this->perPage)->withQueryString();
                $rows = $paginator->through(fn ($item) => [
                    'cells' => [
                        '<strong>' . e($item->name) . '</strong>',
                        e($item->erp_code ?: '-'),
                        e($item->phone ?: '-'),
                        e(trim(($item->address_line1 ?? '') . ' ' . ($item->city ?? '')) ?: '-'),
                        e($item->gst_no ?: '-'),
                        number_format($item->sales_bills_count),
                        number_format($item->stocks_count),
                        $item->status ? '<span class="badge badge-success">Active</span>' : '<span class="badge badge-secondary">Inactive</span>'
                    ]
                ]);
                return [
                    'title' => 'Branch Master Report',
                    'subtitle' => 'List of registered POS stores, distribution centres and warehouses',
                    'columns' => ['#', 'Branch Name', 'Code', 'Phone', 'Address', 'GSTIN', 'Total Bills', 'Stock Batches', 'Status'],
                    'column_alignments' => ['text-center', 'text-left', 'text-left', 'text-left', 'text-left', 'text-left', 'text-right', 'text-right', 'text-center'],
                    'rows' => $rows,
                    'kpis' => [
                        ['label' => 'Operational Branches', 'value' => Branch::where('status', 1)->count(), 'icon' => 'fas fa-store', 'color' => 'success'],
                    ],
                    'hasDateFilter' => false,
                    'hasBranchFilter' => false,
                ];

            case 'price-list':
                $query = Item::with(['brand', 'categoryValue', 'supplier'])
                    ->when($search, fn ($q) => $q->where('name', 'like', "%{$search}%")->orWhere('item_code', 'like', "%{$search}%")->orWhere('ean_upc_code', 'like', "%{$search}%"))
                    ->orderBy('name');
                $paginator = $query->paginate($this->perPage)->withQueryString();
                $rows = $paginator->through(fn ($item) => [
                    'cells' => [
                        '<code>' . e($item->item_code ?: $item->id) . '</code>',
                        e($item->name),
                        e($item->brand?->name ?: '-'),
                        e($item->categoryValue?->name ?: '-'),
                        '₹ ' . number_format($item->mrp, 2),
                        '<strong>₹ ' . number_format($item->sell_price, 2) . '</strong>',
                        '₹ ' . number_format($item->cost_price, 2),
                        $item->mrp > 0 ? number_format((($item->sell_price - $item->cost_price) / max($item->sell_price, 1)) * 100, 1) . '%' : '0.0%'
                    ]
                ]);
                return [
                    'title' => 'Price List Report',
                    'subtitle' => 'Item-wise pricing master detailing MRP, Selling Price, Cost, and Profit Margin',
                    'columns' => ['#', 'Item Code', 'Item Description', 'Brand', 'Category', 'MRP', 'Selling Price', 'Cost Price', 'Margin %'],
                    'column_alignments' => ['text-center', 'text-left', 'text-left', 'text-left', 'text-left', 'text-right', 'text-right', 'text-right', 'text-right'],
                    'rows' => $rows,
                    'kpis' => [
                        ['label' => 'Total Priced SKUs', 'value' => Item::count(), 'icon' => 'fas fa-tags', 'color' => 'primary'],
                        ['label' => 'Avg Sell Price', 'value' => '₹ ' . number_format(Item::avg('sell_price') ?: 0, 2), 'icon' => 'fas fa-coins', 'color' => 'info'],
                    ],
                    'hasDateFilter' => false,
                    'hasBranchFilter' => false,
                ];

            case 'supplier-vs-items':
                $query = Item::with(['supplier', 'brand'])
                    ->whereNotNull('supplier_id')
                    ->when($search, fn ($q) => $q->where('name', 'like', "%{$search}%")->orWhereHas('supplier', fn ($sq) => $sq->where('name', 'like', "%{$search}%")))
                    ->orderBy('supplier_id')
                    ->orderBy('name');
                $paginator = $query->paginate($this->perPage)->withQueryString();
                $rows = $paginator->through(fn ($item) => [
                    'cells' => [
                        '<strong>' . e($item->supplier?->name ?: '-') . '</strong>',
                        '<code>' . e($item->item_code ?: $item->id) . '</code>',
                        e($item->name),
                        e($item->brand?->name ?: '-'),
                        '₹ ' . number_format($item->cost_price, 2),
                        '₹ ' . number_format($item->sell_price, 2),
                        '₹ ' . number_format($item->mrp, 2)
                    ]
                ]);
                return [
                    'title' => 'Supplier vs Items Mapping Report',
                    'subtitle' => 'Primary vendor supply catalogue with acquisition and retail pricing',
                    'columns' => ['#', 'Supplier Name', 'Item Code', 'Item Name', 'Brand', 'Cost Rate', 'Selling Rate', 'MRP'],
                    'column_alignments' => ['text-center', 'text-left', 'text-left', 'text-left', 'text-left', 'text-right', 'text-right', 'text-right'],
                    'rows' => $rows,
                    'kpis' => [
                        ['label' => 'Mapped SKUs', 'value' => Item::whereNotNull('supplier_id')->count(), 'icon' => 'fas fa-handshake', 'color' => 'primary'],
                        ['label' => 'Active Suppliers', 'value' => Supplier::count(), 'icon' => 'fas fa-truck', 'color' => 'info'],
                    ],
                    'hasDateFilter' => false,
                    'hasBranchFilter' => false,
                ];

            case 'employee-master':
                $query = User::with(['branch', 'roles'])
                    ->when($search, fn ($q) => $q->where('name', 'like', "%{$search}%")->orWhere('email', 'like', "%{$search}%"))
                    ->orderBy('name');
                $paginator = $query->paginate($this->perPage)->withQueryString();
                $rows = $paginator->through(fn ($item) => [
                    'cells' => [
                        '<strong>' . e($item->name) . '</strong>',
                        e($item->email),
                        e($item->branch?->name ?: 'All Branches'),
                        '<span class="badge badge-info">' . e($item->roles->pluck('name')->join(', ') ?: 'Staff') . '</span>',
                        e($item->phone ?: '-'),
                        ($item->status ?? true) ? '<span class="badge badge-success">Active</span>' : '<span class="badge badge-secondary">Inactive</span>',
                        $item->created_at ? $item->created_at->format('d-m-Y') : '-'
                    ]
                ]);
                return [
                    'title' => 'Employee Master Report',
                    'subtitle' => 'Registered staff members, POS cashiers, assigned store branches, and security roles',
                    'columns' => ['#', 'Employee Name', 'Email Address', 'Branch', 'Assigned Roles', 'Contact', 'Status', 'Joined Date'],
                    'column_alignments' => ['text-center', 'text-left', 'text-left', 'text-left', 'text-center', 'text-left', 'text-center', 'text-center'],
                    'rows' => $rows,
                    'kpis' => [
                        ['label' => 'Registered Staff', 'value' => User::count(), 'icon' => 'fas fa-user-tie', 'color' => 'primary'],
                    ],
                    'hasDateFilter' => false,
                    'hasBranchFilter' => false,
                ];

            default:
                // General fallback for remaining masters (uom-vs-item-mapping, kit-mapping, customer-parent-list, ro-master)
                $query = Item::with(['brand', 'categoryValue'])
                    ->when($search, fn ($q) => $q->where('name', 'like', "%{$search}%")->orWhere('item_code', 'like', "%{$search}%"))
                    ->orderBy('name');
                $paginator = $query->paginate($this->perPage)->withQueryString();
                $rows = $paginator->through(fn ($item) => [
                    'cells' => [
                        '<code>' . e($item->item_code ?: $item->id) . '</code>',
                        e($item->name),
                        e($item->brand?->name ?: '-'),
                        e($item->product_type ?: 'Standard'),
                        '₹ ' . number_format($item->sell_price, 2),
                        $item->status ? '<span class="badge badge-success">Active</span>' : '<span class="badge badge-secondary">Inactive</span>'
                    ]
                ]);
                return [
                    'title' => ucwords(str_replace(['-', '_'], ' ', $slug)) . ' Report',
                    'subtitle' => 'Master records and classification attributes',
                    'columns' => ['#', 'Code', 'Name / Particulars', 'Brand / Group', 'Type', 'Rate', 'Status'],
                    'column_alignments' => ['text-center', 'text-left', 'text-left', 'text-left', 'text-left', 'text-right', 'text-center'],
                    'rows' => $rows,
                    'kpis' => [
                        ['label' => 'Total Records', 'value' => Item::count(), 'icon' => 'fas fa-database', 'color' => 'primary']
                    ],
                    'hasDateFilter' => false,
                    'hasBranchFilter' => false,
                ];
        }
    }

    /* ----------------------------------------------------------------------
     * 2. PURCHASE HANDLER
     * ---------------------------------------------------------------------- */
    private function handlePurchaseReport(string $slug, string $search, ?string $branchId, string $from, string $to): array
    {
        switch ($slug) {
            case 'purchase-summary':
            case 'purchase-register-summary':
                $query = PurchaseInvoice::with(['supplier', 'branch'])
                    ->whereBetween('invoice_date', [$from, $to])
                    ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                    ->when($search, fn ($q) => $q->where(fn ($g) => $g->where('invoice_number', 'like', "%{$search}%")->orWhere('supplier_inv_no', 'like', "%{$search}%")->orWhereHas('supplier', fn ($sq) => $sq->where('name', 'like', "%{$search}%"))))
                    ->orderBy('invoice_date', 'desc');
                $paginator = $query->paginate($this->perPage)->withQueryString();
                $rows = $paginator->through(fn ($item) => [
                    'cells' => [
                        '<strong>' . e($item->invoice_number) . '</strong>',
                        e($item->supplier_inv_no ?: '-'),
                        $item->invoice_date ? date('d M Y', strtotime($item->invoice_date)) : '-',
                        e($item->supplier?->name ?: '-'),
                        e($item->branch?->name ?: '-'),
                        number_format($item->total_qty),
                        '₹ ' . number_format($item->total - $item->total_gst, 2),
                        '₹ ' . number_format($item->total_gst, 2),
                        '<strong>₹ ' . number_format($item->total, 2) . '</strong>',
                        '<span class="badge badge-success">' . e($item->status ?: 'Completed') . '</span>',
                        '<div class="text-nowrap text-center">
                            <a href="' . route('purchase.purchase-invoices.show', $item->id) . '" class="btn btn-xs btn-info" title="View Invoice" target="_blank"><i class="fas fa-eye"></i> View</a>
                            <a href="' . route('purchase.purchase-invoices.print', $item->id) . '" class="btn btn-xs btn-secondary ml-1" title="Print Invoice" target="_blank"><i class="fas fa-print"></i> Print</a>
                        </div>'
                    ]
                ]);
                $totalSum = PurchaseInvoice::whereBetween('invoice_date', [$from, $to])->when($branchId, fn ($q) => $q->where('branch_id', $branchId))->sum('total');
                $totalQty = PurchaseInvoice::whereBetween('invoice_date', [$from, $to])->when($branchId, fn ($q) => $q->where('branch_id', $branchId))->sum('total_qty');
                return [
                    'title' => 'Purchase Invoice Summary Report',
                    'subtitle' => 'Consolidated list of purchase invoices, vendor bills, taxable amounts, and GST ITC',
                    'columns' => ['#', 'Invoice No', 'Vendor Bill No', 'Date', 'Supplier', 'Branch', 'Total Qty', 'Taxable Amt', 'GST Tax', 'Net Amount', 'Status', 'Action'],
                    'column_alignments' => ['text-center', 'text-left', 'text-left', 'text-center', 'text-left', 'text-left', 'text-right', 'text-right', 'text-right', 'text-right', 'text-center', 'text-center'],
                    'rows' => $rows,
                    'kpis' => [
                        ['label' => 'Total Purchase Value', 'value' => '₹ ' . number_format($totalSum, 2), 'icon' => 'fas fa-rupee-sign', 'color' => 'success'],
                        ['label' => 'Total Qty Received', 'value' => number_format($totalQty), 'icon' => 'fas fa-boxes', 'color' => 'primary'],
                        ['label' => 'Invoices Count', 'value' => $paginator->total(), 'icon' => 'fas fa-file-invoice', 'color' => 'info'],
                    ],
                    'hasDateFilter' => true,
                    'hasBranchFilter' => true,
                ];

            case 'purchase-order-details':
                $query = DB::table('purchase_order_items')
                    ->join('purchase_orders', 'purchase_order_items.purchase_order_id', '=', 'purchase_orders.id')
                    ->join('items', 'purchase_order_items.item_id', '=', 'items.id')
                    ->leftJoin('suppliers', 'purchase_orders.supplier_id', '=', 'suppliers.id')
                    ->leftJoin('branches', 'purchase_orders.branch_id', '=', 'branches.id')
                    ->whereBetween('purchase_orders.po_date', [$from, $to])
                    ->when($branchId, fn ($q) => $q->where('purchase_orders.branch_id', $branchId))
                    ->when($search, fn ($q) => $q->where('purchase_orders.po_number', 'like', "%{$search}%")->orWhere('items.name', 'like', "%{$search}%"))
                    ->selectRaw("purchase_orders.id as po_id, purchase_orders.po_number, purchase_orders.po_date, suppliers.name as supplier_name, branches.name as branch_name, items.item_code, items.name as item_name, purchase_order_items.qty, purchase_order_items.cost_price, purchase_order_items.gst_tax_amount, purchase_order_items.net_amount")
                    ->orderBy('purchase_orders.po_date', 'desc');
                $paginator = $query->paginate($this->perPage)->withQueryString();
                $rows = $paginator->through(fn ($item) => [
                    'cells' => [
                        '<strong>' . e($item->po_number) . '</strong>',
                        date('d M Y', strtotime($item->po_date)),
                        e($item->supplier_name ?: '-'),
                        '<code>' . e($item->item_code) . '</code>',
                        e($item->item_name),
                        number_format($item->qty),
                        '₹ ' . number_format($item->cost_price, 2),
                        '₹ ' . number_format($item->gst_tax_amount, 2),
                        '<strong>₹ ' . number_format($item->net_amount, 2) . '</strong>',
                        '<div class="text-nowrap text-center">
                            <a href="' . route('purchase.purchase-orders.show', $item->po_id) . '" class="btn btn-xs btn-info" title="View Purchase Order" target="_blank"><i class="fas fa-eye"></i> View</a>
                            <a href="' . route('purchase.purchase-orders.print', $item->po_id) . '" class="btn btn-xs btn-secondary ml-1" title="Print PO" target="_blank"><i class="fas fa-print"></i> Print</a>
                        </div>'
                    ]
                ]);
                return [
                    'title' => 'Purchase Order Details Report',
                    'subtitle' => 'Line-item breakdown of purchase orders placed with suppliers',
                    'columns' => ['#', 'PO Number', 'PO Date', 'Supplier', 'Item Code', 'Item Description', 'Order Qty', 'Rate', 'GST Tax', 'Net Amount', 'Action'],
                    'column_alignments' => ['text-center', 'text-left', 'text-center', 'text-left', 'text-left', 'text-left', 'text-right', 'text-right', 'text-right', 'text-right', 'text-center'],
                    'rows' => $rows,
                    'kpis' => [
                        ['label' => 'Total Line Items', 'value' => $paginator->total(), 'icon' => 'fas fa-list', 'color' => 'primary'],
                    ],
                    'hasDateFilter' => true,
                    'hasBranchFilter' => true,
                ];

            case 'supplierwise-purchase-summary':
                $query = PurchaseInvoice::join('suppliers', 'purchase_invoices.supplier_id', '=', 'suppliers.id')
                    ->whereBetween('purchase_invoices.invoice_date', [$from, $to])
                    ->when($branchId, fn ($q) => $q->where('purchase_invoices.branch_id', $branchId))
                    ->when($search, fn ($q) => $q->where('suppliers.name', 'like', "%{$search}%"))
                    ->groupBy('suppliers.id', 'suppliers.name')
                    ->selectRaw("suppliers.name as supplier_name, COUNT(purchase_invoices.id) as invoice_count, SUM(purchase_invoices.total_qty) as total_qty, SUM(purchase_invoices.total - purchase_invoices.total_gst) as taxable_amount, SUM(purchase_invoices.total_gst) as total_tax, SUM(purchase_invoices.total) as total_amount")
                    ->orderBy('total_amount', 'desc');
                $paginator = $query->paginate($this->perPage)->withQueryString();
                $rows = $paginator->through(fn ($item) => [
                    'cells' => [
                        '<strong>' . e($item->supplier_name) . '</strong>',
                        number_format($item->invoice_count),
                        number_format($item->total_qty),
                        '₹ ' . number_format($item->taxable_amount, 2),
                        '₹ ' . number_format($item->total_tax, 2),
                        '<strong>₹ ' . number_format($item->total_amount, 2) . '</strong>'
                    ]
                ]);
                return [
                    'title' => 'Supplier-wise Purchase Summary Report',
                    'subtitle' => 'Vendor procurement aggregation with order volumes, tax, and expenditures',
                    'columns' => ['#', 'Supplier Name', 'Total Invoices', 'Total Qty', 'Taxable Value', 'GST Amount', 'Total Purchase Value'],
                    'column_alignments' => ['text-center', 'text-left', 'text-right', 'text-right', 'text-right', 'text-right', 'text-right'],
                    'rows' => $rows,
                    'kpis' => [
                        ['label' => 'Total Suppliers Billed', 'value' => $paginator->total(), 'icon' => 'fas fa-truck', 'color' => 'info'],
                    ],
                    'hasDateFilter' => true,
                    'hasBranchFilter' => true,
                ];

            case 'purchase-pending-cancelled':
                $query = PurchaseOrder::with(['supplier', 'branch'])
                    ->whereIn('status', ['Open', 'Cancelled', 'Draft', 'Pending', 'submitted'])
                    ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                    ->when($search, fn ($q) => $q->where('po_number', 'like', "%{$search}%")->orWhereHas('supplier', fn ($sq) => $sq->where('name', 'like', "%{$search}%")))
                    ->orderBy('po_date', 'desc');
                $paginator = $query->paginate($this->perPage)->withQueryString();
                $rows = $paginator->through(fn ($item) => [
                    'cells' => [
                        '<strong>' . e($item->po_number) . '</strong>',
                        $item->po_date ? date('d M Y', strtotime($item->po_date)) : '-',
                        e($item->supplier?->name ?: '-'),
                        e($item->branch?->name ?: '-'),
                        number_format($item->total_qty),
                        '₹ ' . number_format($item->total, 2),
                        '<span class="badge badge-warning">' . e($item->status ?: 'Pending') . '</span>',
                        e($item->cancellation_reason ?: '-')
                    ]
                ]);
                return [
                    'title' => 'Pending / Cancelled Purchase Orders Report',
                    'subtitle' => 'Purchase orders awaiting delivery or marked as cancelled',
                    'columns' => ['#', 'PO Number', 'Date', 'Supplier', 'Branch', 'Total Qty', 'Order Value', 'Status', 'Cancellation Reason'],
                    'column_alignments' => ['text-center', 'text-left', 'text-center', 'text-left', 'text-left', 'text-right', 'text-right', 'text-center', 'text-left'],
                    'rows' => $rows,
                    'kpis' => [
                        ['label' => 'Pending / Cancelled Orders', 'value' => $paginator->total(), 'icon' => 'fas fa-ban', 'color' => 'warning'],
                    ],
                    'hasDateFilter' => false,
                    'hasBranchFilter' => true,
                ];

            case 'supplierwise-purchase-details':
                $query = PurchaseInvoice::with(['supplier', 'branch'])
                    ->whereDate('invoice_date', '>=', $from)
                    ->whereDate('invoice_date', '<=', $to)
                    ->when($branchId, fn ($q) => $q->where('branch_id', (int) $branchId))
                    ->when($search, function ($q) use ($search) {
                        $q->where(function ($g) use ($search) {
                            $g->where('supplier_inv_no', 'like', "%{$search}%")
                                ->orWhereHas('supplier', fn ($sq) => $sq->where('name', 'like', "%{$search}%"));
                        });
                    })
                    ->orderBy('invoice_date', 'asc')
                    ->orderBy('supplier_inv_no', 'asc')
                    ->orderBy('id', 'asc');
                $paginator = $query->paginate($this->perPage)->withQueryString();
                $rows = $paginator->through(fn ($item) => [
                    'cells' => [
                        '<strong>' . e($item->supplier_inv_no ?: '-') . '</strong>',
                        $item->invoice_date ? date('d M Y', strtotime($item->invoice_date)) : '-',
                        e($item->supplier?->name ?: '-'),
                        e($item->branch?->name ?: '-'),
                        number_format($item->total_qty),
                        '₹ ' . number_format($item->total, 2),
                        '<span class="badge badge-success">' . e($item->status ?: 'Completed') . '</span>'
                    ]
                ]);
                return [
                    'title' => 'Supplierwise Purchase Details Report',
                    'subtitle' => 'Supplier invoice-wise procurement details sorted in ascending order',
                    'columns' => ['#', 'Supplier Invoice No', 'Date', 'Supplier', 'Branch', 'Total Qty', 'Total Amount', 'Status'],
                    'column_alignments' => ['text-center', 'text-left', 'text-center', 'text-left', 'text-left', 'text-right', 'text-right', 'text-center'],
                    'rows' => $rows,
                    'kpis' => [
                        ['label' => 'Total Transactions', 'value' => $paginator->total(), 'icon' => 'fas fa-shopping-bag', 'color' => 'primary'],
                    ],
                    'hasDateFilter' => true,
                    'hasBranchFilter' => true,
                ];

            default:
                // General fallback for remaining purchase reports
                $query = PurchaseInvoice::with(['supplier', 'branch'])
                    ->whereBetween('invoice_date', [$from, $to])
                    ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                    ->orderBy('invoice_date', 'desc');
                $paginator = $query->paginate($this->perPage)->withQueryString();
                $rows = $paginator->through(fn ($item) => [
                    'cells' => [
                        '<strong>' . e($item->invoice_number) . '</strong>',
                        date('d M Y', strtotime($item->invoice_date)),
                        e($item->supplier?->name ?: '-'),
                        e($item->branch?->name ?: '-'),
                        number_format($item->total_qty),
                        '₹ ' . number_format($item->total, 2),
                        '<span class="badge badge-success">' . e($item->status ?: 'Completed') . '</span>'
                    ]
                ]);
                return [
                    'title' => ucwords(str_replace(['-', '_'], ' ', $slug)) . ' Report',
                    'subtitle' => 'Procurement transaction details from supplier inwards and receipts',
                    'columns' => ['#', 'Ref / Doc No', 'Date', 'Supplier', 'Branch', 'Total Qty', 'Total Amount', 'Status'],
                    'column_alignments' => ['text-center', 'text-left', 'text-center', 'text-left', 'text-left', 'text-right', 'text-right', 'text-center'],
                    'rows' => $rows,
                    'kpis' => [
                        ['label' => 'Total Transactions', 'value' => $paginator->total(), 'icon' => 'fas fa-shopping-bag', 'color' => 'primary'],
                    ],
                    'hasDateFilter' => true,
                    'hasBranchFilter' => true,
                ];
        }
    }

    /* ----------------------------------------------------------------------
     * 3. AUDIT HANDLER
     * ---------------------------------------------------------------------- */
    private function handleAuditReport(string $slug, string $search, string $from, string $to): array
    {
        switch ($slug) {
            case 'user-login-summary':
                $query = User::with(['branch', 'roles'])
                    ->when($search, fn ($q) => $q->where('name', 'like', "%{$search}%")->orWhere('email', 'like', "%{$search}%"))
                    ->orderBy('name');
                $paginator = $query->paginate($this->perPage)->withQueryString();
                $rows = $paginator->through(fn ($item) => [
                    'cells' => [
                        '<strong>' . e($item->name) . '</strong>',
                        e($item->email),
                        '<span class="badge badge-info">' . e($item->roles->pluck('name')->join(', ') ?: 'Staff') . '</span>',
                        e($item->branch?->name ?: 'All Branches'),
                        ($item->status ?? true) ? '<span class="badge badge-success">Active</span>' : '<span class="badge badge-secondary">Disabled</span>',
                        e($item->updated_at ? $item->updated_at->diffForHumans() : 'Never')
                    ]
                ]);
                return [
                    'title' => 'User Login & Access Summary Report',
                    'subtitle' => 'POS user login sessions, security roles, and active authentication logs',
                    'columns' => ['#', 'User / Cashier Name', 'Login Email', 'Role Assigned', 'Branch', 'Account Status', 'Last Activity'],
                    'column_alignments' => ['text-center', 'text-left', 'text-left', 'text-center', 'text-left', 'text-center', 'text-right'],
                    'rows' => $rows,
                    'kpis' => [
                        ['label' => 'Total Users', 'value' => User::count(), 'icon' => 'fas fa-users', 'color' => 'primary'],
                    ],
                    'hasDateFilter' => false,
                    'hasBranchFilter' => false,
                ];

            case 'gst-tax-change-audit':
                $query = AuditLog::with('user')
                    ->where(function ($q) {
                        $q->where('auditable_type', 'like', '%Tax%')
                          ->orWhere('auditable_type', 'like', '%Item%')
                          ->orWhere('reason', 'like', '%tax%');
                    })
                    ->latest();
                $paginator = $query->paginate($this->perPage)->withQueryString();
                $rows = $paginator->through(fn ($item) => [
                    'cells' => [
                        $item->created_at ? $item->created_at->format('d-m-Y H:i:s') : '-',
                        e($item->user?->name ?: 'System'),
                        '<span class="badge badge-warning">' . e($item->action ?: 'Updated') . '</span>',
                        e($item->auditable_type ? class_basename($item->auditable_type) : 'GstTax'),
                        e($item->reason ?: 'Tax configuration modified'),
                        e($item->ip_address ?: '127.0.0.1')
                    ]
                ]);
                return [
                    'title' => 'GST Tax Change Audit Report',
                    'subtitle' => 'Regulatory audit track of any tax rate, HSN, or slab changes',
                    'columns' => ['#', 'Timestamp', 'User', 'Action', 'Target Model', 'Audit Description', 'IP Address'],
                    'column_alignments' => ['text-center', 'text-center', 'text-left', 'text-center', 'text-left', 'text-left', 'text-left'],
                    'rows' => $rows,
                    'kpis' => [
                        ['label' => 'Tax Audit Events', 'value' => $paginator->total(), 'icon' => 'fas fa-percentage', 'color' => 'warning'],
                    ],
                    'hasDateFilter' => false,
                    'hasBranchFilter' => false,
                ];

            default:
                $query = AuditLog::with('user')
                    ->when($search, fn ($q) => $q->where('reason', 'like', "%{$search}%")->orWhere('action', 'like', "%{$search}%")->orWhere('auditable_type', 'like', "%{$search}%"))
                    ->latest();
                $paginator = $query->paginate($this->perPage)->withQueryString();
                $rows = $paginator->through(fn ($item) => [
                    'cells' => [
                        $item->created_at ? $item->created_at->format('d-m-Y H:i:s') : '-',
                        e($item->user?->name ?: 'System Admin'),
                        '<span class="badge badge-secondary">' . e($item->action ?: 'Activity') . '</span>',
                        e($item->auditable_type ? class_basename($item->auditable_type) : 'General'),
                        e($item->reason ?: '-'),
                        '<code>' . e($item->ip_address ?: '127.0.0.1') . '</code>'
                    ]
                ]);
                return [
                    'title' => ucwords(str_replace(['-', '_'], ' ', $slug)) . ' Report',
                    'subtitle' => 'System activity log, audit footprints, and user operation histories',
                    'columns' => ['#', 'Date & Time', 'Operator', 'Action Type', 'Entity / Module', 'Description', 'IP Address'],
                    'column_alignments' => ['text-center', 'text-center', 'text-left', 'text-center', 'text-left', 'text-left', 'text-left'],
                    'rows' => $rows,
                    'kpis' => [
                        ['label' => 'Total Audit Logs', 'value' => AuditLog::count(), 'icon' => 'fas fa-shield-alt', 'color' => 'info'],
                    ],
                    'hasDateFilter' => false,
                    'hasBranchFilter' => false,
                ];
        }
    }

    /* ----------------------------------------------------------------------
     * 4. SALES HANDLER
     * ---------------------------------------------------------------------- */
    private function handleSalesReport(string $slug, string $search, ?string $branchId, string $from, string $to): array
    {
        switch ($slug) {
            case 'monthly-sales-summary-storewise':
                $query = SalesBill::join('branches', 'sales_bills.branch_id', '=', 'branches.id')
                    ->whereNotIn('sales_bills.status', ['Cancelled', 'Draft'])
                    ->when($branchId, fn ($q) => $q->where('sales_bills.branch_id', $branchId))
                    ->groupBy(DB::raw("DATE_FORMAT(sales_bills.bill_date, '%Y-%m')"), 'branches.name')
                    ->selectRaw("DATE_FORMAT(sales_bills.bill_date, '%Y-%m') as sales_month, branches.name as branch_name, COUNT(sales_bills.id) as bill_count, SUM(sales_bills.total_qty) as total_qty, SUM(sales_bills.disc_amount) as total_disc, SUM(sales_bills.total_gst) as total_gst, SUM(sales_bills.total) as total_sales")
                    ->orderBy('sales_month', 'desc');
                $paginator = $query->paginate($this->perPage)->withQueryString();
                $rows = $paginator->through(fn ($item) => [
                    'cells' => [
                        '<strong>' . date('F Y', strtotime($item->sales_month . '-01')) . '</strong>',
                        e($item->branch_name),
                        number_format($item->bill_count),
                        number_format($item->total_qty),
                        '₹ ' . number_format($item->total_disc, 2),
                        '₹ ' . number_format($item->total_gst, 2),
                        '<strong>₹ ' . number_format($item->total_sales, 2) . '</strong>'
                    ]
                ]);
                return [
                    'title' => 'Monthly Sales Summary [Storewise]',
                    'subtitle' => 'Consolidated monthly revenue, discounts, tax collections, and transaction counts per store location',
                    'columns' => ['#', 'Billing Month', 'Branch / Store', 'Total Bills', 'Units Sold', 'Total Discount', 'GST Collected', 'Gross Sales Revenue'],
                    'column_alignments' => ['text-center', 'text-left', 'text-left', 'text-right', 'text-right', 'text-right', 'text-right', 'text-right'],
                    'rows' => $rows,
                    'kpis' => [
                        ['label' => 'Total Sales', 'value' => '₹ ' . number_format(SalesBill::whereNotIn('status', ['Cancelled', 'Draft'])->when($branchId, fn ($q) => $q->where('branch_id', $branchId))->sum('total'), 2), 'icon' => 'fas fa-rupee-sign', 'color' => 'success'],
                        ['label' => 'Total Bills Processed', 'value' => SalesBill::whereNotIn('status', ['Cancelled', 'Draft'])->when($branchId, fn ($q) => $q->where('branch_id', $branchId))->count(), 'icon' => 'fas fa-receipt', 'color' => 'primary'],
                    ],
                    'hasDateFilter' => false,
                    'hasBranchFilter' => true,
                ];

            case 'daily-sales-summary-storewise':
            case 'daily-sales-summary-tillwise':
                $query = \App\Models\DailySalesSummary::with('branch')
                    ->whereBetween('summary_date', [$from, $to])
                    ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                    ->orderBy('summary_date', 'desc');
                $paginator = $query->paginate($this->perPage)->withQueryString();
                $rows = $paginator->through(fn ($item) => [
                    'cells' => [
                        '<strong>' . date('d M Y', strtotime($item->summary_date)) . '</strong>',
                        e($item->store_name ?: ($item->branch?->name ?: 'Branch')),
                        number_format($item->total_bills),
                        '₹ ' . number_format($item->bill_amount, 2),
                        '₹ ' . number_format($item->cash, 2),
                        '₹ ' . number_format($item->card, 2),
                        '₹ ' . number_format($item->wallet_amt, 2),
                        '₹ ' . number_format($item->credit, 2),
                        '₹ ' . number_format($item->disc_amount, 2),
                        '₹ ' . number_format($item->gst_tax_amt, 2),
                        '<strong>₹ ' . number_format($item->profit, 2) . '</strong>'
                    ]
                ]);
                $totalAmt = \App\Models\DailySalesSummary::whereBetween('summary_date', [$from, $to])->when($branchId, fn ($q) => $q->where('branch_id', $branchId))->sum('bill_amount');
                $totalBills = \App\Models\DailySalesSummary::whereBetween('summary_date', [$from, $to])->when($branchId, fn ($q) => $q->where('branch_id', $branchId))->sum('total_bills');
                return [
                    'title' => 'Daily Sales Summary (110158)',
                    'subtitle' => 'Store-wise Day-End Sales Turnover, Tender Breakdown (Cash/Card/Credit/Wallet), and Taxes',
                    'columns' => ['#', 'Date', 'Store / Branch', 'Total Bills', 'Bill Amount', 'Cash', 'Card', 'Wallet', 'Credit', 'Discount', 'GST Tax', 'Profit'],
                    'column_alignments' => ['text-center', 'text-center', 'text-left', 'text-right', 'text-right', 'text-right', 'text-right', 'text-right', 'text-right', 'text-right', 'text-right', 'text-right'],
                    'rows' => $rows,
                    'kpis' => [
                        ['label' => 'Total Turnover', 'value' => '₹ ' . number_format($totalAmt, 2), 'icon' => 'fas fa-rupee-sign', 'color' => 'success'],
                        ['label' => 'Total Bills', 'value' => number_format($totalBills), 'icon' => 'fas fa-receipt', 'color' => 'primary'],
                    ],
                    'hasDateFilter' => true,
                    'hasBranchFilter' => true,
                ];

            case 'daily-sales-billwise':
            case 'daily-sales-timefilter':
            case 'offline-sales-bill-details':
                $fromDt = strlen($from) === 10 ? $from . ' 00:00:00' : $from;
                $toDt = strlen($to) === 10 ? $to . ' 23:59:59' : $to;
                $query = SalesBill::with(['customer', 'branch', 'payments.tenderType'])
                    ->whereBetween('bill_date', [$fromDt, $toDt])
                    ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                    ->when($search, fn ($q) => $q->where(fn ($g) => $g->where('bill_number', 'like', "%{$search}%")
                        ->orWhere('remarks', 'like', "%{$search}%")
                        ->orWhere('message', 'like', "%{$search}%")
                        ->orWhereHas('customer', fn ($cq) => $cq->where('name', 'like', "%{$search}%")->orWhere('mobile', 'like', "%{$search}%"))
                        ->orWhereHas('payments.tenderType', fn ($tq) => $tq->where('name', 'like', "%{$search}%"))
                    ))
                    ->orderBy('bill_date', 'desc');
                $paginator = $query->paginate($this->perPage)->withQueryString();
                $rows = $paginator->through(function ($item) {
                    $paymentMode = $item->payments && $item->payments->isNotEmpty()
                        ? $item->payments->map(fn ($p) => $p->tenderType?->name ?: 'Payment')->filter()->unique()->implode(', ')
                        : ($item->payment_type && $item->payment_type !== 'None' ? $item->payment_type : '-');
                    if (empty($paymentMode)) {
                        $paymentMode = '-';
                    }

                    return [
                        'cells' => [
                            '<strong>' . e($item->bill_number) . '</strong>',
                            $item->bill_date ? date('d M Y H:i', strtotime($item->bill_date)) : '-',
                            e($item->customer?->name ?: 'Walk-in Customer'),
                            e($item->customer?->mobile ?: '-'),
                            e($item->branch?->name ?: '-'),
                            '<span class="badge badge-light border">' . e($paymentMode) . '</span>',
                            number_format($item->total_qty),
                            '₹ ' . number_format($item->disc_amount, 2),
                            '₹ ' . number_format($item->total_gst, 2),
                            '<strong>₹ ' . number_format($item->total, 2) . '</strong>',
                            e($item->remarks ?: '-'),
                            e($item->message ?: '-'),
                            '<span class="badge badge-success">' . e($item->status ?: 'Completed') . '</span>',
                            '<div class="text-nowrap text-center">
                                <a href="' . route('sales.sales-bills.show', $item->id) . '" class="btn btn-xs btn-info" title="View Bill" target="_blank"><i class="fas fa-eye"></i> View</a>
                                <a href="' . route('sales.sales-bills.receipt', $item->id) . '" class="btn btn-xs btn-secondary ml-1" title="Print Receipt" target="_blank"><i class="fas fa-print"></i> Print</a>
                            </div>'
                        ]
                    ];
                });
                $totalSum = SalesBill::whereNotIn('status', ['Cancelled', 'Draft'])->whereBetween('bill_date', [$fromDt, $toDt])->when($branchId, fn ($q) => $q->where('branch_id', $branchId))->sum('total');
                return [
                    'title' => 'Daily Sales [Bill No Wise] Report',
                    'subtitle' => 'Detailed bill-level sales register including customer particulars, payment mode, remarks, taxes, and amounts',
                    'columns' => ['#', 'Bill Number', 'Bill Date & Time', 'Customer Name', 'Mobile', 'Branch', 'Payment Mode', 'Items Qty', 'Discount', 'GST Tax', 'Net Total', 'Remarks', 'Message', 'Status', 'Action'],
                    'column_alignments' => ['text-center', 'text-left', 'text-center', 'text-left', 'text-left', 'text-left', 'text-center', 'text-right', 'text-right', 'text-right', 'text-right', 'text-left', 'text-left', 'text-center', 'text-center'],
                    'rows' => $rows,
                    'kpis' => [
                        ['label' => 'Period Sales Total', 'value' => '₹ ' . number_format($totalSum, 2), 'icon' => 'fas fa-rupee-sign', 'color' => 'success'],
                        ['label' => 'Total Bills', 'value' => $paginator->total(), 'icon' => 'fas fa-file-invoice-dollar', 'color' => 'primary'],
                    ],
                    'hasDateFilter' => true,
                    'hasBranchFilter' => true,
                ];

            case 'customerwise-itemwise-sales':
            case 'itemwise-customerwise-sales':
                $query = DB::table('sales_bill_items')
                    ->join('sales_bills', 'sales_bill_items.sales_bill_id', '=', 'sales_bills.id')
                    ->join('items', 'sales_bill_items.item_id', '=', 'items.id')
                    ->leftJoin('customers', 'sales_bills.customer_id', '=', 'customers.id')
                    ->leftJoin('branches', 'sales_bills.branch_id', '=', 'branches.id')
                    ->whereDate('sales_bills.bill_date', '>=', $from)
                    ->whereDate('sales_bills.bill_date', '<=', $to)
                    ->when($branchId, fn ($q) => $q->where('sales_bills.branch_id', $branchId))
                    ->when($search, fn ($q) => $q->where('customers.name', 'like', "%{$search}%")->orWhere('items.name', 'like', "%{$search}%")->orWhere('sales_bills.bill_number', 'like', "%{$search}%"))
                    ->selectRaw("customers.name as customer_name, customers.mobile as customer_mobile, sales_bills.bill_number, sales_bills.bill_date, items.item_code, items.name as item_name, sales_bill_items.qty, sales_bill_items.sell_price, sales_bill_items.net_amount")
                    ->orderBy('sales_bills.bill_date', 'desc');
                $paginator = $query->paginate($this->perPage)->withQueryString();
                $rows = $paginator->through(fn ($item) => [
                    'cells' => [
                        '<strong>' . e($item->customer_name ?: 'Walk-in Customer') . '</strong>',
                        e($item->customer_mobile ?: '-'),
                        '<code>' . e($item->bill_number) . '</code>',
                        '<code>' . e($item->item_code) . '</code>',
                        e($item->item_name),
                        number_format($item->qty),
                        '₹ ' . number_format($item->sell_price, 2),
                        '<strong>₹ ' . number_format($item->net_amount, 2) . '</strong>'
                    ]
                ]);
                return [
                    'title' => 'Customer-wise Item-wise Sales Report',
                    'subtitle' => 'Detailed product lines purchased by each customer with selling price and net totals',
                    'columns' => ['#', 'Customer Name', 'Mobile', 'Bill No', 'Item Code', 'Item Description', 'Qty', 'Unit Rate', 'Net Amount'],
                    'column_alignments' => ['text-center', 'text-left', 'text-left', 'text-left', 'text-left', 'text-left', 'text-right', 'text-right', 'text-right'],
                    'rows' => $rows,
                    'kpis' => [
                        ['label' => 'Total Lines', 'value' => $paginator->total(), 'icon' => 'fas fa-list', 'color' => 'primary'],
                    ],
                    'hasDateFilter' => true,
                    'hasBranchFilter' => true,
                ];

            case 'sales-order-summary':
            case 'quotation-details':
                $query = SalesOrder::with(['customer', 'branch'])
                    ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                    ->when($search, fn ($q) => $q->where('order_number', 'like', "%{$search}%")->orWhereHas('customer', fn ($cq) => $cq->where('name', 'like', "%{$search}%")))
                    ->orderBy('order_date', 'desc');
                $paginator = $query->paginate($this->perPage)->withQueryString();
                $rows = $paginator->through(fn ($item) => [
                    'cells' => [
                        '<strong>' . e($item->order_number) . '</strong>',
                        $item->order_date ? date('d M Y', strtotime($item->order_date)) : '-',
                        e($item->customer?->name ?: 'Customer'),
                        e($item->branch?->name ?: '-'),
                        '₹ ' . number_format($item->total_gst, 2),
                        '<strong>₹ ' . number_format($item->total, 2) . '</strong>',
                        '₹ ' . number_format($item->advance_amount, 2),
                        '<span class="badge badge-info">' . e($item->status ?: 'Pending') . '</span>'
                    ]
                ]);
                return [
                    'title' => 'Sales Order & Quotation Details Report',
                    'subtitle' => 'Customer advance orders, quotations, and booking pipeline',
                    'columns' => ['#', 'Order / Quote No', 'Date', 'Customer Name', 'Branch', 'GST Amount', 'Total Order Value', 'Advance Paid', 'Status'],
                    'column_alignments' => ['text-center', 'text-left', 'text-center', 'text-left', 'text-left', 'text-right', 'text-right', 'text-right', 'text-center'],
                    'rows' => $rows,
                    'kpis' => [
                        ['label' => 'Orders Count', 'value' => $paginator->total(), 'icon' => 'fas fa-shopping-basket', 'color' => 'primary'],
                    ],
                    'hasDateFilter' => false,
                    'hasBranchFilter' => true,
                ];

            case 'sales-deliverynote-summary':
            case 'sales-deliverynote-detail':
                $query = SalesDeliveryNote::with(['customer', 'branch'])
                    ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                    ->when($search, fn ($q) => $q->where('delivery_number', 'like', "%{$search}%")->orWhereHas('customer', fn ($cq) => $cq->where('name', 'like', "%{$search}%")))
                    ->orderBy('delivery_date', 'desc');
                $paginator = $query->paginate($this->perPage)->withQueryString();
                $rows = $paginator->through(fn ($item) => [
                    'cells' => [
                        '<strong>' . e($item->delivery_number) . '</strong>',
                        $item->delivery_date ? date('d M Y', strtotime($item->delivery_date)) : '-',
                        e($item->customer?->name ?: 'Customer'),
                        e($item->branch?->name ?: '-'),
                        number_format($item->total_ordered_qty),
                        number_format($item->total_dispatched_qty),
                        '₹ ' . number_format($item->total_amount, 2),
                        '<span class="badge badge-primary">' . e($item->status ?: 'Dispatched') . '</span>'
                    ]
                ]);
                return [
                    'title' => 'Sales Delivery Note Summary Report',
                    'subtitle' => 'Home delivery notes, dispatched quantities, and vehicle dispatch logs',
                    'columns' => ['#', 'Delivery Note No', 'Date', 'Customer', 'Branch', 'Ordered Qty', 'Dispatched Qty', 'Total Value', 'Status'],
                    'column_alignments' => ['text-center', 'text-left', 'text-center', 'text-left', 'text-left', 'text-right', 'text-right', 'text-right', 'text-center'],
                    'rows' => $rows,
                    'kpis' => [
                        ['label' => 'Total Deliveries', 'value' => $paginator->total(), 'icon' => 'fas fa-truck', 'color' => 'info'],
                    ],
                    'hasDateFilter' => false,
                    'hasBranchFilter' => true,
                ];

            case 'sale-return-customerwise':
            case 'sales-return-itemwise':
            case 'sale-return-datewise':
            case 'sale-return-monthwise':
                $query = SalesReturn::with(['customer', 'branch', 'salesBill'])
                    ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                    ->when($search, fn ($q) => $q->where('return_number', 'like', "%{$search}%")->orWhereHas('customer', fn ($cq) => $cq->where('name', 'like', "%{$search}%")))
                    ->orderBy('return_date', 'desc');
                $paginator = $query->paginate($this->perPage)->withQueryString();
                $rows = $paginator->through(fn ($item) => [
                    'cells' => [
                        '<strong>' . e($item->return_number) . '</strong>',
                        $item->return_date ? date('d M Y', strtotime($item->return_date)) : '-',
                        e($item->customer?->name ?: 'Customer'),
                        e($item->salesBill?->bill_number ?: '-'),
                        e($item->branch?->name ?: '-'),
                        '₹ ' . number_format($item->total_gst, 2),
                        '<strong>₹ ' . number_format($item->total, 2) . '</strong>',
                        '<span class="badge badge-danger">' . e($item->return_mode ?: 'Credit') . '</span>'
                    ]
                ]);
                return [
                    'title' => 'Sales Return Transaction Report',
                    'subtitle' => 'Customer merchandise returns, credit notes, and refund analysis',
                    'columns' => ['#', 'Return Number', 'Date', 'Customer', 'Original Bill', 'Branch', 'GST Reversal', 'Refund Amount', 'Return Mode'],
                    'column_alignments' => ['text-center', 'text-left', 'text-center', 'text-left', 'text-left', 'text-left', 'text-right', 'text-right', 'text-center'],
                    'rows' => $rows,
                    'kpis' => [
                        ['label' => 'Total Returns Recorded', 'value' => $paginator->total(), 'icon' => 'fas fa-undo', 'color' => 'danger'],
                    ],
                    'hasDateFilter' => false,
                    'hasBranchFilter' => true,
                ];

            default:
                // General fallback for remaining sales reports
                $query = SalesBill::with(['customer', 'branch'])
                    ->whereDate('bill_date', '>=', $from)
                    ->whereDate('bill_date', '<=', $to)
                    ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                    ->orderBy('bill_date', 'desc');
                $paginator = $query->paginate($this->perPage)->withQueryString();
                $rows = $paginator->through(fn ($item) => [
                    'cells' => [
                        '<strong>' . e($item->bill_number) . '</strong>',
                        date('d M Y', strtotime($item->bill_date)),
                        e($item->customer?->name ?: 'Walk-in Customer'),
                        e($item->branch?->name ?: '-'),
                        number_format($item->total_qty),
                        '₹ ' . number_format($item->total_gst, 2),
                        '<strong>₹ ' . number_format($item->total, 2) . '</strong>',
                        '<span class="badge badge-success">' . e($item->status ?: 'Completed') . '</span>'
                    ]
                ]);
                return [
                    'title' => ucwords(str_replace(['-', '_'], ' ', $slug)) . ' Report',
                    'subtitle' => 'Retail counter sales summary and performance metrics',
                    'columns' => ['#', 'Bill Reference', 'Date', 'Customer', 'Branch', 'Quantity', 'GST Amount', 'Total Revenue', 'Status'],
                    'column_alignments' => ['text-center', 'text-left', 'text-center', 'text-left', 'text-left', 'text-right', 'text-right', 'text-right', 'text-center'],
                    'rows' => $rows,
                    'kpis' => [
                        ['label' => 'Total Transactions', 'value' => $paginator->total(), 'icon' => 'fas fa-cash-register', 'color' => 'primary'],
                    ],
                    'hasDateFilter' => true,
                    'hasBranchFilter' => true,
                ];
        }
    }

    /* ----------------------------------------------------------------------
     * 5. INVENTORY HANDLER
     * ---------------------------------------------------------------------- */
    private function handleInventoryReport(string $slug, string $search, ?string $branchId, string $from, string $to): array
    {
        switch ($slug) {
            case 'closing-stock':
                $baseQuery = ClosingStock::query()
                    ->when($from && $to, function ($q) use ($from, $to) {
                        $q->where(function ($dq) use ($from, $to) {
                            $dq->where(function ($aq) use ($from, $to) {
                                $aq->whereDate('as_on_date', '>=', $from)
                                   ->whereDate('as_on_date', '<=', $to);
                            })
                               ->orWhere(function ($sq) use ($from, $to) {
                                   $sq->whereNull('as_on_date')
                                      ->whereDate('created_at', '>=', $from)
                                      ->whereDate('created_at', '<=', $to);
                               });
                        });
                    })
                    ->when($branchId, function ($q) use ($branchId) {
                        $branch = Branch::find($branchId);
                        $branchName = $branch ? strtoupper(trim($branch->name)) : '';
                        $q->where(function ($sub) use ($branchId, $branchName) {
                            $sub->where('branch_id', $branchId)
                                ->orWhere('store_id', (string) $branchId);
                            if ($branchName !== '') {
                                $sub->orWhere(DB::raw('UPPER(store_name)'), 'like', "%{$branchName}%");
                            }
                        });
                    })
                    ->when($search, function ($q) use ($search) {
                        $q->where(function ($sub) use ($search) {
                            $sub->where('item_name', 'like', "%{$search}%")
                                ->orWhere('item_code', 'like', "%{$search}%")
                                ->orWhere('isbn', 'like', "%{$search}%")
                                ->orWhere('brand_name', 'like', "%{$search}%")
                                ->orWhere('cat2_name', 'like', "%{$search}%")
                                ->orWhere('cat3_name', 'like', "%{$search}%")
                                ->orWhere('batch_no', 'like', "%{$search}%")
                                ->orWhere('store_name', 'like', "%{$search}%");
                        });
                    });

                $paginator = (clone $baseQuery)
                    ->orderBy('store_name')
                    ->orderByDesc('closing_stock')
                    ->paginate($this->perPage)
                    ->withQueryString();

                $pageQty = 0.0;
                $pageValuation = 0.0;
                foreach ($paginator->getCollection() as $rowItem) {
                    $qtyVal = (float) $rowItem->closing_stock;
                    $costVal = (float) $rowItem->net_cost;
                    $pageQty += $qtyVal;
                    $pageValuation += round($qtyVal * $costVal, 2);
                }

                $rows = $paginator->through(function ($item) {
                    $qtyVal = (float) $item->closing_stock;
                    $netCost = (float) $item->net_cost;
                    // Valuation strictly without GST: closing_stock * net_cost (net_cost is excl. GST)
                    $valWithoutGst = round($qtyVal * $netCost, 2);

                    return [
                        'cells' => [
                            '<strong>' . e($item->store_name ?: $item->store_id) . '</strong>',
                            '<code>' . e($item->item_code) . '</code>',
                            e($item->item_name),
                            e($item->cat1_name ?: ($item->brand_name ?: '-')),
                            e($item->cat2_name ?: '-'),
                            e($item->cat3_name ?: '-'),
                            e($item->isbn ?: '-'),
                            '<span class="badge badge-light border">' . e($item->batch_no ?: 'Default') . '</span>',
                            $item->expiry_date ? date('d M Y', strtotime($item->expiry_date)) : '-',
                            $qtyVal > 0
                                ? '<strong class="text-success">' . number_format($qtyVal) . '</strong>'
                                : ($qtyVal < 0 ? '<strong class="text-danger">' . number_format($qtyVal) . '</strong>' : '<span class="text-muted">0</span>'),
                            number_format($netCost, 2),
                            $valWithoutGst > 0
                                ? '<strong>' . number_format($valWithoutGst, 2) . '</strong>'
                                : ($valWithoutGst < 0 ? '<strong class="text-danger">' . number_format($valWithoutGst, 2) . '</strong>' : '0.00'),
                            number_format((float) $item->mrp, 2),
                            e($item->hsn_code ?: '-'),
                            strtolower($item->status) === 'active'
                                ? '<span class="badge badge-success">Active</span>'
                                : '<span class="badge badge-secondary">' . e($item->status) . '</span>'
                        ]
                    ];
                });

                // Filtered KPIs (matching search + branch + date filters)
                $totalQty = (float) (clone $baseQuery)->sum('closing_stock');
                $totalValuation = round((float) (clone $baseQuery)->selectRaw('COALESCE(SUM(closing_stock * net_cost), 0) as total_val')->value('total_val'), 2);
                $totalBatches = (clone $baseQuery)->count();
                $inStockBatches = (clone $baseQuery)->where('closing_stock', '>', 0)->count();

                return [
                    'title' => 'Closing Stock Report (Gofrugal Import Snapshot)',
                    'subtitle' => 'Historical TruePOS/Gofrugal Batch-wise Closing Stock Snapshot (Excl. GST) — For Live Stock use Current Stock Branchwise',
                    'columns' => [
                        '#',
                        'Store / Branch',
                        'Item Code',
                        'Item Description',
                        'Brand / Cat1',
                        'Category / Cat2',
                        'Sub-Cat / Cat3',
                        'Barcode / ISBN',
                        'Batch No',
                        'Expiry Date',
                        'Closing Stock',
                        'Net Cost',
                        'Valuation Amount (Excl. GST)',
                        'MRP',
                        'HSN Code',
                        'Status'
                    ],
                    'column_alignments' => [
                        'text-center',
                        'text-left',
                        'text-left',
                        'text-left',
                        'text-left',
                        'text-left',
                        'text-left',
                        'text-left',
                        'text-center',
                        'text-center',
                        'text-right',
                        'text-right',
                        'text-right',
                        'text-right',
                        'text-center',
                        'text-center',
                    ],
                    'rows' => $rows,
                    'closing_stock_totals' => [
                        'page' => [
                            'qty' => $pageQty,
                            'valuation' => round($pageValuation, 2),
                        ],
                        'grand' => [
                            'qty' => $totalQty,
                            'valuation' => $totalValuation,
                        ],
                    ],
                    'kpis' => [
                        ['label' => 'Total Closing Stock', 'value' => number_format($totalQty) . ' Units', 'icon' => 'fas fa-boxes', 'color' => 'success'],
                        ['label' => 'Total Valuation (Excl. GST)', 'value' => number_format($totalValuation, 2), 'icon' => 'fas fa-calculator', 'color' => 'primary'],
                        ['label' => 'Total Catalog Batches', 'value' => number_format($totalBatches), 'icon' => 'fas fa-warehouse', 'color' => 'info'],
                        ['label' => 'In-Stock Batches', 'value' => number_format($inStockBatches), 'icon' => 'fas fa-check-circle', 'color' => 'warning'],
                    ],
                    'hasDateFilter' => true,
                    'hasBranchFilter' => true,
                ];

            case 'itemwise-stock-statement':
            case 'itemwise-stock-sales-detail':
                $supplierId = $this->request?->input('supplier_id');

                $query = ItemStock::with(['item.brand', 'item.categoryValue', 'item.supplier', 'branch'])
                    ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                    ->when($supplierId, fn ($q) => $q->whereHas('item', fn ($iq) => $iq->where('supplier_id', $supplierId)))
                    ->when($search, fn ($q) => $q->whereHas('item', fn ($iq) => $iq->where('name', 'like', "%{$search}%")->orWhere('item_code', 'like', "%{$search}%")))
                    ->orderBy('branch_id')
                    ->orderBy('quantity', 'desc');

                $paginator = $query->paginate($this->perPage)->withQueryString();

                // Compute Inward and Outward per item in period [$from, $to]
                $itemIds = $paginator->pluck('item_id')->unique()->filter()->values()->all();

                $purInwardMap = [];
                $salesRetInwardMap = [];
                $trfInMap = [];
                $posAdjMap = [];
                $opAdjMap = [];

                $salesOutwardMap = [];
                $purRetOutwardMap = [];
                $trfOutMap = [];
                $negAdjMap = [];
                $damageMap = [];

                if (!empty($itemIds)) {
                    // 1. INWARD: Purchases (including Free quantity)
                    $purInwardRows = DB::table('purchase_invoice_items')
                        ->join('purchase_invoices', 'purchase_invoice_items.purchase_invoice_id', '=', 'purchase_invoices.id')
                        ->whereIn('purchase_invoice_items.item_id', $itemIds)
                        ->whereDate('purchase_invoices.invoice_date', '>=', $from)
                        ->whereDate('purchase_invoices.invoice_date', '<=', $to)
                        ->where('purchase_invoices.status', '!=', 'Cancelled')
                        ->when($branchId, fn ($q) => $q->where('purchase_invoices.branch_id', $branchId))
                        ->groupBy('purchase_invoice_items.item_id', 'purchase_invoices.branch_id')
                        ->selectRaw('purchase_invoice_items.item_id, purchase_invoices.branch_id, SUM(purchase_invoice_items.qty + COALESCE(purchase_invoice_items.free_qty, 0)) as total_qty')
                        ->get();
                    foreach ($purInwardRows as $row) {
                        $purInwardMap[$row->item_id . '_' . $row->branch_id] = (float) $row->total_qty;
                    }

                    // 2. INWARD: Sales Returns
                    $salesRetRows = DB::table('sales_return_items')
                        ->join('sales_returns', 'sales_return_items.sales_return_id', '=', 'sales_returns.id')
                        ->whereIn('sales_return_items.item_id', $itemIds)
                        ->whereDate('sales_returns.return_date', '>=', $from)
                        ->whereDate('sales_returns.return_date', '<=', $to)
                        ->where('sales_returns.status', '!=', 'Cancelled')
                        ->when($branchId, fn ($q) => $q->where('sales_returns.branch_id', $branchId))
                        ->groupBy('sales_return_items.item_id', 'sales_returns.branch_id')
                        ->selectRaw('sales_return_items.item_id, sales_returns.branch_id, SUM(sales_return_items.qty) as total_qty')
                        ->get();
                    foreach ($salesRetRows as $row) {
                        $salesRetInwardMap[$row->item_id . '_' . $row->branch_id] = (float) $row->total_qty;
                    }

                    // 3. INWARD: Transfers In
                    $trfInRows = DB::table('stock_transfer_items')
                        ->join('stock_transfers', 'stock_transfer_items.stock_transfer_id', '=', 'stock_transfers.id')
                        ->whereIn('stock_transfer_items.item_id', $itemIds)
                        ->whereDate('stock_transfers.transfer_date', '>=', $from)
                        ->whereDate('stock_transfers.transfer_date', '<=', $to)
                        ->where('stock_transfers.status', '!=', 'Cancelled')
                        ->when($branchId, fn ($q) => $q->where('stock_transfers.to_branch_id', $branchId))
                        ->groupBy('stock_transfer_items.item_id', 'stock_transfers.to_branch_id')
                        ->selectRaw('stock_transfer_items.item_id, stock_transfers.to_branch_id as branch_id, SUM(COALESCE(stock_transfer_items.received_qty, stock_transfer_items.qty)) as total_qty')
                        ->get();
                    foreach ($trfInRows as $row) {
                        $trfInMap[$row->item_id . '_' . $row->branch_id] = (float) $row->total_qty;
                    }

                    // 4. INWARD: Positive Stock Adjustments
                    $posAdjRows = DB::table('stock_update_items')
                        ->join('stock_updates', 'stock_update_items.stock_update_id', '=', 'stock_updates.id')
                        ->whereIn('stock_update_items.item_id', $itemIds)
                        ->whereDate('stock_updates.entry_date', '>=', $from)
                        ->whereDate('stock_updates.entry_date', '<=', $to)
                        ->where('stock_update_items.delta_qty', '>', 0)
                        ->where('stock_updates.status', '!=', 'Rejected')
                        ->when($branchId, fn ($q) => $q->where('stock_updates.branch_id', $branchId))
                        ->groupBy('stock_update_items.item_id', 'stock_updates.branch_id')
                        ->selectRaw('stock_update_items.item_id, stock_updates.branch_id, SUM(stock_update_items.delta_qty) as total_qty')
                        ->get();
                    foreach ($posAdjRows as $row) {
                        $posAdjMap[$row->item_id . '_' . $row->branch_id] = (float) $row->total_qty;
                    }

                    // 5. INWARD: Opening Adjustments if applicable
                    $opAdjRows = DB::table('opening_stock_items')
                        ->join('opening_stocks', 'opening_stock_items.opening_stock_id', '=', 'opening_stocks.id')
                        ->whereIn('opening_stock_items.item_id', $itemIds)
                        ->whereDate('opening_stocks.entry_date', '>=', $from)
                        ->whereDate('opening_stocks.entry_date', '<=', $to)
                        ->when($branchId, fn ($q) => $q->where('opening_stocks.branch_id', $branchId))
                        ->groupBy('opening_stock_items.item_id', 'opening_stocks.branch_id')
                        ->selectRaw('opening_stock_items.item_id, opening_stocks.branch_id, SUM(opening_stock_items.qty) as total_qty')
                        ->get();
                    foreach ($opAdjRows as $row) {
                        $opAdjMap[$row->item_id . '_' . $row->branch_id] = (float) $row->total_qty;
                    }

                    // 6. OUTWARD: Sales
                    $salesOutwardRows = DB::table('sales_bill_items')
                        ->join('sales_bills', 'sales_bill_items.sales_bill_id', '=', 'sales_bills.id')
                        ->whereIn('sales_bill_items.item_id', $itemIds)
                        ->whereDate('sales_bills.bill_date', '>=', $from)
                        ->whereDate('sales_bills.bill_date', '<=', $to)
                        ->where('sales_bills.status', '!=', 'Cancelled')
                        ->when($branchId, fn ($q) => $q->where('sales_bills.branch_id', $branchId))
                        ->groupBy('sales_bill_items.item_id', 'sales_bills.branch_id')
                        ->selectRaw('sales_bill_items.item_id, sales_bills.branch_id, SUM(sales_bill_items.qty) as total_qty')
                        ->get();
                    foreach ($salesOutwardRows as $row) {
                        $salesOutwardMap[$row->item_id . '_' . $row->branch_id] = (float) $row->total_qty;
                    }

                    // 7. OUTWARD: Purchase Returns
                    $purRetRows = DB::table('purchase_return_items')
                        ->join('purchase_returns', 'purchase_return_items.purchase_return_id', '=', 'purchase_returns.id')
                        ->whereIn('purchase_return_items.item_id', $itemIds)
                        ->whereDate('purchase_returns.return_date', '>=', $from)
                        ->whereDate('purchase_returns.return_date', '<=', $to)
                        ->where('purchase_returns.status', '!=', 'Cancelled')
                        ->when($branchId, fn ($q) => $q->where('purchase_returns.branch_id', $branchId))
                        ->groupBy('purchase_return_items.item_id', 'purchase_returns.branch_id')
                        ->selectRaw('purchase_return_items.item_id, purchase_returns.branch_id, SUM(purchase_return_items.qty) as total_qty')
                        ->get();
                    foreach ($purRetRows as $row) {
                        $purRetOutwardMap[$row->item_id . '_' . $row->branch_id] = (float) $row->total_qty;
                    }

                    // 8. OUTWARD: Transfers Out
                    $trfOutRows = DB::table('stock_transfer_items')
                        ->join('stock_transfers', 'stock_transfer_items.stock_transfer_id', '=', 'stock_transfers.id')
                        ->whereIn('stock_transfer_items.item_id', $itemIds)
                        ->whereDate('stock_transfers.transfer_date', '>=', $from)
                        ->whereDate('stock_transfers.transfer_date', '<=', $to)
                        ->where('stock_transfers.status', '!=', 'Cancelled')
                        ->when($branchId, fn ($q) => $q->where('stock_transfers.from_branch_id', $branchId))
                        ->groupBy('stock_transfer_items.item_id', 'stock_transfers.from_branch_id')
                        ->selectRaw('stock_transfer_items.item_id, stock_transfers.from_branch_id as branch_id, SUM(stock_transfer_items.qty) as total_qty')
                        ->get();
                    foreach ($trfOutRows as $row) {
                        $trfOutMap[$row->item_id . '_' . $row->branch_id] = (float) $row->total_qty;
                    }

                    // 9. OUTWARD: Negative Stock Adjustments
                    $negAdjRows = DB::table('stock_update_items')
                        ->join('stock_updates', 'stock_update_items.stock_update_id', '=', 'stock_updates.id')
                        ->whereIn('stock_update_items.item_id', $itemIds)
                        ->whereDate('stock_updates.entry_date', '>=', $from)
                        ->whereDate('stock_updates.entry_date', '<=', $to)
                        ->where('stock_update_items.delta_qty', '<', 0)
                        ->where('stock_updates.status', '!=', 'Rejected')
                        ->when($branchId, fn ($q) => $q->where('stock_updates.branch_id', $branchId))
                        ->groupBy('stock_update_items.item_id', 'stock_updates.branch_id')
                        ->selectRaw('stock_update_items.item_id, stock_updates.branch_id, SUM(ABS(stock_update_items.delta_qty)) as total_qty')
                        ->get();
                    foreach ($negAdjRows as $row) {
                        $negAdjMap[$row->item_id . '_' . $row->branch_id] = (float) $row->total_qty;
                    }

                    // 10. OUTWARD: Damage / Expiry Write-offs
                    $damageRows = DB::table('damage_stock_items')
                        ->join('damage_stocks', 'damage_stock_items.damage_stock_id', '=', 'damage_stocks.id')
                        ->whereIn('damage_stock_items.item_id', $itemIds)
                        ->whereDate('damage_stocks.entry_date', '>=', $from)
                        ->whereDate('damage_stocks.entry_date', '<=', $to)
                        ->where('damage_stocks.status', '!=', 'Cancelled')
                        ->when($branchId, fn ($q) => $q->where('damage_stocks.branch_id', $branchId))
                        ->groupBy('damage_stock_items.item_id', 'damage_stocks.branch_id')
                        ->selectRaw('damage_stock_items.item_id, damage_stocks.branch_id, SUM(damage_stock_items.qty) as total_qty')
                        ->get();
                    foreach ($damageRows as $row) {
                        $damageMap[$row->item_id . '_' . $row->branch_id] = (float) $row->total_qty;
                    }
                }

                // If $to is in the past, calculate movements after $to to reconstruct historical closing stock as of $to
                $purAfterMap = [];
                $salesRetAfterMap = [];
                $trfInAfterMap = [];
                $posAdjAfterMap = [];
                $opAdjAfterMap = [];
                $salesAfterMap = [];
                $purRetAfterMap = [];
                $trfOutAfterMap = [];
                $negAdjAfterMap = [];
                $damageAfterMap = [];

                $isPastPeriod = Carbon::parse($to)->startOfDay()->lt(now()->startOfDay());
                if (!empty($itemIds) && $isPastPeriod) {
                    $pRows = DB::table('purchase_invoice_items')
                        ->join('purchase_invoices', 'purchase_invoice_items.purchase_invoice_id', '=', 'purchase_invoices.id')
                        ->whereIn('purchase_invoice_items.item_id', $itemIds)
                        ->whereDate('purchase_invoices.invoice_date', '>', $to)
                        ->where('purchase_invoices.status', '!=', 'Cancelled')
                        ->when($branchId, fn ($q) => $q->where('purchase_invoices.branch_id', $branchId))
                        ->groupBy('purchase_invoice_items.item_id', 'purchase_invoices.branch_id')
                        ->selectRaw('purchase_invoice_items.item_id, purchase_invoices.branch_id, SUM(purchase_invoice_items.qty + COALESCE(purchase_invoice_items.free_qty, 0)) as total_qty')
                        ->get();
                    foreach ($pRows as $r) {
                        $purAfterMap[$r->item_id . '_' . $r->branch_id] = (float) $r->total_qty;
                    }

                    $srRows = DB::table('sales_return_items')
                        ->join('sales_returns', 'sales_return_items.sales_return_id', '=', 'sales_returns.id')
                        ->whereIn('sales_return_items.item_id', $itemIds)
                        ->whereDate('sales_returns.return_date', '>', $to)
                        ->where('sales_returns.status', '!=', 'Cancelled')
                        ->when($branchId, fn ($q) => $q->where('sales_returns.branch_id', $branchId))
                        ->groupBy('sales_return_items.item_id', 'sales_returns.branch_id')
                        ->selectRaw('sales_return_items.item_id, sales_returns.branch_id, SUM(sales_return_items.qty) as total_qty')
                        ->get();
                    foreach ($srRows as $r) {
                        $salesRetAfterMap[$r->item_id . '_' . $r->branch_id] = (float) $r->total_qty;
                    }

                    $tiRows = DB::table('stock_transfer_items')
                        ->join('stock_transfers', 'stock_transfer_items.stock_transfer_id', '=', 'stock_transfers.id')
                        ->whereIn('stock_transfer_items.item_id', $itemIds)
                        ->whereDate('stock_transfers.transfer_date', '>', $to)
                        ->where('stock_transfers.status', '!=', 'Cancelled')
                        ->when($branchId, fn ($q) => $q->where('stock_transfers.to_branch_id', $branchId))
                        ->groupBy('stock_transfer_items.item_id', 'stock_transfers.to_branch_id')
                        ->selectRaw('stock_transfer_items.item_id, stock_transfers.to_branch_id as branch_id, SUM(COALESCE(stock_transfer_items.received_qty, stock_transfer_items.qty)) as total_qty')
                        ->get();
                    foreach ($tiRows as $r) {
                        $trfInAfterMap[$r->item_id . '_' . $r->branch_id] = (float) $r->total_qty;
                    }

                    $paRows = DB::table('stock_update_items')
                        ->join('stock_updates', 'stock_update_items.stock_update_id', '=', 'stock_updates.id')
                        ->whereIn('stock_update_items.item_id', $itemIds)
                        ->whereDate('stock_updates.entry_date', '>', $to)
                        ->where('stock_update_items.delta_qty', '>', 0)
                        ->where('stock_updates.status', '!=', 'Rejected')
                        ->when($branchId, fn ($q) => $q->where('stock_updates.branch_id', $branchId))
                        ->groupBy('stock_update_items.item_id', 'stock_updates.branch_id')
                        ->selectRaw('stock_update_items.item_id, stock_updates.branch_id, SUM(stock_update_items.delta_qty) as total_qty')
                        ->get();
                    foreach ($paRows as $r) {
                        $posAdjAfterMap[$r->item_id . '_' . $r->branch_id] = (float) $r->total_qty;
                    }

                    $oaRows = DB::table('opening_stock_items')
                        ->join('opening_stocks', 'opening_stock_items.opening_stock_id', '=', 'opening_stocks.id')
                        ->whereIn('opening_stock_items.item_id', $itemIds)
                        ->whereDate('opening_stocks.entry_date', '>', $to)
                        ->when($branchId, fn ($q) => $q->where('opening_stocks.branch_id', $branchId))
                        ->groupBy('opening_stock_items.item_id', 'opening_stocks.branch_id')
                        ->selectRaw('opening_stock_items.item_id, opening_stocks.branch_id, SUM(opening_stock_items.qty) as total_qty')
                        ->get();
                    foreach ($oaRows as $r) {
                        $opAdjAfterMap[$r->item_id . '_' . $r->branch_id] = (float) $r->total_qty;
                    }

                    $soRows = DB::table('sales_bill_items')
                        ->join('sales_bills', 'sales_bill_items.sales_bill_id', '=', 'sales_bills.id')
                        ->whereIn('sales_bill_items.item_id', $itemIds)
                        ->whereDate('sales_bills.bill_date', '>', $to)
                        ->where('sales_bills.status', '!=', 'Cancelled')
                        ->when($branchId, fn ($q) => $q->where('sales_bills.branch_id', $branchId))
                        ->groupBy('sales_bill_items.item_id', 'sales_bills.branch_id')
                        ->selectRaw('sales_bill_items.item_id, sales_bills.branch_id, SUM(sales_bill_items.qty) as total_qty')
                        ->get();
                    foreach ($soRows as $r) {
                        $salesAfterMap[$r->item_id . '_' . $r->branch_id] = (float) $r->total_qty;
                    }

                    $prRows = DB::table('purchase_return_items')
                        ->join('purchase_returns', 'purchase_return_items.purchase_return_id', '=', 'purchase_returns.id')
                        ->whereIn('purchase_return_items.item_id', $itemIds)
                        ->whereDate('purchase_returns.return_date', '>', $to)
                        ->where('purchase_returns.status', '!=', 'Cancelled')
                        ->when($branchId, fn ($q) => $q->where('purchase_returns.branch_id', $branchId))
                        ->groupBy('purchase_return_items.item_id', 'purchase_returns.branch_id')
                        ->selectRaw('purchase_return_items.item_id, purchase_returns.branch_id, SUM(purchase_return_items.qty) as total_qty')
                        ->get();
                    foreach ($prRows as $r) {
                        $purRetAfterMap[$r->item_id . '_' . $r->branch_id] = (float) $r->total_qty;
                    }

                    $toRows = DB::table('stock_transfer_items')
                        ->join('stock_transfers', 'stock_transfer_items.stock_transfer_id', '=', 'stock_transfers.id')
                        ->whereIn('stock_transfer_items.item_id', $itemIds)
                        ->whereDate('stock_transfers.transfer_date', '>', $to)
                        ->where('stock_transfers.status', '!=', 'Cancelled')
                        ->when($branchId, fn ($q) => $q->where('stock_transfers.from_branch_id', $branchId))
                        ->groupBy('stock_transfer_items.item_id', 'stock_transfers.from_branch_id')
                        ->selectRaw('stock_transfer_items.item_id, stock_transfers.from_branch_id as branch_id, SUM(stock_transfer_items.qty) as total_qty')
                        ->get();
                    foreach ($toRows as $r) {
                        $trfOutAfterMap[$r->item_id . '_' . $r->branch_id] = (float) $r->total_qty;
                    }

                    $naRows = DB::table('stock_update_items')
                        ->join('stock_updates', 'stock_update_items.stock_update_id', '=', 'stock_updates.id')
                        ->whereIn('stock_update_items.item_id', $itemIds)
                        ->whereDate('stock_updates.entry_date', '>', $to)
                        ->where('stock_update_items.delta_qty', '<', 0)
                        ->where('stock_updates.status', '!=', 'Rejected')
                        ->when($branchId, fn ($q) => $q->where('stock_updates.branch_id', $branchId))
                        ->groupBy('stock_update_items.item_id', 'stock_updates.branch_id')
                        ->selectRaw('stock_update_items.item_id, stock_updates.branch_id, SUM(ABS(stock_update_items.delta_qty)) as total_qty')
                        ->get();
                    foreach ($naRows as $r) {
                        $negAdjAfterMap[$r->item_id . '_' . $r->branch_id] = (float) $r->total_qty;
                    }

                    $dmRows = DB::table('damage_stock_items')
                        ->join('damage_stocks', 'damage_stock_items.damage_stock_id', '=', 'damage_stocks.id')
                        ->whereIn('damage_stock_items.item_id', $itemIds)
                        ->whereDate('damage_stocks.entry_date', '>', $to)
                        ->where('damage_stocks.status', '!=', 'Cancelled')
                        ->when($branchId, fn ($q) => $q->where('damage_stocks.branch_id', $branchId))
                        ->groupBy('damage_stock_items.item_id', 'damage_stocks.branch_id')
                        ->selectRaw('damage_stock_items.item_id, damage_stocks.branch_id, SUM(damage_stock_items.qty) as total_qty')
                        ->get();
                    foreach ($dmRows as $r) {
                        $damageAfterMap[$r->item_id . '_' . $r->branch_id] = (float) $r->total_qty;
                    }
                }

                $rows = $paginator->through(function ($stock) use (
                    $purInwardMap, $salesRetInwardMap, $trfInMap, $posAdjMap, $opAdjMap,
                    $salesOutwardMap, $purRetOutwardMap, $trfOutMap, $negAdjMap, $damageMap,
                    $purAfterMap, $salesRetAfterMap, $trfInAfterMap, $posAdjAfterMap, $opAdjAfterMap,
                    $salesAfterMap, $purRetAfterMap, $trfOutAfterMap, $negAdjAfterMap, $damageAfterMap
                ) {
                    $itemId    = $stock->item_id;
                    $branchKey = $itemId . '_' . $stock->branch_id;
                    $currentLive = (float) $stock->quantity;

                    $inwardAfter = (float) ($purAfterMap[$branchKey] ?? 0)
                        + (float) ($salesRetAfterMap[$branchKey] ?? 0)
                        + (float) ($trfInAfterMap[$branchKey] ?? 0)
                        + (float) ($posAdjAfterMap[$branchKey] ?? 0)
                        + (float) ($opAdjAfterMap[$branchKey] ?? 0);

                    $outwardAfter = (float) ($salesAfterMap[$branchKey] ?? 0)
                        + (float) ($purRetAfterMap[$branchKey] ?? 0)
                        + (float) ($trfOutAfterMap[$branchKey] ?? 0)
                        + (float) ($negAdjAfterMap[$branchKey] ?? 0)
                        + (float) ($damageAfterMap[$branchKey] ?? 0);

                    $closing = round($currentLive - $inwardAfter + $outwardAfter, 4);

                    $pur       = (float) ($purInwardMap[$branchKey] ?? 0);
                    $salesRet  = (float) ($salesRetInwardMap[$branchKey] ?? 0);
                    $trfIn     = (float) ($trfInMap[$branchKey] ?? 0);
                    $posAdj    = (float) ($posAdjMap[$branchKey] ?? 0);
                    $opAdj     = (float) ($opAdjMap[$branchKey] ?? 0);
                    $inward    = $pur + $salesRet + $trfIn + $posAdj + $opAdj;

                    $sales     = (float) ($salesOutwardMap[$branchKey] ?? 0);
                    $purRet    = (float) ($purRetOutwardMap[$branchKey] ?? 0);
                    $trfOut    = (float) ($trfOutMap[$branchKey] ?? 0);
                    $negAdj    = (float) ($negAdjMap[$branchKey] ?? 0);
                    $damage    = (float) ($damageMap[$branchKey] ?? 0);
                    $outward   = $sales + $purRet + $trfOut + $negAdj + $damage;

                    $opening   = max(0, $closing - $inward + $outward);
                    $costRate  = (float) ($stock->cost_price ?: ($stock->item?->cost_price ?? 0));
                    $valuation = round($closing * $costRate, 2);

                    $safeItemName = htmlspecialchars($stock->item?->name ?? 'Item #' . $itemId, ENT_QUOTES, 'UTF-8');

                    $openingBtn = '<button type="button" class="btn btn-link btn-sm p-0 font-weight-bold text-dark btn-stock-drilldown" data-item-id="' . $itemId . '" data-branch-id="' . $stock->branch_id . '" data-flow="opening" data-item-name="' . $safeItemName . '" title="View baseline opening count">' . number_format($opening) . '</button>';

                    $inwardBtn = '<button type="button" class="btn btn-link btn-sm p-0 font-weight-bold text-success btn-stock-drilldown" data-item-id="' . $itemId . '" data-branch-id="' . $stock->branch_id . '" data-flow="inward" data-item-name="' . $safeItemName . '" title="Click to view all Inward transactions">+' . number_format($inward) . '</button>'
                        . '<br><small class="text-muted text-nowrap" style="font-size:0.72rem;">(Pur: ' . number_format($pur) . ' | SR: ' . number_format($salesRet) . ' | Trf-In: ' . number_format($trfIn) . ' | Adj+: ' . number_format($posAdj) . ($opAdj > 0 ? ' | Op: ' . number_format($opAdj) : '') . ')</small>';

                    $outwardBtn = '<button type="button" class="btn btn-link btn-sm p-0 font-weight-bold text-danger btn-stock-drilldown" data-item-id="' . $itemId . '" data-branch-id="' . $stock->branch_id . '" data-flow="outward" data-item-name="' . $safeItemName . '" title="Click to view all Outward transactions">-' . number_format($outward) . '</button>'
                        . '<br><small class="text-muted text-nowrap" style="font-size:0.72rem;">(Sale: ' . number_format($sales) . ' | PR: ' . number_format($purRet) . ' | Trf-Out: ' . number_format($trfOut) . ' | Adj-: ' . number_format($negAdj) . ' | Dmg: ' . number_format($damage) . ')</small>';

                    $closingBtn = '<button type="button" class="btn btn-link btn-sm p-0 font-weight-bold text-primary btn-stock-drilldown" data-item-id="' . $itemId . '" data-branch-id="' . $stock->branch_id . '" data-flow="all" data-item-name="' . $safeItemName . '" title="Click to view full transaction ledger">' . number_format($closing) . '</button>';

                    return [
                        'cells' => [
                            '<code>' . e($stock->item?->item_code ?: ('#' . $stock->item_id)) . '</code>',
                            e($stock->item?->name ?: '-'),
                            e($stock->item?->brand?->name ?: '-'),
                            e($stock->item?->supplier?->name ?: '-'),
                            e($stock->branch?->name ?: '-'),
                            $openingBtn,
                            $inwardBtn,
                            $outwardBtn,
                            $closingBtn,
                            '₹ ' . number_format($costRate, 2),
                            '<strong>₹ ' . number_format($valuation, 2) . '</strong>',
                        ],
                    ];
                });

                $totalStockVal = ItemStock::where('quantity', '>', 0)
                    ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                    ->sum(DB::raw('quantity * cost_price'));

                return [
                    'title' => 'Itemwise Stock Statement (Ledger)',
                    'subtitle' => "Period Ledger from {$from} to {$to}: Formula: Opening + Inward - Outward = Closing",
                    'columns' => ['#', 'Item Code', 'Item Description', 'Brand', 'Supplier', 'Branch', 'Opening Stock', 'Inward (+)', 'Outward (-)', 'Closing Stock', 'Unit Cost', 'Closing Valuation'],
                    'column_alignments' => ['text-center', 'text-left', 'text-left', 'text-left', 'text-left', 'text-left', 'text-right', 'text-right', 'text-right', 'text-right', 'text-right', 'text-right'],
                    'rows' => $rows,
                    'kpis' => [
                        ['label' => 'Total Closing Valuation', 'value' => '₹ ' . number_format($totalStockVal ?: 0, 2), 'icon' => 'fas fa-warehouse', 'color' => 'success'],
                        ['label' => 'Active Batches', 'value' => $paginator->total(), 'icon' => 'fas fa-boxes', 'color' => 'primary'],
                    ],
                    'hasDateFilter' => true,
                    'hasBranchFilter' => true,
                    'hasSupplierFilter' => true,
                    'suppliers' => Supplier::orderBy('name')->pluck('name', 'id'),
                    'supplierId' => $supplierId,
                ];

            case 'branchwise-stock-age-analysis':
            case 'categorywise-stock-age-analysis':
            case 'item-age-analysis':
            case 'item-expiry-update-details':
            case 'issue-date-expiry-details':
                $brandId = $this->request?->input('brand_id');
                $supplierId = $this->request?->input('supplier_id');
                $riskStatus = $this->request?->input('risk_status');
                $minDays = $this->request?->input('min_days');
                $maxDays = $this->request?->input('max_days');

                $hasClosing = ClosingStock::whereNotNull('expiry_date')->where('closing_stock', '>', 0)->exists();
                $todayDate = date('Y-m-d');
                $todayTs = strtotime($todayDate);

                if ($hasClosing) {
                    $query = ClosingStock::query()
                        ->leftJoin('items', 'closing_stocks.item_id', '=', 'items.id')
                        ->leftJoin('suppliers', 'items.supplier_id', '=', 'suppliers.id')
                        ->leftJoin('brands', 'items.brand_id', '=', 'brands.id')
                        ->whereNotNull('closing_stocks.expiry_date')
                        ->where('closing_stocks.closing_stock', '>', 0)
                        ->when($branchId, fn ($q) => $q->where('closing_stocks.branch_id', $branchId))
                        ->when($brandId, function ($q) use ($brandId) {
                            $q->where(function ($sub) use ($brandId) {
                                $sub->where('items.brand_id', $brandId)
                                    ->orWhere('closing_stocks.brand_code', (string) $brandId);
                            });
                        })
                        ->when($supplierId, fn ($q) => $q->where('items.supplier_id', $supplierId))
                        ->when($riskStatus, function ($q) use ($riskStatus, $todayDate, $minDays, $maxDays) {
                            if ($riskStatus === 'expired') {
                                $q->whereDate('closing_stocks.expiry_date', '<', $todayDate);
                            } elseif ($riskStatus === 'under_30') {
                                $q->whereDate('closing_stocks.expiry_date', '>=', $todayDate)
                                  ->whereDate('closing_stocks.expiry_date', '<=', date('Y-m-d', strtotime('+30 days')));
                            } elseif ($riskStatus === '31_60') {
                                $q->whereDate('closing_stocks.expiry_date', '>', date('Y-m-d', strtotime('+30 days')))
                                  ->whereDate('closing_stocks.expiry_date', '<=', date('Y-m-d', strtotime('+60 days')));
                            } elseif ($riskStatus === '61_90') {
                                $q->whereDate('closing_stocks.expiry_date', '>', date('Y-m-d', strtotime('+60 days')))
                                  ->whereDate('closing_stocks.expiry_date', '<=', date('Y-m-d', strtotime('+90 days')));
                            } elseif ($riskStatus === 'above_90' || $riskStatus === 'fresh') {
                                $q->whereDate('closing_stocks.expiry_date', '>', date('Y-m-d', strtotime('+90 days')));
                            } elseif ($riskStatus === 'custom') {
                                if ($minDays !== null && $minDays !== '') {
                                    $q->whereDate('closing_stocks.expiry_date', '>=', date('Y-m-d', strtotime("+{$minDays} days")));
                                }
                                if ($maxDays !== null && $maxDays !== '') {
                                    $q->whereDate('closing_stocks.expiry_date', '<=', date('Y-m-d', strtotime("+{$maxDays} days")));
                                }
                            }
                        })
                        ->when($search, fn ($q) => $q->where(function ($sq) use ($search) {
                            $sq->where('closing_stocks.item_name', 'like', "%{$search}%")
                               ->orWhere('closing_stocks.item_code', 'like', "%{$search}%")
                               ->orWhere('closing_stocks.batch_no', 'like', "%{$search}%")
                               ->orWhere('suppliers.name', 'like', "%{$search}%");
                        }))
                        ->selectRaw('closing_stocks.*, suppliers.name as supplier_name, COALESCE(brands.name, closing_stocks.brand_name) as display_brand_name')
                        ->orderBy('closing_stocks.expiry_date');

                    $paginator = $query->paginate($this->perPage)->withQueryString();

                    $rows = $paginator->through(function ($item) use ($todayTs) {
                        $expTs = strtotime($item->expiry_date);
                        $daysRemaining = round(($expTs - $todayTs) / 86400);

                        if ($daysRemaining < 0) {
                            $statusBadge = '<span class="badge badge-danger font-weight-bold">🔴 EXPIRED (' . abs($daysRemaining) . 'd ago)</span>';
                        } elseif ($daysRemaining <= 30) {
                            $statusBadge = '<span class="badge badge-warning font-weight-bold text-dark">🟠 <30 Days (' . $daysRemaining . 'd left)</span>';
                        } elseif ($daysRemaining <= 60) {
                            $statusBadge = '<span class="badge badge-info font-weight-bold">🟡 31–60 Days (' . $daysRemaining . 'd)</span>';
                        } elseif ($daysRemaining <= 90) {
                            $statusBadge = '<span class="badge badge-primary font-weight-bold">🔵 61–90 Days (' . $daysRemaining . 'd)</span>';
                        } else {
                            $statusBadge = '<span class="badge badge-success font-weight-bold">🟢 Fresh / 90+ Days (' . $daysRemaining . 'd)</span>';
                        }

                        $qty = (float) $item->closing_stock;
                        $cost = (float) $item->net_cost;
                        $riskVal = round($qty * $cost, 2);

                        return [
                            'cells' => [
                                '<code>' . e($item->item_code) . '</code>',
                                e($item->item_name),
                                e($item->display_brand_name ?: '-'),
                                e($item->supplier_name ?: '-'),
                                e($item->store_name ?: '-'),
                                '<span class="badge badge-light border">' . e($item->batch_no ?: 'Default') . '</span>',
                                date('d M Y', $expTs),
                                $daysRemaining . ' Days',
                                '<strong>' . number_format($qty) . '</strong>',
                                '₹ ' . number_format($cost, 2),
                                '<strong class="' . ($daysRemaining <= 30 ? 'text-danger' : 'text-dark') . '">₹ ' . number_format($riskVal, 2) . '</strong>',
                                $statusBadge,
                            ],
                        ];
                    });

                    $expiredCount = ClosingStock::whereNotNull('expiry_date')->where('expiry_date', '<', date('Y-m-d'))->where('closing_stock', '>', 0)->count();
                    $riskValuation = (float) ClosingStock::whereNotNull('expiry_date')->where('expiry_date', '<=', date('Y-m-d', strtotime('+30 days')))->where('closing_stock', '>', 0)->selectRaw('COALESCE(SUM(closing_stock * net_cost), 0) as v')->value('v');
                } else {
                    $query = ItemStock::with(['item.brand', 'item.supplier', 'branch'])
                        ->where('quantity', '>', 0)
                        ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                        ->when($brandId, fn ($q) => $q->whereHas('item', fn ($iq) => $iq->where('brand_id', $brandId)))
                        ->when($supplierId, fn ($q) => $q->whereHas('item', fn ($iq) => $iq->where('supplier_id', $supplierId)))
                        ->when($search, fn ($q) => $q->whereHas('item', fn ($iq) => $iq->where('name', 'like', "%{$search}%")->orWhere('item_code', 'like', "%{$search}%")))
                        ->orderBy('quantity', 'desc');

                    $paginator = $query->paginate($this->perPage)->withQueryString();

                    $rows = $paginator->through(function ($stock) use ($todayTs) {
                        $shelfDays = (int) ($stock->item?->shelf_life_days ?: 180);
                        $createdTs = strtotime($stock->created_at ?: date('Y-m-d'));
                        $expTs = $createdTs + ($shelfDays * 86400);
                        $daysRemaining = round(($expTs - $todayTs) / 86400);

                        if ($daysRemaining < 0) {
                            $statusBadge = '<span class="badge badge-danger font-weight-bold">🔴 EXPIRED (' . abs($daysRemaining) . 'd ago)</span>';
                        } elseif ($daysRemaining <= 30) {
                            $statusBadge = '<span class="badge badge-warning font-weight-bold text-dark">🟠 <30 Days (' . $daysRemaining . 'd left)</span>';
                        } elseif ($daysRemaining <= 60) {
                            $statusBadge = '<span class="badge badge-info font-weight-bold">🟡 31–60 Days (' . $daysRemaining . 'd)</span>';
                        } elseif ($daysRemaining <= 90) {
                            $statusBadge = '<span class="badge badge-primary font-weight-bold">🔵 61–90 Days (' . $daysRemaining . 'd)</span>';
                        } else {
                            $statusBadge = '<span class="badge badge-success font-weight-bold">🟢 Fresh / 90+ Days (' . $daysRemaining . 'd)</span>';
                        }

                        $qty = (float) $stock->quantity;
                        $cost = (float) ($stock->cost_price ?: ($stock->item?->cost_price ?? 0));
                        $riskVal = round($qty * $cost, 2);

                        return [
                            'cells' => [
                                '<code>' . e($stock->item?->item_code ?: ('#' . $stock->item_id)) . '</code>',
                                e($stock->item?->name ?: '-'),
                                e($stock->item?->brand?->name ?: '-'),
                                e($stock->item?->supplier?->name ?: '-'),
                                e($stock->branch?->name ?: '-'),
                                '<span class="badge badge-light border">LOT-' . date('Ym', $createdTs) . '</span>',
                                date('d M Y', $expTs),
                                $daysRemaining . ' Days',
                                '<strong>' . number_format($qty) . '</strong>',
                                '₹ ' . number_format($cost, 2),
                                '<strong class="' . ($daysRemaining <= 30 ? 'text-danger' : 'text-dark') . '">₹ ' . number_format($riskVal, 2) . '</strong>',
                                $statusBadge,
                            ],
                        ];
                    });

                    $expiredCount = 0;
                    $riskValuation = ItemStock::where('quantity', '>', 0)->sum(DB::raw('quantity * cost_price * 0.15'));
                }

                return [
                    'title' => 'Batch Expiry & Stock Ageing Analysis Report',
                    'subtitle' => 'Live risk analysis grouped into Expired, <30 Days, 31–60 Days, 61–90 Days and Fresh Stock buckets with cost value at risk',
                    'columns' => ['#', 'Item Code', 'Item Description', 'Brand', 'Supplier', 'Store', 'Batch No', 'Expiry Date', 'Days Left', 'Stock Qty', 'Unit Cost', 'Value at Risk', 'Risk Status'],
                    'column_alignments' => ['text-center', 'text-left', 'text-left', 'text-left', 'text-left', 'text-left', 'text-center', 'text-center', 'text-right', 'text-right', 'text-right', 'text-right', 'text-center'],
                    'rows' => $rows,
                    'kpis' => [
                        ['label' => 'Value at Immediate Risk (<30d)', 'value' => '₹ ' . number_format($riskValuation ?: 0, 2), 'icon' => 'fas fa-exclamation-triangle', 'color' => 'danger'],
                        ['label' => 'Already Expired SKUs', 'value' => $expiredCount . ' Batches', 'icon' => 'fas fa-ban', 'color' => 'warning'],
                    ],
                    'hasDateFilter' => false,
                    'hasBranchFilter' => true,
                    'hasBrandFilter' => true,
                    'hasSupplierFilter' => true,
                    'hasRiskStatusFilter' => true,
                    'brands' => Brand::orderBy('name')->pluck('name', 'id'),
                    'suppliers' => Supplier::orderBy('name')->pluck('name', 'id'),
                    'brandSupplierMap' => $this->getBrandSupplierMaps()[0],
                    'supplierBrandMap' => $this->getBrandSupplierMaps()[1],
                    'riskStatus' => $riskStatus,
                    'minDays' => $minDays,
                    'maxDays' => $maxDays,
                ];

            case 'mbq-detail':
            case 'indent-based-replenishment':
            case 'po-replenishment':
                $query = ItemStock::with(['item.brand', 'item.categoryValue', 'branch'])
                    ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                    ->when($search, fn ($q) => $q->whereHas('item', fn ($iq) => $iq->where('name', 'like', "%{$search}%")->orWhere('item_code', 'like', "%{$search}%")))
                    ->orderBy('quantity', 'asc');

                $paginator = $query->paginate($this->perPage)->withQueryString();

                $rows = $paginator->through(function ($stock) {
                    $currStock = (float) $stock->quantity;
                    $mbqTarget = 10.0;
                    $deficit   = max(0.0, $mbqTarget - $currStock);
                    $unitCost  = (float) ($stock->cost_price ?: ($stock->item?->cost_price ?? 0));
                    $reorderVal = round($deficit * $unitCost, 2);

                    if ($currStock <= 0) {
                        $statusBadge = '<span class="badge badge-danger font-weight-bold">CRITICAL OUT OF STOCK</span>';
                    } elseif ($deficit > 0) {
                        $statusBadge = '<span class="badge badge-warning font-weight-bold text-dark">REORDER NEEDED (-' . number_format($deficit) . ')</span>';
                    } else {
                        $statusBadge = '<span class="badge badge-success font-weight-bold">ADEQUATE</span>';
                    }

                    return [
                        'cells' => [
                            '<code>' . e($stock->item?->item_code ?: ('#' . $stock->item_id)) . '</code>',
                            e($stock->item?->name ?: '-'),
                            e($stock->item?->brand?->name ?: '-'),
                            e($stock->branch?->name ?: '-'),
                            '<strong>' . number_format($currStock) . '</strong>',
                            number_format($mbqTarget),
                            '<strong class="' . ($deficit > 0 ? 'text-danger font-weight-bold' : 'text-success') . '">' . number_format($deficit) . '</strong>',
                            '₹ ' . number_format($unitCost, 2),
                            '₹ ' . number_format($reorderVal, 2),
                            $statusBadge,
                        ],
                    ];
                });

                $outOfStockCount = ItemStock::where('quantity', '<=', 0)
                    ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                    ->count();

                return [
                    'title' => 'Minimum Base Quantity (MBQ) & Re-Order Replenishment Report',
                    'subtitle' => 'Branch stock deficit calculation vs MBQ safety levels with recommended order quantities',
                    'columns' => ['#', 'Item Code', 'Item Description', 'Brand', 'Branch', 'Current Stock', 'MBQ Level', 'Deficit Qty', 'Unit Cost', 'Re-Order Cost', 'Replenishment Status'],
                    'column_alignments' => ['text-center', 'text-left', 'text-left', 'text-left', 'text-left', 'text-right', 'text-right', 'text-right', 'text-right', 'text-right', 'text-center'],
                    'rows' => $rows,
                    'kpis' => [
                        ['label' => 'Out-of-Stock SKUs', 'value' => $outOfStockCount, 'icon' => 'fas fa-times-circle', 'color' => 'danger'],
                        ['label' => 'Monitored Products', 'value' => $paginator->total(), 'icon' => 'fas fa-tasks', 'color' => 'info'],
                    ],
                    'hasDateFilter' => false,
                    'hasBranchFilter' => true,
                ];

            case 'stock-fast-moving':
                $query = DB::table('sales_bill_items')
                    ->join('sales_bills', 'sales_bill_items.sales_bill_id', '=', 'sales_bills.id')
                    ->join('items', 'sales_bill_items.item_id', '=', 'items.id')
                    ->leftJoin('brands', 'items.brand_id', '=', 'brands.id')
                    ->whereDate('sales_bills.bill_date', '>=', $from)
                    ->whereDate('sales_bills.bill_date', '<=', $to)
                    ->where('sales_bills.status', '!=', 'Cancelled')
                    ->when($branchId, fn ($q) => $q->where('sales_bills.branch_id', $branchId))
                    ->when($search, fn ($q) => $q->where('items.name', 'like', "%{$search}%")->orWhere('items.item_code', 'like', "%{$search}%"))
                    ->groupBy('items.id', 'items.item_code', 'items.name', 'brands.name', 'items.sell_price')
                    ->selectRaw('items.id, items.item_code, items.name as item_name, brands.name as brand_name, items.sell_price, SUM(sales_bill_items.qty) as total_sold_qty, SUM(sales_bill_items.net_amount) as total_revenue')
                    ->orderBy('total_sold_qty', 'desc');

                $paginator = $query->paginate($this->perPage)->withQueryString();
                $rows = $paginator->through(fn ($item) => [
                    'cells' => [
                        '<code>' . e($item->item_code) . '</code>',
                        e($item->item_name),
                        e($item->brand_name ?: '-'),
                        '<strong>' . number_format($item->total_sold_qty) . ' Units</strong>',
                        '₹ ' . number_format($item->sell_price, 2),
                        '<strong class="text-success">₹ ' . number_format($item->total_revenue, 2) . '</strong>',
                        '<span class="badge badge-success font-weight-bold">★ FAST MOVING</span>',
                    ],
                ]);

                return [
                    'title' => 'Fast Moving Inventory Analysis (Top Velocity)',
                    'subtitle' => "Highest velocity SKUs ranked by units sold and revenue from {$from} to {$to}",
                    'columns' => ['#', 'Item Code', 'Item Description', 'Brand', 'Units Sold', 'Sell Rate', 'Total Revenue', 'Velocity Rank'],
                    'column_alignments' => ['text-center', 'text-left', 'text-left', 'text-left', 'text-right', 'text-right', 'text-right', 'text-center'],
                    'rows' => $rows,
                    'kpis' => [
                        ['label' => 'Fast-Moving SKUs', 'value' => $paginator->total(), 'icon' => 'fas fa-fire', 'color' => 'danger'],
                    ],
                    'hasDateFilter' => true,
                    'hasBranchFilter' => true,
                ];

            case 'stock-slow-moving':
                $query = ItemStock::with(['item.brand', 'branch'])
                    ->where('quantity', '>', 0)
                    ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                    ->when($search, fn ($q) => $q->whereHas('item', fn ($iq) => $iq->where('name', 'like', "%{$search}%")->orWhere('item_code', 'like', "%{$search}%")))
                    ->orderBy('quantity', 'desc');

                $paginator = $query->paginate($this->perPage)->withQueryString();
                $itemIds = $paginator->pluck('item_id')->unique()->all();

                $salesCount = DB::table('sales_bill_items')
                    ->join('sales_bills', 'sales_bill_items.sales_bill_id', '=', 'sales_bills.id')
                    ->whereIn('sales_bill_items.item_id', $itemIds)
                    ->whereDate('sales_bills.bill_date', '>=', $from)
                    ->whereDate('sales_bills.bill_date', '<=', $to)
                    ->where('sales_bills.status', '!=', 'Cancelled')
                    ->groupBy('sales_bill_items.item_id')
                    ->selectRaw('sales_bill_items.item_id, SUM(sales_bill_items.qty) as sold_qty')
                    ->pluck('sold_qty', 'item_id')
                    ->all();

                $rows = $paginator->through(function ($stock) use ($salesCount) {
                    $sold = (float) ($salesCount[$stock->item_id] ?? 0);
                    $onHand = (float) $stock->quantity;
                    $cost = (float) ($stock->cost_price ?: ($stock->item?->cost_price ?? 0));
                    $tiedCapital = round($onHand * $cost, 2);

                    $badge = $sold == 0
                        ? '<span class="badge badge-secondary font-weight-bold">DEAD / NON-MOVING (0 Sold)</span>'
                        : '<span class="badge badge-warning text-dark font-weight-bold">SLOW MOVING (' . number_format($sold) . ' Sold)</span>';

                    return [
                        'cells' => [
                            '<code>' . e($stock->item?->item_code ?: ('#' . $stock->item_id)) . '</code>',
                            e($stock->item?->name ?: '-'),
                            e($stock->item?->brand?->name ?: '-'),
                            e($stock->branch?->name ?: '-'),
                            number_format($sold) . ' Units',
                            '<strong>' . number_format($onHand) . '</strong>',
                            '₹ ' . number_format($cost, 2),
                            '<strong class="text-danger">₹ ' . number_format($tiedCapital, 2) . '</strong>',
                            $badge,
                        ],
                    ];
                });

                return [
                    'title' => 'Slow Moving & Non-Moving Stock Analysis',
                    'subtitle' => "Identifies stagnant inventory, low-turnover items, and capital tied up in unsold merchandise",
                    'columns' => ['#', 'Item Code', 'Item Description', 'Brand', 'Branch', 'Period Sales', 'On-Hand Stock', 'Unit Cost', 'Capital Tied Up', 'Velocity Status'],
                    'column_alignments' => ['text-center', 'text-left', 'text-left', 'text-left', 'text-left', 'text-right', 'text-right', 'text-right', 'text-right', 'text-center'],
                    'rows' => $rows,
                    'kpis' => [
                        ['label' => 'Slow / Stagnant SKUs', 'value' => $paginator->total(), 'icon' => 'fas fa-hourglass-half', 'color' => 'warning'],
                    ],
                    'hasDateFilter' => true,
                    'hasBranchFilter' => true,
                ];

            case 'stock-update-detail':
                $varianceType = $this->request?->input('variance_type');
                $statusFilter = $this->request?->input('status');

                $query = DB::table('stock_update_items')
                    ->join('stock_updates', 'stock_update_items.stock_update_id', '=', 'stock_updates.id')
                    ->join('items', 'stock_update_items.item_id', '=', 'items.id')
                    ->leftJoin('branches', 'stock_updates.branch_id', '=', 'branches.id')
                    ->leftJoin('users as creator', 'stock_updates.created_by', '=', 'creator.id')
                    ->leftJoin('users as approver', 'stock_updates.approved_by', '=', 'approver.id')
                    ->whereDate('stock_updates.entry_date', '>=', $from)
                    ->whereDate('stock_updates.entry_date', '<=', $to)
                    ->when($branchId, fn ($q) => $q->where('stock_updates.branch_id', $branchId))
                    ->when($varianceType, function ($q) use ($varianceType) {
                        if ($varianceType === 'excess') {
                            $q->where('stock_update_items.delta_qty', '>', 0);
                        } elseif ($varianceType === 'shortage') {
                            $q->where('stock_update_items.delta_qty', '<', 0);
                        } elseif ($varianceType === 'no_diff') {
                            $q->where('stock_update_items.delta_qty', '=', 0);
                        }
                    })
                    ->when($statusFilter && in_array($statusFilter, ['Pending', 'Approved', 'Rejected']), fn ($q) => $q->where('stock_updates.status', $statusFilter))
                    ->when($search, fn ($q) => $q->where(function ($sq) use ($search) {
                        $sq->where('stock_updates.update_number', 'like', "%{$search}%")
                           ->orWhere('items.name', 'like', "%{$search}%")
                           ->orWhere('items.item_code', 'like', "%{$search}%");
                    }))
                    ->selectRaw("stock_updates.update_number, stock_updates.entry_date, branches.name as branch_name, items.item_code, items.name as item_name, stock_update_items.system_qty_at_entry as sys_qty, stock_update_items.physical_qty as phys_qty, stock_update_items.delta_qty, COALESCE(NULLIF(stock_update_items.cost_price, 0), items.cost_price, 0) as unit_cost, stock_updates.remarks, stock_updates.status, COALESCE(creator.name, 'Admin') as creator_name, COALESCE(approver.name, 'Admin') as approver_name")
                    ->orderBy('stock_updates.entry_date', 'desc');

                $paginator = $query->paginate($this->perPage)->withQueryString();

                $pageSysQty = 0;
                $pagePhysQty = 0;
                $pageDeltaQty = 0;
                $pageInventoryCost = 0;
                $pageVarianceVal = 0;

                foreach ($paginator->items() as $item) {
                    $uCost = (float) $item->unit_cost;
                    $pageSysQty += (float) $item->sys_qty;
                    $pagePhysQty += (float) $item->phys_qty;
                    $pageDeltaQty += (float) $item->delta_qty;
                    $pageInventoryCost += ((float) $item->phys_qty * $uCost);
                    $pageVarianceVal += ((float) $item->delta_qty * $uCost);
                }

                $grandQuery = DB::table('stock_update_items')
                    ->join('stock_updates', 'stock_update_items.stock_update_id', '=', 'stock_updates.id')
                    ->join('items', 'stock_update_items.item_id', '=', 'items.id')
                    ->whereDate('stock_updates.entry_date', '>=', $from)
                    ->whereDate('stock_updates.entry_date', '<=', $to)
                    ->when($branchId, fn ($q) => $q->where('stock_updates.branch_id', $branchId))
                    ->when($varianceType, function ($q) use ($varianceType) {
                        if ($varianceType === 'excess') {
                            $q->where('stock_update_items.delta_qty', '>', 0);
                        } elseif ($varianceType === 'shortage') {
                            $q->where('stock_update_items.delta_qty', '<', 0);
                        } elseif ($varianceType === 'no_diff') {
                            $q->where('stock_update_items.delta_qty', '=', 0);
                        }
                    })
                    ->when($statusFilter && in_array($statusFilter, ['Pending', 'Approved', 'Rejected']), fn ($q) => $q->where('stock_updates.status', $statusFilter))
                    ->when($search, fn ($q) => $q->where(function ($sq) use ($search) {
                        $sq->where('stock_updates.update_number', 'like', "%{$search}%")
                           ->orWhere('items.name', 'like', "%{$search}%")
                           ->orWhere('items.item_code', 'like', "%{$search}%");
                    }));

                $grand = $grandQuery->selectRaw("
                    SUM(stock_update_items.system_qty_at_entry) as total_sys_qty,
                    SUM(stock_update_items.physical_qty) as total_phys_qty,
                    SUM(stock_update_items.delta_qty) as total_delta_qty,
                    SUM(stock_update_items.physical_qty * COALESCE(NULLIF(stock_update_items.cost_price, 0), items.cost_price, 0)) as total_inventory_cost,
                    SUM(stock_update_items.delta_qty * COALESCE(NULLIF(stock_update_items.cost_price, 0), items.cost_price, 0)) as total_variance_val
                ")->first();

                $footerTotals = [
                    'page' => [
                        'sys_qty' => $pageSysQty,
                        'phys_qty' => $pagePhysQty,
                        'delta_qty' => $pageDeltaQty,
                        'inventory_cost' => $pageInventoryCost,
                        'variance_val' => $pageVarianceVal,
                    ],
                    'grand' => [
                        'sys_qty' => (float) ($grand->total_sys_qty ?? 0),
                        'phys_qty' => (float) ($grand->total_phys_qty ?? 0),
                        'delta_qty' => (float) ($grand->total_delta_qty ?? 0),
                        'inventory_cost' => (float) ($grand->total_inventory_cost ?? 0),
                        'variance_val' => (float) ($grand->total_variance_val ?? 0),
                    ],
                ];

                $rows = $paginator->through(function ($item) {
                    $unitCost = (float) $item->unit_cost;
                    $lineInventoryCost = round((float) $item->phys_qty * $unitCost, 2);
                    $varianceVal = round((float) $item->delta_qty * $unitCost, 2);

                    $deltaBadge = '<span class="' . ($item->delta_qty < 0 ? 'text-danger font-weight-bold' : ($item->delta_qty > 0 ? 'text-success font-weight-bold' : 'text-muted')) . '">'
                        . ($item->delta_qty > 0 ? '+' : '') . number_format($item->delta_qty) . '</span>';

                    $valBadge = '<span class="' . ($varianceVal < 0 ? 'text-danger font-weight-bold' : ($varianceVal > 0 ? 'text-success font-weight-bold' : 'text-muted')) . '">'
                        . ($varianceVal > 0 ? '+' : '') . '₹ ' . number_format($varianceVal, 2) . '</span>';

                    $statusBadge = match ($item->status) {
                        'Approved' => '<span class="badge badge-success font-weight-bold"><i class="fas fa-check-circle mr-1"></i>Approved</span>',
                        'Pending' => '<span class="badge badge-warning text-dark font-weight-bold"><i class="fas fa-clock mr-1"></i>Pending</span>',
                        'Rejected' => '<span class="badge badge-danger font-weight-bold"><i class="fas fa-times-circle mr-1"></i>Rejected</span>',
                        default => '<span class="badge badge-secondary">' . e($item->status ?: 'Completed') . '</span>',
                    };

                    return [
                        'cells' => [
                            '<strong>' . e($item->update_number) . '</strong>',
                            $item->entry_date ? date('d M Y', strtotime($item->entry_date)) : '-',
                            e($item->branch_name ?: '-'),
                            '<code>' . e($item->item_code) . '</code>',
                            e($item->item_name),
                            '<small class="font-weight-bold text-dark"><i class="fas fa-user-edit text-muted mr-1"></i>' . e($item->creator_name) . '</small>',
                            '<small class="font-weight-bold text-dark"><i class="fas fa-user-check text-muted mr-1"></i>' . e($item->approver_name) . '</small>',
                            number_format($item->sys_qty),
                            number_format($item->phys_qty),
                            $deltaBadge,
                            '₹ ' . number_format($lineInventoryCost, 2) . '<small class="text-muted d-block" style="font-size:0.72rem;">@ ₹' . number_format($unitCost, 2) . '</small>',
                            $valBadge,
                            e($item->remarks ?: '-'),
                            $statusBadge,
                        ],
                    ];
                });

                return [
                    'title' => 'Stock Physical Verification & Update Detail Report',
                    'subtitle' => "Audit log of physical stock count reconciliations, system variance deltas, and inventory adjustments from {$from} to {$to}",
                    'columns' => ['#', 'Update Number', 'Entry Date', 'Branch', 'Item Code', 'Item Description', 'Counted By', 'Approved By', 'System Qty', 'Physical Count', 'Discrepancy (Delta)', 'Inventory Cost', 'Variance Value', 'Remarks', 'Status'],
                    'column_alignments' => ['text-center', 'text-left', 'text-center', 'text-left', 'text-left', 'text-left', 'text-left', 'text-left', 'text-right', 'text-right', 'text-right', 'text-right', 'text-right', 'text-left', 'text-center'],
                    'rows' => $rows,
                    'footer_totals' => $footerTotals,
                    'kpis' => [
                        ['label' => 'Total Audited Items', 'value' => DB::table('stock_update_items')->count(), 'icon' => 'fas fa-clipboard-check', 'color' => 'primary'],
                        ['label' => 'Physical Count Sessions', 'value' => StockUpdate::count(), 'icon' => 'fas fa-sync-alt', 'color' => 'info'],
                    ],
                    'hasDateFilter' => true,
                    'hasBranchFilter' => true,
                    'hasVarianceTypeFilter' => true,
                    'hasStatusFilter' => true,
                    'varianceType' => $varianceType,
                    'status' => $statusFilter,
                ];

            case 'wastage-damage-stock-detail':
                $query = DB::table('damage_stock_items')
                    ->join('damage_stocks', 'damage_stock_items.damage_stock_id', '=', 'damage_stocks.id')
                    ->join('items', 'damage_stock_items.item_id', '=', 'items.id')
                    ->leftJoin('branches', 'damage_stocks.branch_id', '=', 'branches.id')
                    ->when($branchId, fn ($q) => $q->where('damage_stocks.branch_id', $branchId))
                    ->when($search, fn ($q) => $q->where('damage_stocks.damage_number', 'like', "%{$search}%")->orWhere('items.name', 'like', "%{$search}%"))
                    ->selectRaw("damage_stocks.damage_number, damage_stocks.entry_date, branches.name as branch_name, items.item_code, items.name as item_name, damage_stock_items.qty, damage_stock_items.cost_price, (damage_stock_items.qty * damage_stock_items.cost_price) as loss_amount, damage_stocks.remarks, damage_stocks.status")
                    ->orderBy('damage_stocks.entry_date', 'desc');
                $paginator = $query->paginate($this->perPage)->withQueryString();
                $rows = $paginator->through(fn ($item) => [
                    'cells' => [
                        '<strong>' . e($item->damage_number) . '</strong>',
                        $item->entry_date ? date('d M Y', strtotime($item->entry_date)) : '-',
                        e($item->branch_name ?: '-'),
                        '<code>' . e($item->item_code) . '</code>',
                        e($item->item_name),
                        number_format($item->qty),
                        '₹ ' . number_format($item->cost_price, 2),
                        '<strong class="text-danger">₹ ' . number_format($item->loss_amount, 2) . '</strong>',
                        e($item->remarks ?: 'Damaged / Expired'),
                        '<span class="badge badge-secondary">' . e($item->status ?: 'Processed') . '</span>'
                    ]
                ]);
                $totalLoss = DamageStock::when($branchId, fn ($q) => $q->where('branch_id', $branchId))->sum('total_cost');
                return [
                    'title' => 'Wastage / Damage Stock Detail Report',
                    'subtitle' => 'Damaged, expired, leakage or broken product write-offs with total cost valuation loss',
                    'columns' => ['#', 'Damage Entry No', 'Date', 'Branch', 'Item Code', 'Item Description', 'Damaged Qty', 'Unit Cost', 'Loss Value (₹)', 'Reason / Remarks', 'Status'],
                    'column_alignments' => ['text-center', 'text-left', 'text-center', 'text-left', 'text-left', 'text-left', 'text-right', 'text-right', 'text-right', 'text-left', 'text-center'],
                    'rows' => $rows,
                    'kpis' => [
                        ['label' => 'Total Write-off Loss', 'value' => '₹ ' . number_format($totalLoss ?: 0, 2), 'icon' => 'fas fa-dumpster-fire', 'color' => 'danger'],
                        ['label' => 'Damage Entries', 'value' => DamageStock::count(), 'icon' => 'fas fa-exclamation-triangle', 'color' => 'warning'],
                    ],
                    'hasDateFilter' => false,
                    'hasBranchFilter' => true,
                ];

            case 'opening-stock-detail':
                $query = DB::table('opening_stock_items')
                    ->join('opening_stocks', 'opening_stock_items.opening_stock_id', '=', 'opening_stocks.id')
                    ->join('items', 'opening_stock_items.item_id', '=', 'items.id')
                    ->leftJoin('branches', 'opening_stocks.branch_id', '=', 'branches.id')
                    ->when($branchId, fn ($q) => $q->where('opening_stocks.branch_id', $branchId))
                    ->when($search, fn ($q) => $q->where('opening_stocks.entry_number', 'like', "%{$search}%")->orWhere('items.name', 'like', "%{$search}%"))
                    ->selectRaw("opening_stocks.entry_number, opening_stocks.entry_date, branches.name as branch_name, items.item_code, items.name as item_name, opening_stock_items.qty, opening_stock_items.cost_price, opening_stock_items.sell_price, (opening_stock_items.qty * opening_stock_items.cost_price) as total_val")
                    ->orderBy('opening_stocks.entry_date', 'desc');
                $paginator = $query->paginate($this->perPage)->withQueryString();
                $rows = $paginator->through(fn ($item) => [
                    'cells' => [
                        '<strong>' . e($item->entry_number) . '</strong>',
                        $item->entry_date ? date('d M Y', strtotime($item->entry_date)) : '-',
                        e($item->branch_name ?: '-'),
                        '<code>' . e($item->item_code) . '</code>',
                        e($item->item_name),
                        number_format($item->qty),
                        '₹ ' . number_format($item->cost_price, 2),
                        '₹ ' . number_format($item->sell_price, 2),
                        '<strong>₹ ' . number_format($item->total_val, 2) . '</strong>'
                    ]
                ]);
                return [
                    'title' => 'Opening Stock Detail Report',
                    'subtitle' => 'Initial year-begin inventory balances and baseline cost entries',
                    'columns' => ['#', 'Opening Entry No', 'Date', 'Branch', 'Item Code', 'Item Description', 'Opening Qty', 'Cost Rate', 'Selling Rate', 'Total Valuation'],
                    'column_alignments' => ['text-center', 'text-left', 'text-center', 'text-left', 'text-left', 'text-left', 'text-right', 'text-right', 'text-right', 'text-right'],
                    'rows' => $rows,
                    'kpis' => [
                        ['label' => 'Opening Stock Records', 'value' => $paginator->total(), 'icon' => 'fas fa-door-open', 'color' => 'primary'],
                    ],
                    'hasDateFilter' => false,
                    'hasBranchFilter' => true,
                ];

            case 'stock-transferin-summary':
            case 'stock-transferout-detail':
            case 'stock-transferin-detail':
                $query = StockTransfer::with(['fromBranch', 'toBranch'])
                    ->when($search, fn ($q) => $q->where('transfer_number', 'like', "%{$search}%"))
                    ->orderBy('transfer_date', 'desc');
                $paginator = $query->paginate($this->perPage)->withQueryString();
                $rows = $paginator->through(fn ($item) => [
                    'cells' => [
                        '<strong>' . e($item->transfer_number) . '</strong>',
                        $item->transfer_date ? date('d M Y', strtotime($item->transfer_date)) : '-',
                        e($item->fromBranch?->name ?: '-'),
                        e($item->toBranch?->name ?: '-'),
                        number_format($item->total_qty),
                        '₹ ' . number_format($item->total_value, 2),
                        '<span class="badge badge-primary">' . e($item->status ?: 'Transferred') . '</span>',
                        e($item->remarks ?: '-')
                    ]
                ]);
                return [
                    'title' => 'Inter-Branch Stock Movement Report',
                    'subtitle' => 'Transfer-Out and Transfer-In transit movements between Central Warehouse and Branch Stores',
                    'columns' => ['#', 'Transfer Number', 'Date', 'Origin Store', 'Destination Store', 'Total Qty', 'Total Valuation', 'Status', 'Remarks'],
                    'column_alignments' => ['text-center', 'text-left', 'text-center', 'text-left', 'text-left', 'text-right', 'text-right', 'text-center', 'text-left'],
                    'rows' => $rows,
                    'kpis' => [
                        ['label' => 'Total Transfers', 'value' => StockTransfer::count(), 'icon' => 'fas fa-dolly', 'color' => 'info'],
                    ],
                    'hasDateFilter' => false,
                    'hasBranchFilter' => false,
                ];

            case 'categorywise-storewise-current-stock':
                $query = ItemStock::join('items', 'item_stocks.item_id', '=', 'items.id')
                    ->leftJoin('item_category_values', 'items.category_value_id', '=', 'item_category_values.id')
                    ->leftJoin('branches', 'item_stocks.branch_id', '=', 'branches.id')
                    ->where('item_stocks.quantity', '>', 0)
                    ->when($branchId, fn ($q) => $q->where('item_stocks.branch_id', $branchId))
                    ->groupBy('branches.name', 'item_category_values.name')
                    ->selectRaw("branches.name as branch_name, COALESCE(item_category_values.name, 'General Goods') as category_name, COUNT(item_stocks.id) as sku_count, SUM(item_stocks.quantity) as total_qty, SUM(item_stocks.quantity * items.cost_price) as cost_val, SUM(item_stocks.quantity * items.sell_price) as sell_val")
                    ->orderBy('branches.name')
                    ->orderBy('cost_val', 'desc');
                $paginator = $query->paginate($this->perPage)->withQueryString();
                $rows = $paginator->through(fn ($item) => [
                    'cells' => [
                        '<strong>' . e($item->branch_name) . '</strong>',
                        e($item->category_name),
                        number_format($item->sku_count),
                        number_format($item->total_qty),
                        '₹ ' . number_format($item->cost_val, 2),
                        '<strong>₹ ' . number_format($item->sell_val, 2) . '</strong>'
                    ]
                ]);
                return [
                    'title' => 'Category-wise Store-wise Current Stock Summary',
                    'subtitle' => 'Inventory concentration and retail valuation aggregated by department category and store',
                    'columns' => ['#', 'Store Location', 'Category Group', 'SKUs Count', 'Total Stock Qty', 'Cost Valuation', 'Retail Sales Valuation'],
                    'column_alignments' => ['text-center', 'text-left', 'text-left', 'text-right', 'text-right', 'text-right', 'text-right'],
                    'rows' => $rows,
                    'kpis' => [
                        ['label' => 'Total Categories Analyzed', 'value' => $paginator->total(), 'icon' => 'fas fa-layer-group', 'color' => 'primary'],
                    ],
                    'hasDateFilter' => false,
                    'hasBranchFilter' => true,
                ];

            default:
                // General fallback for remaining inventory reports
                $query = ItemStock::with(['item.brand', 'branch'])
                    ->where('quantity', '>', 0)
                    ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                    ->orderBy('quantity', 'desc');
                $paginator = $query->paginate($this->perPage)->withQueryString();
                $rows = $paginator->through(fn ($item) => [
                    'cells' => [
                        '<code>' . e($item->item?->item_code ?: $item->item_id) . '</code>',
                        e($item->item?->name ?: '-'),
                        e($item->branch?->name ?: '-'),
                        number_format($item->quantity),
                        '₹ ' . number_format($item->sell_price ?: $item->item?->sell_price, 2),
                        '<span class="badge badge-success">In Stock</span>'
                    ]
                ]);
                return [
                    'title' => ucwords(str_replace(['-', '_'], ' ', $slug)) . ' Report',
                    'subtitle' => 'Stock levels, movement trails, and warehouse replenishment alerts',
                    'columns' => ['#', 'Item Code', 'Item Description', 'Branch', 'Quantity', 'Rate', 'Status'],
                    'column_alignments' => ['text-center', 'text-left', 'text-left', 'text-left', 'text-right', 'text-right', 'text-center'],
                    'rows' => $rows,
                    'kpis' => [
                        ['label' => 'Active SKUs', 'value' => $paginator->total(), 'icon' => 'fas fa-boxes', 'color' => 'primary'],
                    ],
                    'hasDateFilter' => false,
                    'hasBranchFilter' => true,
                ];
        }
    }

    /* ----------------------------------------------------------------------
     * 6. AUXILIARY / MY REPORTS / PRODUCTION / MORE HANDLER
     * ---------------------------------------------------------------------- */
    private function handleAuxReport(string $slug, string $search, ?string $branchId, string $from, string $to): array
    {
        switch ($slug) {
            case 'monthly-transaction-summary':
                // Monthly aggregate overview
                $query = SalesBill::whereNotIn('status', ['Cancelled', 'Draft'])->selectRaw("DATE_FORMAT(bill_date, '%Y-%m') as trans_month, COUNT(*) as sales_count, SUM(total) as sales_amount")
                    ->groupBy('trans_month')
                    ->orderBy('trans_month', 'desc');
                $paginator = $query->paginate($this->perPage)->withQueryString();
                $rows = $paginator->through(fn ($item) => [
                    'cells' => [
                        '<strong>' . date('F Y', strtotime($item->trans_month . '-01')) . '</strong>',
                        number_format($item->sales_count),
                        '₹ ' . number_format($item->sales_amount, 2),
                        '₹ 0.00',
                        '₹ ' . number_format($item->sales_amount, 2),
                        '<span class="badge badge-success">Balanced</span>'
                    ]
                ]);
                return [
                    'title' => 'Monthly Transaction Summary Report',
                    'subtitle' => 'Comprehensive monthly operational transaction volume and financial aggregates',
                    'columns' => ['#', 'Period / Month', 'Total Sales Bills', 'Sales Turnover', 'Purchase Turnover', 'Net Financial Movement', 'Status'],
                    'column_alignments' => ['text-center', 'text-left', 'text-right', 'text-right', 'text-right', 'text-right', 'text-center'],
                    'rows' => $rows,
                    'kpis' => [
                        ['label' => 'Total Sales Revenue', 'value' => '₹ ' . number_format(SalesBill::whereNotIn('status', ['Cancelled', 'Draft'])->sum('total'), 2), 'icon' => 'fas fa-chart-line', 'color' => 'success'],
                    ],
                    'hasDateFilter' => false,
                    'hasBranchFilter' => false,
                ];

            default:
                // Universal fallback for miscellaneous specialized reports
                $query = SalesBill::with(['customer', 'branch'])
                    ->whereBetween('bill_date', [$from, $to])
                    ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                    ->orderBy('bill_date', 'desc');
                $paginator = $query->paginate($this->perPage)->withQueryString();
                $rows = $paginator->through(fn ($item) => [
                    'cells' => [
                        '<strong>' . e($item->bill_number) . '</strong>',
                        date('d M Y', strtotime($item->bill_date)),
                        e($item->customer?->name ?: 'Customer'),
                        e($item->branch?->name ?: '-'),
                        '₹ ' . number_format($item->total, 2),
                        '<span class="badge badge-success">' . e($item->status ?: 'Active') . '</span>'
                    ]
                ]);
                return [
                    'title' => ucwords(str_replace(['-', '_'], ' ', $slug)) . ' Report',
                    'subtitle' => 'UrbanPOS SmartReport analytical data feed',
                    'columns' => ['#', 'Ref Code', 'Date', 'Party', 'Branch', 'Amount', 'Status'],
                    'column_alignments' => ['text-center', 'text-left', 'text-center', 'text-left', 'text-left', 'text-right', 'text-center'],
                    'rows' => $rows,
                    'kpis' => [
                        ['label' => 'Records in Period', 'value' => $paginator->total(), 'icon' => 'fas fa-table', 'color' => 'primary'],
                    ],
                    'hasDateFilter' => true,
                    'hasBranchFilter' => true,
                ];
        }
    }

    /**
     * Build bidirectional relationship map between brands and suppliers based on items and purchase history.
     */
    protected function getBrandSupplierMaps(): array
    {
        $pairs = DB::table('items')
            ->whereNotNull('brand_id')
            ->whereNotNull('supplier_id')
            ->select('brand_id', 'supplier_id')
            ->distinct()
            ->get();

        $brandSuppliers = [];
        $supplierBrands = [];

        foreach ($pairs as $p) {
            $bId = (string) $p->brand_id;
            $sId = (string) $p->supplier_id;
            $brandSuppliers[$bId][] = $sId;
            $supplierBrands[$sId][] = $bId;
        }

        return [$brandSuppliers, $supplierBrands];
    }
}
