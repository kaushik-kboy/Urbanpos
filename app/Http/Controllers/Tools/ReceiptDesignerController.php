<?php

namespace App\Http\Controllers\Tools;

use App\Http\Controllers\Controller;
use App\Models\ReceiptSetting;
use App\Models\SalesBill;
use App\Models\StockTransfer;
use App\Models\PurchaseInvoice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ReceiptDesignerController extends Controller
{
    /**
     * Display Receipt Designer live split-screen editor.
     * Supports multiple document types via ?doc=sales_bill|stock_transfer|...
     */
    public function index(Request $request): View
    {
        $supportedTypes = ReceiptSetting::supportedTypes();
        $docType = $request->input('doc', 'sales_bill');

        // Fallback to sales_bill if unknown type passed
        if (!array_key_exists($docType, $supportedTypes)) {
            $docType = 'sales_bill';
        }

        $branches = \App\Models\Branch::where('status', true)->orderBy('name')->get();
        if ($request->has('branch_id')) {
            $rawBranch = $request->input('branch_id');
            if ($rawBranch === 'global' || $rawBranch === 'all' || $rawBranch === '0' || $rawBranch === '') {
                $selectedBranchId = null;
            } else {
                $selectedBranchId = (int) $rawBranch;
            }
        } else {
            $selectedBranchId = session('active_branch_id', auth()->user()?->branch_id) ?: ($branches->first()?->id ?? null);
        }

        // A stale/placeholder branch id (e.g. EnsureActiveBranch's fallback when no branch exists yet)
        // would violate the receipt_settings.branch_id FK on firstOrCreate - fall back to a real one.
        if ($selectedBranchId && ! \App\Models\Branch::whereKey($selectedBranchId)->exists()) {
            $selectedBranchId = $branches->first()?->id;
        }

        $settings = ReceiptSetting::forDocument($docType, $selectedBranchId);

        $sampleBill          = null;
        $sampleTransfer       = null;
        $samplePurchase       = null;
        $sampleSalesReturn    = null;
        $samplePurchaseReturn = null;

        if ($docType === 'sales_bill') {
            $sampleBill = SalesBill::with(['items.item', 'customer.pets', 'branch', 'payments.tenderType'])
                ->when($selectedBranchId, fn ($q) => $q->where('branch_id', $selectedBranchId))
                ->latest('id')
                ->first()
                ?? SalesBill::with(['items.item', 'customer.pets', 'branch', 'payments.tenderType'])->latest('id')->first();
        } elseif ($docType === 'sales_return') {
            $sampleSalesReturn = \App\Models\SalesReturn::with(['items.item', 'customer', 'branch', 'salesBill'])
                ->when($selectedBranchId, fn ($q) => $q->where('branch_id', $selectedBranchId))
                ->latest('id')
                ->first()
                ?? \App\Models\SalesReturn::with(['items.item', 'customer', 'branch', 'salesBill'])->latest('id')->first();
        } elseif ($docType === 'stock_transfer') {
            $sampleTransfer = StockTransfer::with(['items.item', 'fromBranch', 'toBranch'])
                ->when($selectedBranchId, fn ($q) => $q->where('from_branch_id', $selectedBranchId))
                ->latest('id')
                ->first()
                ?? StockTransfer::with(['items.item', 'fromBranch', 'toBranch'])->latest('id')->first();
        } elseif ($docType === 'purchase_invoice') {
            $samplePurchase = PurchaseInvoice::with(['items.item', 'supplier', 'branch'])
                ->when($selectedBranchId, fn ($q) => $q->where('branch_id', $selectedBranchId))
                ->latest('id')
                ->first()
                ?? PurchaseInvoice::with(['items.item', 'supplier', 'branch'])->latest('id')->first();
        } elseif ($docType === 'purchase_return') {
            $samplePurchaseReturn = \App\Models\PurchaseReturn::with(['items.item', 'supplier', 'branch', 'purchaseInvoice'])
                ->when($selectedBranchId, fn ($q) => $q->where('branch_id', $selectedBranchId))
                ->latest('id')
                ->first()
                ?? \App\Models\PurchaseReturn::with(['items.item', 'supplier', 'branch', 'purchaseInvoice'])->latest('id')->first();
        }

        return view('tools.receipt-designer', compact(
            'settings',
            'docType',
            'supportedTypes',
            'branches',
            'selectedBranchId',
            'sampleBill',
            'sampleTransfer',
            'samplePurchase',
            'sampleSalesReturn',
            'samplePurchaseReturn'
        ));
    }

    /**
     * Save updated receipt design configurations for a specific document type.
     */
    public function update(Request $request): RedirectResponse|JsonResponse
    {
        $validated = $request->validate([
            'document_type'          => 'nullable|string|max:50',
            'branch_id'              => 'nullable|exists:branches,id',
            'invoice_format'         => 'nullable|in:thermal,a4_gst',
            'header_layout'          => 'nullable|in:logo_left_address_below,centered,logo_left_address_right,logo_right_address_left',
            'accent_color'           => 'nullable|string|max:20',
            'store_name'             => 'nullable|string|max:100',
            'store_name_size'        => 'nullable|integer|min:12|max:60',
            'document_title'         => 'nullable|string|max:100',
            'header_office_title'    => 'nullable|string|max:100',
            'tagline'                => 'nullable|string|max:150',
            'show_logo'              => 'nullable|boolean',
            'logo_file'              => 'nullable|image|mimes:jpeg,png,jpg,webp,svg|max:2048',
            'logo_width'             => 'nullable|integer|min:30|max:400',
            'header_address'         => 'nullable|string|max:500',
            'phone'                  => 'nullable|string|max:50',
            'phone_alt'              => 'nullable|string|max:50',
            'email'                  => 'nullable|string|max:100',
            'gstin'                  => 'nullable|string|max:30',
            'show_customer_pet_name' => 'nullable|boolean',
            'show_ship_to'           => 'nullable|boolean',
            'show_hsn_code'          => 'nullable|boolean',
            'show_tax_breakup'       => 'nullable|boolean',
            'show_tax_summary_table' => 'nullable|boolean',
            'show_discount'          => 'nullable|boolean',
            'show_payment_details'   => 'nullable|boolean',
            'show_upi_qr'            => 'nullable|boolean',
            'upi_id'                 => 'nullable|string|max:100',
            'upi_payee_name'         => 'nullable|string|max:100',
            'show_barcode'           => 'nullable|boolean',
            'show_signature_box'     => 'nullable|boolean',
            'show_support_qr'        => 'nullable|boolean',
            'support_qr_payload'     => 'nullable|string|max:255',
            'show_order_ref'         => 'nullable|boolean',
            'show_supply_details'    => 'nullable|boolean',
            'show_item_code'         => 'nullable|boolean',
            'show_mrp'               => 'nullable|boolean',
            'show_amount_in_words'   => 'nullable|boolean',
            'show_compliance_notes'  => 'nullable|boolean',
            'show_terms_conditions'  => 'nullable|boolean',
            'show_total_qty'         => 'nullable|boolean',
            'paper_size'             => 'required|in:80mm,58mm,102mm,a4,a5',
            'font_size'              => 'required|in:small,normal,large',
            'terms_conditions'       => 'nullable|string|max:2000',
            'compliance_notes'       => 'nullable|string|max:2000',
            'footer_policy'          => 'nullable|string|max:2000',
            'footer_note'            => 'nullable|string|max:1000',
            'custom_css'             => 'nullable|string|max:2000',
        ]);

        $branchId = !empty($validated['branch_id']) ? (int) $validated['branch_id'] : null;

        $supportedTypes = ReceiptSetting::supportedTypes();
        $docType = $validated['document_type'] ?? 'sales_bill';
        if (!array_key_exists($docType, $supportedTypes)) {
            $docType = 'sales_bill';
        }

        $settings = ReceiptSetting::forDocument($docType, $branchId);

        $invoiceFormat = $validated['invoice_format'] ?? (in_array($validated['paper_size'], ['a4', 'a5']) ? 'a4_gst' : 'thermal');

        $data = [
            'document_type'          => $docType,
            'branch_id'              => $branchId,
            'invoice_format'         => $invoiceFormat,
            'header_layout'          => $validated['header_layout'] ?? ($settings->header_layout ?: 'logo_left_address_below'),
            'accent_color'           => !empty($validated['accent_color']) ? trim($validated['accent_color']) : '#1e40af',
            'store_name'             => !empty($validated['store_name']) ? trim($validated['store_name']) : null,
            'store_name_size'        => (int) ($validated['store_name_size'] ?? 24),
            'document_title'         => !empty($validated['document_title']) ? trim($validated['document_title']) : null,
            'header_office_title'    => !empty($validated['header_office_title']) ? trim($validated['header_office_title']) : 'REGISTERED OFFICE',
            'tagline'                => !empty($validated['tagline']) ? trim($validated['tagline']) : null,
            'show_logo'              => $request->boolean('show_logo'),
            'logo_width'             => (int) ($validated['logo_width'] ?? 120),
            'header_address'         => !empty($validated['header_address']) ? trim($validated['header_address']) : null,
            'phone'                  => !empty($validated['phone']) ? trim($validated['phone']) : null,
            'phone_alt'              => !empty($validated['phone_alt']) ? trim($validated['phone_alt']) : null,
            'email'                  => !empty($validated['email']) ? trim($validated['email']) : null,
            'gstin'                  => !empty($validated['gstin']) ? strtoupper(trim($validated['gstin'])) : null,
            'show_customer_pet_name' => $request->boolean('show_customer_pet_name'),
            'show_ship_to'           => $request->boolean('show_ship_to'),
            'show_hsn_code'          => $request->boolean('show_hsn_code'),
            'show_tax_breakup'       => $request->boolean('show_tax_breakup'),
            'show_tax_summary_table' => $request->boolean('show_tax_summary_table'),
            'show_discount'          => $request->boolean('show_discount'),
            'show_payment_details'   => $request->boolean('show_payment_details'),
            'show_upi_qr'            => $request->boolean('show_upi_qr'),
            'upi_id'                 => !empty($validated['upi_id']) ? trim($validated['upi_id']) : null,
            'upi_payee_name'         => !empty($validated['upi_payee_name']) ? trim($validated['upi_payee_name']) : null,
            'show_barcode'           => $request->boolean('show_barcode'),
            'show_signature_box'     => $request->boolean('show_signature_box'),
            'show_support_qr'        => $request->boolean('show_support_qr'),
            'support_qr_payload'     => !empty($validated['support_qr_payload']) ? trim($validated['support_qr_payload']) : null,
            'show_order_ref'         => $request->boolean('show_order_ref'),
            'show_supply_details'    => $request->boolean('show_supply_details'),
            'show_item_code'         => $request->boolean('show_item_code'),
            'show_mrp'               => $request->boolean('show_mrp'),
            'show_amount_in_words'   => $request->boolean('show_amount_in_words'),
            'show_compliance_notes'  => $request->boolean('show_compliance_notes'),
            'show_terms_conditions'  => $request->boolean('show_terms_conditions'),
            'show_total_qty'         => $request->boolean('show_total_qty'),
            'paper_size'             => $validated['paper_size'],
            'font_size'              => $validated['font_size'],
            'terms_conditions'       => !empty($validated['terms_conditions']) ? trim($validated['terms_conditions']) : null,
            'compliance_notes'       => !empty($validated['compliance_notes']) ? trim($validated['compliance_notes']) : null,
            'footer_policy'          => !empty($validated['footer_policy']) ? trim($validated['footer_policy']) : null,
            'footer_note'            => !empty($validated['footer_note']) ? trim($validated['footer_note']) : null,
            'custom_css'             => !empty($validated['custom_css']) ? trim($validated['custom_css']) : null,
        ];

        // Handle logo file upload if provided
        if ($request->hasFile('logo_file')) {
            $path = $request->file('logo_file')->store('receipt_logos', 'public');
            $data['logo_path'] = '/storage/' . $path;
            $data['show_logo'] = true;
        }

        // 1. Update the target settings for this branch (or global default if branchId is null)
        $settings->update($data);

        // 2. Ensure global default template exists if not already present
        if ($branchId === null || !ReceiptSetting::where('document_type', $docType)->whereNull('branch_id')->exists()) {
            $globalData = $data;
            $globalData['branch_id'] = null;
            ReceiptSetting::updateOrCreate(
                ['document_type' => $docType, 'branch_id' => null],
                $globalData
            );
        }

        $typeLabel = $supportedTypes[$docType]['label'] ?? $docType;
        $branchName = $branchId ? (\App\Models\Branch::find($branchId)?->name ?? "Branch #{$branchId}") : 'All Branches';

        if ($request->ajax() || $request->wantsJson()) {
            return response()->json([
                'success'  => true,
                'message'  => "{$typeLabel} print settings for {$branchName} updated successfully!",
                'settings' => $settings,
            ]);
        }

        $redirectParams = ['doc' => $docType];
        if ($branchId) {
            $redirectParams['branch_id'] = $branchId;
        }

        $redirectUrl = route('tools.receipt-designer.index', $redirectParams);

        return redirect($redirectUrl)
            ->with('success', "{$typeLabel} print settings for {$branchName} updated successfully!");
    }
}
