<?php

namespace App\Services\Menu;

use App\Models\MenuVisibilitySetting;
use App\Models\User;
use App\Services\Reports\ReportPermissionRegistry;
use Spatie\Permission\Models\Role;

class MenuCatalogService
{
    /**
     * Get structured catalog of all main application menus & submenus.
     */
    public static function getMainMenusCatalog(): array
    {
        return [
            'dashboard' => [
                'label' => 'Dashboard & Overview',
                'icon' => 'fas fa-tachometer-alt',
                'category' => 'Dashboard',
                'permission' => null,
                'items' => [
                    'dashboard.home' => ['label' => 'Main Dashboard', 'url' => 'home', 'permission' => null],
                ],
            ],
            'master' => [
                'label' => 'Master Catalog & Entities',
                'icon' => 'fas fa-th-large',
                'category' => 'Master',
                'permission' => 'items.create',
                'items' => [
                    'master.item-categories' => ['label' => 'Item Category', 'url' => 'master/item-categories', 'permission' => 'item-categories.create'],
                    'master.item-category-values' => ['label' => 'Item Category Values', 'url' => 'master/item-category-values', 'permission' => 'item-category-values.create'],
                    'master.product-types' => ['label' => 'Product Types', 'url' => 'master/product-types', 'permission' => 'product-types.create'],
                    'master.brands' => ['label' => 'Brand', 'url' => 'master/brands', 'permission' => 'brands.create'],
                    'master.items' => ['label' => 'Item Master', 'url' => 'master/items', 'permission' => 'items.create'],
                    'master.item-price-change' => ['label' => 'Item Price Change / MRP', 'url' => 'master/item-price-change', 'permission' => 'item-price-change.edit'],
                    'master.tax-slab' => ['label' => 'Tax Slab', 'url' => 'master/aux/tax-slab', 'permission' => 'items.create'],
                    'master.uoms' => ['label' => 'UOM (Unit of Measure)', 'url' => 'master/uoms', 'permission' => 'uoms.create'],
                    'master.customers' => ['label' => 'Customer Master', 'url' => 'master/customers', 'permission' => 'customers.view'],
                    'master.customer-categories' => ['label' => 'Customer Category', 'url' => 'master/customer-categories', 'permission' => 'customer-categories.create'],
                    'master.customer-types' => ['label' => 'Customer Type', 'url' => 'master/customer-types', 'permission' => 'customer-types.create'],
                    'master.states' => ['label' => 'State Master', 'url' => 'master/states', 'permission' => 'customers.view'],
                    'master.cities' => ['label' => 'City Master', 'url' => 'master/cities', 'permission' => 'customers.view'],
                    'master.areas' => ['label' => 'Area Master', 'url' => 'master/areas', 'permission' => 'customers.view'],
                    'master.pet-types' => ['label' => 'Pet Types', 'url' => 'master/pet-types', 'permission' => 'pet-types.create'],
                    'master.breeds' => ['label' => 'Breed Master', 'url' => 'master/breeds', 'permission' => 'breeds.create'],
                    'master.colors' => ['label' => 'Color Master', 'url' => 'master/colors', 'permission' => 'colors.create'],
                    'master.follow-up-cockpit' => ['label' => 'Daily Follow-Up Cockpit', 'url' => 'follow-up-cockpit', 'permission' => 'follow-up-cockpit.view'],
                    'master.follow-up-bulk-classify' => ['label' => 'Item Lifecycle Auto-Tag', 'url' => 'follow-up-cockpit/bulk-classify', 'permission' => 'follow-up-cockpit.view'],
                    'master.coupons' => ['label' => 'Coupons & Offers', 'url' => 'master/coupons', 'permission' => 'loyalty-programs.create'],
                    'master.loyalty-programs' => ['label' => 'Loyalty Programs', 'url' => 'master/loyalty-programs', 'permission' => 'loyalty-programs.create'],
                    'master.loyalty-points' => ['label' => 'Loyalty Points Update', 'url' => 'master/loyalty-points', 'permission' => 'loyalty-programs.create'],
                    'master.suppliers' => ['label' => 'Supplier Master', 'url' => 'master/suppliers', 'permission' => 'suppliers.create'],
                    'master.branches' => ['label' => 'Branches', 'url' => 'master/branches', 'permission' => 'branches.create'],
                    'master.distribution-centre-mapping' => ['label' => 'Distribution Centre Mapping', 'url' => 'master/aux/distribution-centre-mapping', 'permission' => 'branches.create'],
                    'master.registers' => ['label' => 'POS Registers / Counters', 'url' => 'master/registers', 'permission' => 'registers.create'],
                    'master.sales-types' => ['label' => 'Sales Bill Type', 'url' => 'master/sales-types', 'permission' => 'registers.create'],
                    'master.gst-taxes' => ['label' => 'GST Tax Rates', 'url' => 'master/gst-taxes', 'permission' => 'gst-taxes.create'],
                    'master.gst-types' => ['label' => 'GST Types', 'url' => 'master/gst-types', 'permission' => 'gst-types.create'],
                    'master.gstno-restriction' => ['label' => 'GSTNo Restriction Master', 'url' => 'master/aux/gstno-restriction', 'permission' => 'gst-taxes.create'],
                    'master.tender-types' => ['label' => 'Tender Types (Payment Modes)', 'url' => 'master/tender-types', 'permission' => 'tender-types.create'],
                    'master.tender-type-values' => ['label' => 'Tender Type Values', 'url' => 'master/tender-type-values', 'permission' => 'tender-types.create'],
                    // Auxiliary / Advanced Masters
                    'master.assembly' => ['label' => 'Assembly & BOM', 'url' => 'master/aux/assembly', 'permission' => 'items.create'],
                    'master.kit-mapping' => ['label' => 'Kit Mapping', 'url' => 'master/aux/kit-mapping', 'permission' => 'items.create'],
                    'master.item-property' => ['label' => 'Item Property Setting', 'url' => 'master/aux/item-property-setting', 'permission' => 'items.create'],
                    'master.item-ean-upc' => ['label' => 'Item EAN/UPC Entry', 'url' => 'master/aux/item-ean-upc-entry', 'permission' => 'items.create'],
                    'master.uom-mapping' => ['label' => 'UOM Vs Item Mapping', 'url' => 'master/aux/uom-vs-item-mapping', 'permission' => 'items.create'],
                    'master.master-configuration' => ['label' => 'Master Configuration', 'url' => 'master/aux/master-configuration', 'permission' => 'items.create'],
                    'master.unicode-master' => ['label' => 'Unicode Master', 'url' => 'master/aux/unicode-master', 'permission' => 'items.create'],
                    'master.master-attributes' => ['label' => 'Master Attributes', 'url' => 'master/aux/master-attributes', 'permission' => 'items.create'],
                    'master.addon-devices' => ['label' => 'Addon Devices Inactivation', 'url' => 'master/aux/addon-devices', 'permission' => 'items.create'],
                    'master.transporters' => ['label' => 'Transporter', 'url' => 'master/aux/transporters', 'permission' => 'items.create'],
                    'master.freight-settings' => ['label' => 'Freight Settings', 'url' => 'master/aux/freight-settings', 'permission' => 'items.create'],
                ]
            ],
            'sales' => [
                'label' => 'Sales & Billing Counter',
                'icon' => 'fas fa-shopping-cart',
                'category' => 'Sales',
                'permission' => 'sales-bills.create',
                'items' => [
                    'sales.pos' => ['label' => 'POS Terminal', 'url' => 'pos', 'permission' => 'sales-bills.create'],
                    'sales.sales-bills' => ['label' => 'Sales Bills (Tax Invoices)', 'url' => 'sales/sales-bills', 'permission' => 'sales-bills.create'],
                    'sales.sales-returns' => ['label' => 'Sales Returns (Credit Notes)', 'url' => 'sales/sales-returns', 'permission' => 'sales-returns.create'],
                    'sales.sales-quotations' => ['label' => 'Sales Quotations / Estimates', 'url' => 'sales/sales-quotations', 'permission' => 'sales-quotations.create'],
                    'sales.sales-orders' => ['label' => 'Sales Orders', 'url' => 'sales/sales-orders', 'permission' => 'sales-orders.create'],
                    'sales.order-approval' => ['label' => 'Sales Order Approval', 'url' => 'sales/aux/order-approval', 'permission' => 'sales-orders.create'],
                    'sales.sales-delivery-notes' => ['label' => 'Sales Delivery Notes', 'url' => 'sales/delivery-notes', 'permission' => 'sales-delivery-notes.create'],
                    'sales.delivery-note-returns' => ['label' => 'Delivery Note Return', 'url' => 'sales/aux/delivery-note-returns', 'permission' => 'sales-delivery-notes.create'],
                    'sales.eway-bills' => ['label' => 'E-Way Bills Management', 'url' => 'sales/eway-bills', 'permission' => 'eway-bills.create'],
                    'sales.einvoices' => ['label' => 'E-Invoices Portal (IRN)', 'url' => 'sales/einvoices', 'permission' => 'einvoices.view'],
                ]
            ],
            'purchase' => [
                'label' => 'Purchase & Procurement',
                'icon' => 'fas fa-truck',
                'category' => 'Purchase',
                'permission' => 'purchase-invoices.create',
                'items' => [
                    'purchase.purchase-invoices' => ['label' => 'Purchase Invoices (Inward Bill)', 'url' => 'purchase/purchase-invoices', 'permission' => 'purchase-invoices.create'],
                    'purchase.purchase-orders' => ['label' => 'Purchase Orders (PO)', 'url' => 'purchase/purchase-orders', 'permission' => 'purchase-orders.create'],
                    'purchase.purchase-receipt-notes' => ['label' => 'Goods Receipt Notes (GRN)', 'url' => 'purchase/purchase-receipt-notes', 'permission' => 'purchase-receipt-notes.create'],
                    'purchase.purchase-returns' => ['label' => 'Purchase Returns (Debit Notes)', 'url' => 'purchase/purchase-returns', 'permission' => 'purchase-returns.create'],
                    'purchase.purchase-indents' => ['label' => 'Purchase Indents / Requisitions', 'url' => 'purchase/purchase-indents', 'permission' => 'purchase-indents.create'],
                    'purchase.auto-indent' => ['label' => 'Auto Indent', 'url' => 'purchase/aux/auto-indent', 'permission' => 'purchase-indents.create'],
                    'purchase.indent-cancellation' => ['label' => 'Indent Cancellation', 'url' => 'purchase/aux/indent-cancellation', 'permission' => 'purchase-indents.create'],
                    'purchase.indent-cutoff' => ['label' => 'Indent CutOff Time Configuration', 'url' => 'purchase/aux/indent-cutoff', 'permission' => 'purchase-indents.create'],
                ]
            ],
            'till' => [
                'label' => 'Till & Cash Drawer',
                'icon' => 'fas fa-cash-register',
                'category' => 'Till',
                'permission' => 'till.open',
                'items' => [
                    'till.sessions' => ['label' => 'Till Shifts (Open / Close Cash)', 'url' => 'till/sessions', 'permission' => 'till.open'],
                                    ]
            ],
            'inventory' => [
                'label' => 'Inventory & Stock Management',
                'icon' => 'fas fa-boxes',
                'category' => 'Inventory',
                'permission' => 'stock-updates.create',
                'items' => [
                    'inventory.stock-transfers' => ['label' => 'Stock Transfers (Branch / Warehouse)', 'url' => 'inventory/stock-transfers', 'permission' => 'stock-transfers.create'],
                    'inventory.stock-transfer-requests' => ['label' => 'Transfer Out Approval & Auto TI', 'url' => 'inventory/stock-transfers?status=Requested', 'permission' => 'stock-transfers.create'],
                    'inventory.stock-transfer-in' => ['label' => 'Transfer In (Pending Receipt)', 'url' => 'inventory/stock-transfers/pending-receipt', 'permission' => 'stock-transfers.create'],
                    'inventory.stock-updates' => ['label' => 'Stock Adjustments & Corrections', 'url' => 'inventory/stock-updates', 'permission' => 'stock-updates.create'],
                    'inventory.stock-approvals' => ['label' => 'Stock Adjustment Approvals', 'url' => 'inventory/stock-update-approval', 'permission' => 'stock-update-approval.approve'],
                    'inventory.opening-stocks' => ['label' => 'Opening Stock Setup', 'url' => 'inventory/opening-stocks', 'permission' => 'opening-stocks.create'],
                    'inventory.damage-stocks' => ['label' => 'Damage & Wastage Stocks', 'url' => 'inventory/damage-stocks', 'permission' => 'damage-stocks.create'],
                    'inventory.barcode-printing' => ['label' => 'Barcode Label Studio', 'url' => 'inventory/barcode', 'permission' => 'barcode-printing.print'],
                    'inventory.verification-review' => ['label' => 'Stock & Expiry Verification: Review Queue', 'url' => 'inventory/stock-verification/review-queue', 'permission' => 'stock-updates.create'],
                    'inventory.verification-history' => ['label' => 'Stock & Expiry Verification: History & Audit', 'url' => 'inventory/stock-verification/history', 'permission' => 'stock-updates.create'],
                    'inventory.price-markup-markdown' => ['label' => 'Price Fixing (Markup / Markdown)', 'url' => 'inventory/price-fixing/markup-markdown', 'permission' => 'item-price-change.edit'],
                    'inventory.price-level' => ['label' => 'Price Level', 'url' => 'inventory/price-fixing/price-level', 'permission' => 'item-price-change.edit'],
                    'inventory.price-level-items' => ['label' => 'Price Level Vs Items', 'url' => 'inventory/price-fixing/price-level-items', 'permission' => 'item-price-change.edit'],
                    'inventory.change-selling' => ['label' => 'Change Selling Price', 'url' => 'inventory/change-selling', 'permission' => 'item-price-change.edit'],
                    'inventory.change-serial-no' => ['label' => 'Change Serial No', 'url' => 'inventory/change-serial-no', 'permission' => 'stock-updates.create'],
                    'inventory.price-drop' => ['label' => 'Price Drop', 'url' => 'inventory/price-drop', 'permission' => 'item-price-change.edit'],
                    'inventory.kit-recipes' => ['label' => 'Kit Recipes & Assembly', 'url' => 'inventory/kit-recipes', 'permission' => 'kit-recipes.create'],
                    'inventory.kit-preparation' => ['label' => 'Kit Preparation', 'url' => 'inventory/kit-preparation', 'permission' => 'kit-preparation.create'],
                    'inventory.kit-unpack' => ['label' => 'Kit Unpack', 'url' => 'inventory/kit-unpack', 'permission' => 'kit-preparation.create'],
                    'inventory.repack' => ['label' => 'Bulk Repack Operations', 'url' => 'inventory/repack', 'permission' => 'repack.create'],
                    'inventory.shelf-talker' => ['label' => 'Shelf Talker', 'url' => 'inventory/shelf-talker', 'permission' => 'barcode-printing.print'],
                ]
            ],
            'smart_replenishment' => [
                'label' => 'Smart Replenishment (V1)',
                'icon' => 'fas fa-brain',
                'category' => 'Smart Replenishment',
                'permission' => 'smart-replenishment.view',
                'items' => [
                    'smart-replenishment.studio' => ['label' => 'Stock Analysis Studio', 'url' => 'inventory/smart-replenishment', 'permission' => 'smart-replenishment.view'],
                    'smart-replenishment.transfers' => ['label' => 'Inter-Branch Matcher', 'url' => 'inventory/smart-replenishment/transfers', 'permission' => 'smart-replenishment.view'],
                    'smart-replenishment.supplier-orders' => ['label' => 'Supplier PO Orders', 'url' => 'inventory/smart-replenishment/supplier-orders', 'permission' => 'smart-replenishment.view'],
                    'smart-replenishment.settings' => ['label' => 'Rules & Settings', 'url' => 'inventory/smart-replenishment/settings', 'permission' => 'smart-replenishment.edit'],
                ]
            ],
            'tools' => [
                'label' => 'Tools, Utilities & Configurations',
                'icon' => 'fas fa-tools',
                'category' => 'Tools',
                'permission' => 'users.create',
                'items' => [
                    'tools.users' => ['label' => 'User Master', 'url' => 'master/users', 'permission' => 'users.create'],
                    'tools.roles' => ['label' => 'Role & Permission Master', 'url' => 'master/roles', 'permission' => 'users.create'],
                    'tools.financial-years' => ['label' => 'Financial Years', 'url' => 'master/financial-years', 'permission' => 'financial-years.create'],
                    'tools.userwise-config' => ['label' => 'Userwise Configuration', 'url' => 'tools/userwise-config', 'permission' => 'users.create'],
                    'tools.business-config' => ['label' => 'Business Configuration', 'url' => 'tools/business-config', 'permission' => 'users.create'],
                    'tools.function-keys' => ['label' => 'Function Key Mapping', 'url' => 'tools/function-keys', 'permission' => 'users.create'],
                    'tools.ledger-map' => ['label' => 'Ledger Map', 'url' => 'tools/ledger-map', 'permission' => 'ledgers.create'],
                    'tools.asset-ledger' => ['label' => 'Asset LedgerMap', 'url' => 'tools/asset-ledger', 'permission' => 'ledgers.create'],
                    'tools.mail-server' => ['label' => 'Mail Server Configuration', 'url' => 'tools/mail-server', 'permission' => 'users.create'],
                    'tools.category-sequence' => ['label' => 'Category Wise Sequence', 'url' => 'tools/category-sequence', 'permission' => 'document-sequences.edit'],
                    'tools.form-validations' => ['label' => 'Form Field Validations', 'url' => 'tools/form-validations', 'permission' => 'form-validations.edit'],
                    'tools.whatsapp-settings' => ['label' => 'WhatsApp Integration & Templates', 'url' => 'tools/whatsapp-settings', 'permission' => 'whatsapp-settings.edit'],
                    'tools.receipt-designer' => ['label' => 'Receipt & Invoice Print Designer', 'url' => 'tools/receipt-designer', 'permission' => 'receipt-designer.edit'],
                    'tools.document-sequences' => ['label' => 'Document Sequences & Numbering', 'url' => 'tools/document-sequences', 'permission' => 'document-sequences.edit'],
                    'tools.custom-fields' => ['label' => 'No-Code Custom Fields Builder', 'url' => 'tools/custom-fields', 'permission' => 'custom-fields.create'],
                    'tools.bulk-updater' => ['label' => 'Universal Bulk Modifier', 'url' => 'tools/bulk-updater', 'permission' => 'bulk-updater.apply'],
                    'tools.master-migration' => ['label' => 'Master Migration', 'url' => 'tools/master-migration', 'permission' => 'users.create'],
                    'tools.gofrugal-sync' => ['label' => 'UrbanPos TruePOS Sync', 'url' => 'tools/gofrugal-sync', 'permission' => 'users.create'],
                    'tools.backups' => ['label' => 'Database Backups Management', 'url' => 'tools/backups', 'permission' => 'database-backups.create'],
                    'tools.system-health' => ['label' => 'System Health & Diagnostics', 'url' => 'tools/system-health', 'permission' => 'system-health.view'],
                    'tools.system-error-logs' => ['label' => 'System Error & Exception Logs', 'url' => 'tools/system-error-logs', 'permission' => 'system-error-logs.view'],
                    'tools.pos-settings' => ['label' => 'POS Screen Lock Settings', 'url' => 'tools/pos-settings', 'permission' => 'users.create'],
                    'tools.integrations-gst' => ['label' => 'GST E-Filing Hub', 'url' => 'tools/integrations-gst', 'permission' => 'einvoices.view'],
                    'tools.integrations-alert' => ['label' => 'UrbanPos Alert', 'url' => 'tools/integrations-alert', 'permission' => 'whatsapp-settings.edit'],
                    'tools.integrations-gosure' => ['label' => 'UrbanPos Gosure', 'url' => 'tools/integrations-gosure', 'permission' => 'users.create'],
                    'tools.manage-subscription' => ['label' => 'Manage Subscription', 'url' => 'tools/manage-subscription', 'permission' => 'users.create'],
                    'tools.year-begin-sequence' => ['label' => 'Year Begin Sequence Change', 'url' => 'tools/year-begin-sequence', 'permission' => 'document-sequences.edit'],
                    'tools.session-management' => ['label' => 'Session Management', 'url' => 'tools/session-management', 'permission' => 'users.create'],
                    'tools.reprint' => ['label' => 'Reprint', 'url' => 'tools/reprint', 'permission' => 'sales-bills.view'],
                    'tools.multiple-dispatch' => ['label' => 'Multiple Dispatch', 'url' => 'tools/multiple-dispatch', 'permission' => 'sales-bills.create'],
                    'tools.report-scheduler' => ['label' => 'Report Scheduler', 'url' => 'tools/report-scheduler', 'permission' => 'reports-dashboard.view'],
                    'tools.eway-update' => ['label' => 'E-way Update', 'url' => 'tools/eway-update', 'permission' => 'eway-bills.create'],
                    'tools.service-consent' => ['label' => 'Service User Consent', 'url' => 'tools/service-consent', 'permission' => 'users.create'],
                    'tools.module-integrations' => ['label' => 'Module & Menu Integration Manager', 'url' => 'tools/module-integrations', 'permission' => 'users.create'],
                ]
            ],
            'finance' => [
                'label' => 'Finance & Accounts',
                'icon' => 'fas fa-file-invoice-dollar',
                'category' => 'Finance',
                'permission' => 'vouchers.create',
                'items' => [
                    'finance.ledgers' => ['label' => 'Ledger Accounts Master', 'url' => 'finance/ledgers', 'permission' => 'ledgers.create'],
                    'finance.vouchers' => ['label' => 'Voucher Entry (Payment/Receipt/Journal)', 'url' => 'finance/vouchers', 'permission' => 'vouchers.create'],
                    'finance.settlements' => ['label' => 'Customer / Supplier Credit Settlement', 'url' => 'finance/settlements', 'permission' => 'bill-settlements.create'],
                    'finance.reports-hub' => ['label' => 'Finance Reports Hub', 'url' => 'finance/reports', 'permission' => 'vouchers.create'],
                    'finance.day-book' => ['label' => 'Day Book', 'url' => 'finance/reports/day-book', 'permission' => 'vouchers.create'],
                    'finance.general-ledger' => ['label' => 'General Ledger', 'url' => 'finance/reports/general-ledger', 'permission' => 'vouchers.create'],
                    'finance.trial-balance' => ['label' => 'Trial Balance', 'url' => 'finance/reports/trial-balance', 'permission' => 'vouchers.create'],
                    'finance.profit-loss' => ['label' => 'Trading - Profit & Loss', 'url' => 'finance/reports/profit-loss', 'permission' => 'vouchers.create'],
                    'finance.cash-bank-book' => ['label' => 'Cash & Bank Book', 'url' => 'finance/reports/cash-bank-book', 'permission' => 'vouchers.create'],
                    'finance.outstanding-aging' => ['label' => 'Billwise Outstanding Aging', 'url' => 'finance/reports/outstanding-aging', 'permission' => 'vouchers.create'],
                ]
            ],
        ];
    }

    /**
     * Get grouped reports catalog from ReportPermissionRegistry.
     */
    public static function getReportsCatalog(): array
    {
        $allReports = ReportPermissionRegistry::getAllReports();
        $grouped = [];

        foreach ($allReports as $slug => $meta) {
            $cat = $meta['category'] ?? 'General';
            if (!isset($grouped[$cat])) {
                $grouped[$cat] = [
                    'label' => $cat . ' Reports',
                    'category' => $cat,
                    'items' => []
                ];
            }

            $grouped[$cat]['items']['report.' . $slug] = [
                'slug' => $slug,
                'label' => $meta['label'],
                'url' => $meta['url'] ?? "reports/view/{$slug}",
                'permission' => "{$meta['perm_key']}.view",
                'parent_perm' => "{$meta['parent_perm']}.view",
                'has_export' => $meta['has_export'] ?? false,
            ];
        }

        return $grouped;
    }

    /**
     * Quick Presets for 1-click configuration.
     */
    public static function getPresets(): array
    {
        return [
            'minimal_retail' => [
                'name' => 'Minimal Retail POS (Cashier & Simple Store)',
                'description' => 'Only billing, till, inventory, and daily reports enabled. Excess menus hidden in 1 click.',
                'badge' => 'badge-success',
                'enabled_keys' => [
                    // Main Menus
                    'master.items',
                    'master.item-price-change',
                    'master.customers',
                    'sales.pos',
                    'sales.sales-bills',
                    'sales.sales-returns',
                    'till.sessions',
                    'till.movements',
                    'inventory.stock-transfers',
                    'inventory.stock-updates',
                    'tools.whatsapp-settings',
                    'tools.receipt-designer',
                    'tools.module-integrations',
                    // Reports
                    'report.dashboard',
                    'report.sales-summary',
                    'report.billwise-sales',
                    'report.eod',
                    'report.tender-summary',
                    'report.current-stock',
                    'report.reorder-report',
                ],
            ],
            'standard_store' => [
                'name' => 'Standard Supermarket / Store',
                'description' => 'Billing, purchases, suppliers, stock adjustments, GST reports, and accounting ledgers enabled.',
                'badge' => 'badge-primary',
                'enabled_keys' => [
                    // Master
                    'master.items', 'master.item-categories', 'master.brands', 'master.item-price-change',
                    'master.uoms', 'master.customers', 'master.suppliers', 'master.gst-taxes', 'master.registers',
                    // Sales
                    'sales.pos', 'sales.sales-bills', 'sales.sales-returns', 'sales.sales-quotations', 'sales.sales-orders',
                    // Purchase
                    'purchase.purchase-invoices', 'purchase.purchase-orders', 'purchase.purchase-receipt-notes', 'purchase.purchase-returns',
                    // Till
                    'till.sessions', 'till.movements',
                    // Inventory
                    'inventory.stock-transfers', 'inventory.stock-updates', 'inventory.damage-stocks', 'inventory.barcode-printing',
                    // Tools
                    'tools.whatsapp-settings', 'tools.receipt-designer', 'tools.document-sequences', 'tools.backups', 'tools.module-integrations',
                    // Finance
                    'finance.ledgers', 'finance.vouchers', 'finance.settlements', 'finance.day-book',
                    // Reports
                    'report.dashboard', 'report.sales-summary', 'report.billwise-sales', 'report.gst-sales-summary',
                    'report.sales-return-summary', 'report.tender-summary', 'report.eod', 'report.sales-margin-itemwise',
                    'report.purchase-detail', 'report.gst-purchase-summary', 'report.purchase-order-summary', 'report.purchase-margin-analysis',
                    'report.current-stock', 'report.stock-transfer-summary', 'report.damage-stock-summary', 'report.reorder-report',
                    'report.gst-summary-report', 'report.gst-hsn-sales-summary',
                ],
            ],
            'full_erp' => [
                'name' => 'Full Enterprise ERP (All Menus Active)',
                'description' => 'All 320+ menus, submenus, and reports are fully enabled.',
                'badge' => 'badge-dark',
                'enabled_keys' => 'ALL',
            ],
        ];
    }

    /**
     * Apply a preset for a role (or global).
     */
    public static function applyPreset(string $presetKey, ?int $roleId = null): void
    {
        $presets = self::getPresets();
        if (!isset($presets[$presetKey])) {
            return;
        }

        $preset = $presets[$presetKey];

        // If 'ALL', reset all restrictions
        if ($preset['enabled_keys'] === 'ALL') {
            MenuVisibilitySetting::resetRole($roleId);
            return;
        }

        $allMainMenus = self::getMainMenusCatalog();
        $allReports = self::getReportsCatalog();

        $keyMap = [];
        $enabledSet = array_flip($preset['enabled_keys']);

        // Collect all main menu keys
        foreach ($allMainMenus as $cat) {
            foreach (array_keys($cat['items']) as $key) {
                $keyMap[$key] = isset($enabledSet[$key]);
            }
        }

        // Collect all report keys
        foreach ($allReports as $cat) {
            foreach (array_keys($cat['items']) as $key) {
                $keyMap[$key] = isset($enabledSet[$key]);
            }
        }

        // Ensure module-integrations itself is ALWAYS enabled!
        $keyMap['tools.module-integrations'] = true;

        MenuVisibilitySetting::bulkSetVisibility($keyMap, $roleId);
    }

    /**
     * Resolve a menu item key from AdminLTE menu array item.
     */
    public static function resolveMenuKey(array $item): ?string
    {
        if (isset($item['visibility_key'])) {
            return $item['visibility_key'];
        }

        $url = $item['url'] ?? ($item['route'] ?? null);
        if (!$url && isset($item['text'])) {
            return 'category.' . \Illuminate\Support\Str::slug($item['text']);
        }

        if (!$url) return null;

        $trimmed = trim($url, '/');

        // Direct alias dictionary for shorthand and auxiliary routes
        $directMap = [
            'home' => 'dashboard.home',
            'pos' => 'sales.pos',
            'inventory/barcode' => 'inventory.barcode-printing',
            'inventory/barcode-printing' => 'inventory.barcode-printing',
            'inventory/stock-update-approval' => 'inventory.stock-approvals',
            'inventory/stock-updates/approvals' => 'inventory.stock-approvals',
            'inventory/stock-transfers?status=Requested' => 'inventory.stock-transfer-requests',
            'inventory/stock-transfers/pending-receipt' => 'inventory.stock-transfer-in',
            'inventory/stock-verification/review-queue' => 'inventory.verification-review',
            'inventory/stock-verification/history' => 'inventory.verification-history',
            'inventory/price-fixing/markup-markdown' => 'inventory.price-markup-markdown',
            'inventory/price-fixing/price-level' => 'inventory.price-level',
            'inventory/price-fixing/price-level-items' => 'inventory.price-level-items',
            'inventory/change-selling' => 'inventory.change-selling',
            'inventory/change-serial-no' => 'inventory.change-serial-no',
            'inventory/price-drop' => 'inventory.price-drop',
            'inventory/kit-unpack' => 'inventory.kit-unpack',
            'inventory/shelf-talker' => 'inventory.shelf-talker',
            'inventory/smart-replenishment' => 'smart-replenishment.studio',
            'inventory/smart-replenishment/transfers' => 'smart-replenishment.transfers',
            'inventory/smart-replenishment/supplier-orders' => 'smart-replenishment.supplier-orders',
            'inventory/smart-replenishment/settings' => 'smart-replenishment.settings',
            'sales/delivery-notes' => 'sales.sales-delivery-notes',
            'sales/delivery-notes/create' => 'sales.sales-delivery-notes',
            'sales/aux/delivery-note-returns' => 'sales.delivery-note-returns',
            'sales/aux/order-approval' => 'sales.order-approval',
            'sales/aux/transfer-out-approval' => 'inventory.stock-transfer-requests',
            'purchase/aux/auto-indent' => 'purchase.auto-indent',
            'purchase/aux/indent-cancellation' => 'purchase.indent-cancellation',
            'purchase/aux/transfer-in-touch' => 'inventory.stock-transfer-in',
            'purchase/aux/indent-cutoff' => 'purchase.indent-cutoff',
            'till/sessions/open' => 'till.sessions',
            'master/aux/assembly' => 'master.assembly',
            'master/aux/kit-mapping' => 'master.kit-mapping',
            'master/aux/item-property-setting' => 'master.item-property',
            'master/aux/item-ean-upc-entry' => 'master.item-ean-upc',
            'master/aux/uom-vs-item-mapping' => 'master.uom-mapping',
            'master/aux/tax-slab' => 'master.tax-slab',
            'master/states' => 'master.states',
            'master/cities' => 'master.cities',
            'master/areas' => 'master.areas',
            'follow-up-cockpit' => 'master.follow-up-cockpit',
            'follow-up-cockpit/bulk-classify' => 'master.follow-up-bulk-classify',
            'master/loyalty-points' => 'master.loyalty-points',
            'master/coupons' => 'master.coupons',
            'master/pet-types' => 'master.pet-types',
            'master/breeds' => 'master.breeds',
            'master/colors' => 'master.colors',
            'master/aux/gstno-restriction' => 'master.gstno-restriction',
            'master/aux/distribution-centre-mapping' => 'master.distribution-centre-mapping',
            'master/sales-types' => 'master.sales-types',
            'master/tender-type-values' => 'master.tender-type-values',
            'master/aux/master-configuration' => 'master.master-configuration',
            'master/aux/unicode-master' => 'master.unicode-master',
            'master/aux/master-attributes' => 'master.master-attributes',
            'master/aux/addon-devices' => 'master.addon-devices',
            'master/aux/transporters' => 'master.transporters',
            'master/aux/freight-settings' => 'master.freight-settings',
            'master/users' => 'tools.users',
            'master/roles' => 'tools.roles',
            'master/financial-years' => 'tools.financial-years',
            'finance/reports' => 'finance.reports-hub',
            'finance/reports/general-ledger' => 'finance.general-ledger',
            'finance/reports/day-book' => 'finance.day-book',
            'finance/reports/trial-balance' => 'finance.trial-balance',
            'finance/reports/profit-loss' => 'finance.profit-loss',
            'finance/reports/cash-bank-book' => 'finance.cash-bank-book',
            'finance/reports/outstanding-aging' => 'finance.outstanding-aging',
        ];

        if (isset($directMap[$trimmed])) {
            return $directMap[$trimmed];
        }

        // Check report slug
        if ($trimmed === 'reports') {
            return 'report.dashboard';
        }
        if (str_starts_with($trimmed, 'reports/')) {
            $cleanUrl = trim(str_replace(['reports/view/', 'reports/view', 'reports/'], '', $trimmed), '/');
            return 'report.' . ($cleanUrl ?: 'dashboard');
        }

        // Normalize trailing action verbs like /create, /open, /approvals
        $normalizedUrl = preg_replace('/\/(create|open|pending-receipt|approvals)$/', '', $trimmed);
        if (isset($directMap[$normalizedUrl])) {
            return $directMap[$normalizedUrl];
        }

        // Prefix match against main menus catalog
        $catalog = self::getMainMenusCatalog();
        foreach ($catalog as $cat) {
            foreach ($cat['items'] as $itemKey => $meta) {
                $metaUrl = trim($meta['url'], '/');
                if ($trimmed === $metaUrl || str_starts_with($trimmed, $metaUrl . '/')) {
                    return $itemKey;
                }
                if ($normalizedUrl === $metaUrl || str_starts_with($normalizedUrl, $metaUrl . '/')) {
                    return $itemKey;
                }
            }
        }

        // Fallback: replace slashes with dots
        return str_replace('/', '.', $trimmed);
    }

    /**
     * Check if a report should be displayed on reports index page.
     */
    public static function isReportVisible(string $slug, ?User $user = null): bool
    {
        $user = $user ?? auth()->user();
        if (! MenuVisibilitySetting::isVisibleForUser('report.' . $slug, $user)) {
            return false;
        }
        if (in_array($slug, ['day-book', 'general-ledger', 'trial-balance', 'profit-loss', 'cash-bank-book', 'outstanding-aging'], true)) {
            return MenuVisibilitySetting::isVisibleForUser('finance.' . $slug, $user);
        }

        return true;
    }
}
