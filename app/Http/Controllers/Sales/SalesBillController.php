<?php

namespace App\Http\Controllers\Sales;

use App\Http\Controllers\Concerns\HasSorting;
use App\Http\Controllers\Concerns\PaginatesDeep;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Master\CustomerController;
use App\Jobs\DispatchCouponTriggersJob;
use App\Jobs\SyncBillToFollowUpJob;
use App\Models\Area;
use App\Models\Branch;
use App\Models\Breed;
use App\Models\Color;
use App\Models\Customer;
use App\Models\CustomerCategory;
use App\Models\CustomerCoupon;
use App\Models\CustomerType;
use App\Models\DocumentSequence;
use App\Models\Item;
use App\Models\ItemStock;
use App\Models\PetType;
use App\Models\PosSetting;
use App\Models\PurchaseInvoiceItem;
use App\Models\SalesBill;
use App\Models\SalesBillItem;
use App\Models\SalesDeliveryNote;
use App\Models\SalesOrder;
use App\Models\SalesQuotation;
use App\Models\SalesType;
use App\Models\StockLedger;
use App\Models\TenderType;
use App\Models\TillSession;
use App\Models\User;
use App\Models\WhatsAppSetting;
use App\Services\Accounting\CreditLimitGuard;
use App\Services\Accounting\DocumentNumberingService;
use App\Services\Accounting\FinancialYearGuard;
use App\Services\Accounting\LedgerPostingService;
use App\Services\Audit\AuditLogger;
use App\Services\Coupons\CouponService;
use App\Services\DynamicValidationService;
use App\Services\GST\EInvoiceService;
use App\Services\GST\EWayBillService;
use App\Services\Inventory\BatchStockService;
use App\Services\Inventory\StockLedgerService;
use App\Services\Loyalty\LoyaltyService;
use App\Services\Tax\TaxEngine;
use App\Services\WhatsApp\ChatOnClickWhatsAppService;
use Carbon\Carbon;
use Database\Seeders\TenderTypeSeeder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class SalesBillController extends Controller
{
    use HasSorting, PaginatesDeep;

    public function __construct(
        private LedgerPostingService $ledgerPosting,
        private StockLedgerService $stockLedger,
        private TaxEngine $taxEngine,
        private AuditLogger $auditLogger,
        private CreditLimitGuard $creditLimitGuard,
        private FinancialYearGuard $financialYearGuard,
        private LoyaltyService $loyaltyService,
        private CouponService $couponService,
        private ChatOnClickWhatsAppService $whatsAppService,
    ) {}

    public function index(Request $request)
    {
        $query = SalesBill::with(['customer', 'branch', 'payments.tenderType', 'user:id,name']);

        if ($request->filled('search')) {
            $term = trim($request->input('search'));
            $column = $request->input('search_column', 'all');

            // Full bill number typed/scanned: unique-index lookup instead of a substring scan of every bill.
            $numericTerm = preg_replace('/[^\d.]/', '', $term);
            $exactBill = in_array($column, ['bill_number', 'all'], true) && SalesBill::where('bill_number', $term)->exists();
            if ($exactBill) {
                $query->where('bill_number', $term);
            } else {
                $query->where(function ($q) use ($term, $column, $numericTerm) {
                    if ($column === 'bill_number' || $column === 'all') {
                        $q->orWhere('bill_number', 'like', "%{$term}%");
                    }
                    if ($column === 'amount' || $column === 'all') {
                        if (is_numeric($term)) {
                            $q->orWhere('total', (float) $term)
                                ->orWhere('total', 'like', "%{$term}%");
                        } elseif (is_numeric($numericTerm) && $numericTerm !== '') {
                            $q->orWhere('total', (float) $numericTerm)
                                ->orWhere('total', 'like', "%{$numericTerm}%");
                        } elseif (preg_match('/^[0-9.]+$/', $term)) {
                            $q->orWhere('total', 'like', "%{$term}%");
                        }
                    }
                    if (in_array($column, ['customer_name', 'mobile', 'all'])) {
                        // The OR-group MUST be nested: a bare leading orWhere inside whereHas detaches the
                        // customer_id = customers.id correlation (matches every bill + cross-scans customers).
                        $q->orWhereHas('customer', function ($cq) use ($term, $column) {
                            $cq->where(function ($w) use ($term, $column) {
                                if ($column === 'customer_name' || $column === 'all') {
                                    $w->orWhere('name', 'like', "%{$term}%");
                                }
                                if ($column === 'mobile' || $column === 'all') {
                                    $w->orWhere('mobile', 'like', "%{$term}%")
                                        ->orWhere('phone', 'like', "%{$term}%");
                                }
                            });
                        });
                    }
                });
            }
        }

        if ($request->filled('amount')) {
            $amtTerm = preg_replace('/[^\d.]/', '', trim($request->input('amount')));
            if (is_numeric($amtTerm) && $amtTerm !== '') {
                $amt = (float) $amtTerm;
                $query->where(function ($q) use ($amt, $amtTerm) {
                    $q->where('total', $amt)
                        ->orWhere('total', 'like', "{$amtTerm}%");
                });
            }
        }

        if ($request->filled('date_from')) {
            $query->where('bill_date', '>=', $request->input('date_from').' 00:00:00');
        }

        if ($request->filled('date_to')) {
            $query->where('bill_date', '<=', $request->input('date_to').' 23:59:59');
        }

        $branchFilter = $this->resolveBranchFilter($request);
        if ($branchFilter !== 'all') {
            $query->where('branch_id', $branchFilter);
        }

        if ($request->filled('customer_id')) {
            $query->where('customer_id', $request->input('customer_id'));
        }

        if ($request->filled('invoice_type')) {
            $query->where('invoice_type', $request->input('invoice_type'));
        }

        if ($request->filled('sales_type')) {
            $st = trim($request->input('sales_type'));
            if ($st !== '' && strtolower($st) !== 'all') {
                if (strcasecmp($st, 'B2C') === 0) {
                    $query->where(function ($q) {
                        $q->where('sales_type', 'B2C')
                            ->orWhere('sales_type', 'Retail')
                            ->orWhereNull('sales_type');
                    });
                } elseif (strcasecmp($st, 'B2B') === 0) {
                    $query->where('sales_type', 'B2B');
                } else {
                    $query->where('sales_type', $st);
                }
            }
        }

        if ($request->filled('payment_mode')) {
            $pm = trim($request->input('payment_mode'));
            if ($pm !== '' && strtolower($pm) !== 'all') {
                if (strtolower($pm) === 'cash') {
                    $query->where(function ($q) {
                        $q->where('payment_type', 'Cash')
                            ->orWhereNull('payment_type')
                            ->orWhere('payment_type', '')
                            ->orWhereHas('payments.tenderType', fn ($tq) => $tq->where('name', 'Cash')->orWhere('type', 'Cash'));
                    });
                } else {
                    $query->where(function ($q) use ($pm) {
                        $q->where('payment_type', $pm)
                            ->orWhereHas('payments.tenderType', fn ($tq) => $tq->where('name', $pm)->orWhere('type', $pm));
                    });
                }
            }
        }

        $allowedSorts = [
            'bill_number' => 'bill_number',
            'bill_date' => 'bill_date',
            'customer' => fn ($q, $dir) => $q->orderBy(
                Customer::select('name')->whereColumn('customers.id', 'sales_bills.customer_id'),
                $dir
            ),
            'user' => fn ($q, $dir) => $q->orderBy(
                User::select('name')->whereColumn('users.id', 'sales_bills.user_id'),
                $dir
            ),
            'total' => 'total',
            'sales_type' => 'sales_type',
            'invoice_type' => 'invoice_type',
            'payment_mode' => 'payment_type',
            'id' => 'id',
            'created_at' => 'created_at',
        ];
        $this->applySorting($query, $allowedSorts, ['id' => 'desc']);

        $salesBills = $this->paginateDeep($query, 20);
        $branches = Branch::orderBy('name')->pluck('name', 'id');
        $filteredCustId = $request->input('customer_id');
        $customers = Customer::where('status', true)
            ->orderBy('name')
            ->limit(30)
            ->get(['id', 'name', 'mobile'])
            ->mapWithKeys(fn ($c) => [$c->id => $c->mobile ? "{$c->name} ({$c->mobile})" : $c->name]);

        if ($filteredCustId && ! isset($customers[$filteredCustId])) {
            $fc = Customer::find($filteredCustId);
            if ($fc) {
                $customers->put($fc->id, $fc->mobile ? "{$fc->name} ({$fc->mobile})" : $fc->name);
            }
        }

        $invoiceTypes = ['Retail Invoice', 'Tax Invoice', 'Exempted'];
        $dbTenders = TenderType::where('status', true)->pluck('name')->all();
        $paymentModes = array_values(array_unique(array_merge(['Cash', 'Card', 'UPI', 'Credit', 'Split'], $dbTenders)));
        $salesTypes = ['B2B', 'B2C', 'Retail', 'Home', 'IPC'];
        if (Schema::hasTable('sales_types')) {
            $dbTypes = SalesType::where('status', true)->pluck('name')->all();
            $salesTypes = array_values(array_unique(array_merge(['B2B', 'B2C'], $dbTypes, ['Retail', 'Home', 'IPC'])));
        }

        return view('sales.sales-bills.index', compact('salesBills', 'branches', 'customers', 'invoiceTypes', 'paymentModes', 'salesTypes', 'branchFilter'));
    }

    public function posTerminal(Request $request)
    {
        $options = $this->formOptions();
        $options['nextBillNumber'] = $this->previewNextNumber();
        $options['posLockEnabled'] = PosSetting::isLockEnabled();
        $options['activeTillSession'] = TillSession::where('user_id', auth()->id())
            ->where('status', 'Open')
            ->latest()
            ->first();

        // Customer Master Form dropdown options for modal
        $options['customerCategories'] = CustomerCategory::where('status', true)->orderBy('name')->pluck('name', 'id');
        $options['areas'] = Area::where('status', true)->orderBy('name')->pluck('name', 'id');
        $options['petTypes'] = PetType::where('status', true)->orderBy('name')->pluck('name', 'id');
        $options['breeds'] = Breed::where('status', true)->orderBy('name')->pluck('name', 'id');
        $options['colors'] = Color::where('status', true)->orderBy('name')->pluck('name', 'id');

        // Default or walk-in customer detection
        $walkInCust = Customer::where('status', true)
            ->where(function ($q) {
                $q->where('name', 'like', '%walk%')
                    ->orWhere('name', 'like', '%cash%')
                    ->orWhere('name', 'like', '%retail%');
            })->first();

        if ($walkInCust && ! isset($options['customers'][$walkInCust->id])) {
            $options['customers']->put($walkInCust->id, $walkInCust->name);
        }

        $targetBillId = $request->input('view_id') ?: $request->input('edit_id');
        $isViewOnly = $request->filled('view_id') || $request->input('mode') === 'view';
        $options['isViewOnly'] = $isViewOnly;

        if ($targetBillId) {
            $editBill = SalesBill::with(['items.item.gstTax', 'customer.category', 'customer.area', 'customer.addresses.area', 'customer.pets.petType', 'customer.pets.breed', 'branch', 'payments.tenderType', 'payments.tenderTypeValue'])->findOrFail($targetBillId);
            if (! $isViewOnly && $editBill->hasIrn()) {
                return redirect()->route('pos.terminal')
                    ->with('error', "Bill #{$editBill->bill_number} has an active Government E-Invoice IRN and cannot be edited.");
            }
            $branchId = (int) $editBill->branch_id;
            $batchService = app(BatchStockService::class);
            $hasEditBillLedger = StockLedger::where(function ($q) {
                $q->where('reference_type', 'SalesBill')
                    ->orWhere('reference_type', SalesBill::class);
            })
                ->where('reference_id', $editBill->id)
                ->whereNull('reversal_of')
                ->exists();

            foreach ($editBill->items as $billItem) {
                $currentStock = (float) (ItemStock::where('item_id', $billItem->item_id)
                    ->where('branch_id', $branchId)
                    ->value('quantity') ?? 0);
                $billItem->stock = max((float) $billItem->qty, $currentStock + (float) $billItem->qty);

                $batches = $batchService->getItemBatches($billItem->item_id, $branchId, $editBill->id);
                $matchingBatch = $batches->first(function ($b) use ($billItem) {
                    if ($billItem->batch_no && ! empty($b['batch_no'])) {
                        return trim((string) $b['batch_no']) === trim((string) $billItem->batch_no)
                            || trim((string) ($b['raw_batch_no'] ?? '')) === trim((string) $billItem->batch_no);
                    }
                    if ($billItem->exp_date && ! empty($b['exp_date'])) {
                        return substr((string) $b['exp_date'], 0, 10) === substr((string) $billItem->exp_date, 0, 10);
                    }

                    return false;
                }) ?? $batches->first();

                $baseBatchQty = $matchingBatch ? (float) ($matchingBatch['remaining_qty'] ?? 0) : $billItem->stock;
                $billItem->batch_stock = max((float) $billItem->qty, $baseBatchQty);
            }
            $options['editBill'] = $editBill;
            $defaultCustId = $editBill->customer_id;
            $options['defaultCustomerId'] = $defaultCustId;
            $options['defaultCustomer'] = $editBill->customer;
        } else {
            $options['defaultCustomerId'] = null;
            $options['defaultCustomer'] = null;
        }

        return view('pos.terminal', $options);
    }

    public function create(Request $request)
    {
        $options = [];
        $convertedItems = null;
        $sourceCustId = null;

        if ($request->filled('from_quotation')) {
            $quotation = SalesQuotation::with(['items.item.gstTax', 'customer', 'branch'])
                ->findOrFail($request->input('from_quotation'));
            $options['sourceQuotation'] = $quotation;
            $options['convertedItems'] = $quotation->items;
            $convertedItems = $quotation->items;
            $sourceCustId = $quotation->customer_id;
        } elseif ($request->filled('from_order')) {
            $order = SalesOrder::with(['items.item.gstTax', 'customer', 'branch'])
                ->findOrFail($request->input('from_order'));
            if ($order->status === 'Cancelled') {
                return redirect()->route('sales.sales-orders.show', $order)
                    ->with('error', "Cannot create a bill from cancelled sales order {$order->order_number}.");
            }
            $options['sourceOrder'] = $order;
            $options['convertedItems'] = $order->items;
            $convertedItems = $order->items;
            $sourceCustId = $order->customer_id;
        } elseif ($request->filled('from_delivery_note')) {
            $deliveryNote = SalesDeliveryNote::with(['items.item.gstTax', 'customer', 'branch'])
                ->findOrFail($request->input('from_delivery_note'));
            $options['sourceDeliveryNote'] = $deliveryNote;
            $convertedItems = $deliveryNote->items->map(function ($dnItem) {
                return (object) [
                    'item_id' => $dnItem->item_id,
                    'item' => $dnItem->item,
                    'qty' => $dnItem->dispatched_qty,
                    'sell_price' => $dnItem->unit_price,
                    'mrp' => $dnItem->mrp ?? $dnItem->item->mrp,
                    'cost_at_sale' => $dnItem->cost_at_dispatch,
                    'disc_percent' => 0,
                    'disc_amount' => 0,
                    'gst_percent' => (float) ($dnItem->item->gstTax?->igst ?? 0),
                    'gst_tax_amount' => 0,
                    'cgst_amount' => 0,
                    'sgst_amount' => 0,
                    'igst_amount' => 0,
                    'net_amount' => $dnItem->line_total,
                ];
            });
            $options['convertedItems'] = $convertedItems;
            $sourceCustId = $deliveryNote->customer_id;
        }

        $options = array_merge($options, $this->formOptions(null, $convertedItems, $sourceCustId));
        $options['nextBillNumber'] = $this->previewNextNumber();

        return view('sales.sales-bills.create', $options);
    }

    public function store(Request $request)
    {
        $data = $this->validateData($request);
        $this->financialYearGuard->assertOpenForPosting($data['header']['bill_date']);

        $postingKey = $data['header']['posting_key'] ?? null;
        if ($postingKey) {
            $existing = SalesBill::where('posting_key', $postingKey)->first();
            if ($existing) {
                if ($request->wantsJson()) {
                    return response()->json([
                        'success' => true,
                        'id' => $existing->id,
                        'bill_number' => $existing->bill_number,
                        'duplicate_prevented' => true,
                    ]);
                }

                return redirect()->route('sales.sales-bills.index')->with('status', "Sales Bill {$existing->bill_number} created successfully.");
            }
        }

        $lock = $postingKey ? Cache::lock('pos_bill_lock_'.md5($postingKey), 10) : null;
        try {
            if ($lock) {
                $lock->block(5);
                // Re-check after acquiring lock in case concurrent process completed
                $existing = SalesBill::where('posting_key', $postingKey)->first();
                if ($existing) {
                    if ($request->wantsJson()) {
                        return response()->json([
                            'success' => true,
                            'id' => $existing->id,
                            'bill_number' => $existing->bill_number,
                            'duplicate_prevented' => true,
                        ]);
                    }

                    return redirect()->route('sales.sales-bills.index')->with('status', "Sales Bill {$existing->bill_number} created successfully.");
                }
            }

            $salesBill = DB::transaction(function () use ($data, $request) {
                $isDateReadonly = app(DynamicValidationService::class)->isFieldReadonly('sales_bills', 'bill_date');
                if ($isDateReadonly || empty($data['header']['bill_date'])) {
                    $data['header']['bill_date'] = Carbon::now('Asia/Kolkata')->format('Y-m-d H:i:s');
                } else {
                    $data['header']['bill_date'] = Carbon::parse($data['header']['bill_date'], 'Asia/Kolkata')->setTimezone('Asia/Kolkata')->format('Y-m-d H:i:s');
                }

                $lines = $this->computeLines($data['items'], $data['header']);

                // If converted from delivery note, physical stock was already deducted at dispatch
                if (empty($data['header']['sales_delivery_note_id'])) {
                    $this->assertStockAvailable($lines, $data['header']['branch_id']);
                }

                $totals = $this->computeTotals($lines, $data);

                $couponDiscount = 0.0;
                $couponCode = null;
                $customerCouponId = $request->filled('customer_coupon_id') ? (int) $request->input('customer_coupon_id') : null;
                if ($customerCouponId) {
                    $cc = CustomerCoupon::findOrFail($customerCouponId);
                    $channel = strtolower((string) ($data['header']['invoice_type'] ?? '')) === 'spa' ? 'spa' : 'retail';
                    $calc = $this->couponService->calculateDiscount(
                        $cc,
                        (int) $data['header']['customer_id'],
                        $lines,
                        $channel,
                        (float) $request->input('redeemed_loyalty_points', 0),
                        ! empty($data['header']['branch_id']) ? (int) $data['header']['branch_id'] : null
                    );
                    $couponDiscount = $calc['discount'];
                    $couponCode = $cc->unique_code;
                    if ($couponDiscount > 0) {
                        $totals['bill_discount'] = round($totals['bill_discount'] + $couponDiscount, 2);
                        $totals['disc_amount'] = round($totals['disc_amount'] + $couponDiscount, 2);
                        $totals['total'] = round(max(0, $totals['total'] - $couponDiscount), 2);
                    }
                }

                $this->assertCreditPaymentAllowed((int) $data['header']['customer_id'], $data);
                $this->assertCreditLimit((int) $data['header']['customer_id'], $totals['total']);

                // GSTR-1 posting-time snapshot: classify B2B/B2C off what the
                // customer's GSTIN actually was right now, not whatever it might
                // be later if edited — see docs/GSTR1-AUDIT.md.
                $customerGstin = ! empty($data['header']['customer_gstin'])
                    ? trim((string) $data['header']['customer_gstin'])
                    : Customer::where('id', $data['header']['customer_id'])->value('gst_no');
                if (empty($data['header']['user_id'])) {
                    $data['header']['user_id'] = auth()->id();
                }

                $submittedBillNumber = trim((string) ($data['header']['bill_number'] ?? ''));
                $billBranchId = $data['header']['branch_id'] ?? null;
                $billPaymentType = $data['header']['payment_type'] ?? null;

                $assignedBillNumber = $submittedBillNumber !== ''
                    ? $submittedBillNumber
                    : $this->nextNumber($billBranchId, $billPaymentType);

                // If submitted bill number already exists in DB, generate fresh sequence to avoid duplicate exception
                if ($submittedBillNumber !== '' && SalesBill::where('bill_number', $submittedBillNumber)->exists()) {
                    $assignedBillNumber = $this->nextNumber($billBranchId, $billPaymentType);
                }

                $salesBill = SalesBill::create(array_merge($data['header'], $totals, [
                    'bill_number' => $assignedBillNumber,
                    'customer_gstin' => $customerGstin ?: null,
                    'customer_coupon_id' => $customerCouponId,
                    'coupon_code' => $couponCode,
                    'coupon_discount' => $couponDiscount,
                ]));

                if ($customerCouponId) {
                    $this->couponService->redeemForBill($customerCouponId, $salesBill);
                }

                $createdItems = $salesBill->items()->createMany($lines);

                // Stock posting: if converted from a SalesDeliveryNote, physical stock
                // was already dispatched. We only update cost_at_sale on bill items without
                // duplicating stock in stock_ledger.
                if (! empty($data['header']['sales_delivery_note_id'])) {
                    $sdn = SalesDeliveryNote::with('items')->find($data['header']['sales_delivery_note_id']);
                    if ($sdn) {
                        $sdn->update([
                            'status' => 'Invoiced',
                            'sales_bill_id' => $salesBill->id,
                        ]);
                        $sdnCosts = $sdn->items->pluck('cost_at_dispatch', 'item_id');
                        foreach ($createdItems as $item) {
                            $cost = $sdnCosts[$item->item_id] ?? 0;
                            if ($cost > 0) {
                                $item->update(['cost_at_sale' => $cost]);
                            }
                        }
                    }
                } else {
                    $this->postStock($createdItems, $salesBill);
                }

                $this->persistPayments($salesBill, $data, $totals['total']);
                $this->ledgerPosting->postSalesBill($salesBill);

                $this->loyaltyService->accruePointsForBill($salesBill);

                if ($request->filled('redeemed_loyalty_points') && (float) $request->input('redeemed_loyalty_points') > 0) {
                    $this->loyaltyService->redeemPointsForBill(
                        $salesBill,
                        (float) $request->input('redeemed_loyalty_points'),
                        $request->filled('redeemed_loyalty_amount') ? (float) $request->input('redeemed_loyalty_amount') : null
                    );
                }

                if ($request->filled('from_quotation_id')) {
                    SalesQuotation::where('id', $request->input('from_quotation_id'))->update([
                        'status' => 'Converted',
                        'converted_sales_bill_id' => $salesBill->id,
                    ]);
                }

                if ($request->filled('from_order_id')) {
                    SalesOrder::where('id', $request->input('from_order_id'))->update([
                        'status' => 'Converted',
                        'converted_sales_bill_id' => $salesBill->id,
                    ]);
                }

                return $salesBill;
            });
        } finally {
            optional($lock)->release();
        }

        $einvoiceNotice = '';
        try {
            $einvService = app(EInvoiceService::class);
            if ($einvService->isEligibleForAutoUpload($salesBill)) {
                $einvResult = $einvService->uploadToGovernment($salesBill);
                $salesBill->refresh();
                if ($einvResult['success']) {
                    $einvoiceNotice = ' | Govt E-Invoice IRN generated automatically!';
                } else {
                    $einvoiceNotice = ' | Govt E-Invoice flagged in Failed tab: '.($einvResult['error'] ?? 'Check details');
                }
            }
        } catch (\Throwable $e) {
            Log::error("Auto E-Invoice exception for bill {$salesBill->bill_number}: ".$e->getMessage());
        }

        // Auto E-Way Bill generation (same pattern as E-Invoice above)
        $ewayNotice = '';
        try {
            if ($salesBill->requiresEwayBill() && ! $salesBill->hasEwayBill()) {
                $ewayService = app(EWayBillService::class);
                $ewayResult = $ewayService->generateEwb($salesBill);
                if ($ewayResult['success']) {
                    $ewayNotice = ' | E-Way Bill '.($ewayResult['ewb_no'] ?? '').' generated!';
                }
            }
        } catch (\Throwable $e) {
            Log::warning("Auto EWB exception for bill {$salesBill->bill_number}: ".$e->getMessage());
        }

        $saveAction = $request->input('save_action', 'save');
        $whatsappNotice = '';
        $waResult = null;
        $autoWhatsappUrl = null;
        try {
            $waSettings = WhatsAppSetting::current($salesBill->branch_id);
            $custPhone = $salesBill->customer?->phone ?: $salesBill->customer?->mobile;
            $cleanCustPhone = $this->whatsAppService->sanitizePhone($custPhone);

            if ($cleanCustPhone) {
                $publicReceiptUrl = $this->whatsAppService->getPublicReceiptUrl($salesBill);
                $msg = urlencode('Hello '.($salesBill->customer->name ?? 'Customer').", thank you for your purchase! Your invoice #{$salesBill->bill_number} for Rs. ".number_format($salesBill->total, 2).' is ready: '.$publicReceiptUrl);
                $autoWhatsappUrl = "https://api.whatsapp.com/send?phone={$cleanCustPhone}&text={$msg}";
            }

            // Send WhatsApp invoice when user explicitly clicks Save & WhatsApp or requests it, OR when auto_send_on_bill is enabled in settings
            $shouldSend = ($saveAction === 'whatsapp' || $request->boolean('send_whatsapp') || ($waSettings->auto_send_on_bill && $waSettings->is_active)) && ! empty($cleanCustPhone);

            if ($shouldSend && $waSettings->is_active) {
                $waResult = $this->whatsAppService->sendSalesBillInvoice($salesBill);
                if ($waResult['success'] ?? false) {
                    $whatsappNotice = ' | WhatsApp invoice sent to +'.$waResult['phone'];
                } elseif (! empty($waResult['error'])) {
                    $whatsappNotice = ' | WhatsApp notice: '.$waResult['error'];
                }
            }
        } catch (\Throwable $e) {
            Log::error("WhatsApp dispatch failed for bill {$salesBill->bill_number}: ".$e->getMessage());
        }

        // Async sync to Follow-up CRM (urban.indianpetcompany.com)
        try {
            SyncBillToFollowUpJob::dispatch($salesBill->id);
        } catch (\Throwable $e) {
            Log::warning("Failed to dispatch SyncBillToFollowUpJob for bill {$salesBill->bill_number}: ".$e->getMessage());
        }

        // Auto-issue 2nd-visit / Retail<->Spa cross-sell coupons & send WhatsApp
        try {
            DispatchCouponTriggersJob::dispatch($salesBill->id);
        } catch (\Throwable $e) {
            Log::warning("Failed to dispatch DispatchCouponTriggersJob for bill {$salesBill->bill_number}: ".$e->getMessage());
        }

        // Non-blocking: compute 3-level consumption cycles, cancel early-repurchase reminders, & attribute conversions
        try {
            $cycleOverrides = ['by_line' => [], 'by_item' => []];
            foreach ($request->input('items', []) as $idx => $line) {
                $ovr = $line['override_cycle_days'] ?? null;
                if (! empty($ovr) && (int) $ovr > 0) {
                    $cycleOverrides['by_line'][$idx] = (int) $ovr;
                    if (! empty($line['item_id'])) {
                        $cycleOverrides['by_item'][(int) $line['item_id']] = (int) $ovr;
                    }
                }
            }
            app(\App\Services\Consumption\ConsumptionScheduleEngine::class)->syncForBill($salesBill, $cycleOverrides);
        } catch (\Throwable $e) {
            Log::warning("ConsumptionScheduleEngine sync failed on bill {$salesBill->bill_number}: ".$e->getMessage());
        }

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'id' => $salesBill->id,
                'bill_number' => $salesBill->bill_number,
                'total' => $salesBill->total,
                'customer' => $salesBill->customer,
                'irn' => $salesBill->irn,
                'ack_no' => $salesBill->ack_no,
                'ack_date' => $salesBill->ack_date ? $salesBill->ack_date->format('d/m/Y h:i A') : null,
                'einvoice_status' => $salesBill->einvoice_status,
                'einvoice_qr_url' => $salesBill->hasIrn() ? $salesBill->getEinvoiceQrUrl() : null,
                'whatsapp_sent' => $waResult['success'] ?? null,
                'whatsapp_error' => $waResult['error'] ?? null,
                'whatsapp_notice' => $whatsappNotice,
                'auto_whatsapp_url' => $autoWhatsappUrl,
                'message' => "Sales Bill {$salesBill->bill_number} created successfully.{$einvoiceNotice}{$ewayNotice}{$whatsappNotice}",
            ]);
        }

        $redirect = redirect()->route('sales.sales-bills.index')
            ->with('status', "Sales Bill {$salesBill->bill_number} created successfully.{$einvoiceNotice}{$ewayNotice}{$whatsappNotice}");

        if ($saveAction === 'print') {
            $redirect->with('auto_print_url', route('sales.sales-bills.receipt', $salesBill));
        } elseif ($saveAction === 'whatsapp' && $autoWhatsappUrl) {
            $redirect->with('auto_whatsapp_url', $autoWhatsappUrl);
        }

        return $redirect;
    }

    public function edit(SalesBill $salesBill)
    {
        if ($salesBill->hasIrn()) {
            return redirect()->route('sales.sales-bills.show', $salesBill)
                ->with('error', "Bill #{$salesBill->bill_number} has an active Government E-Invoice IRN and cannot be edited as per GST compliance.");
        }

        $salesBill->load(['items.item.gstTax', 'customer', 'payments.tenderType', 'payments.tenderTypeValue']);

        $branchId = (int) $salesBill->branch_id;
        $batchService = app(BatchStockService::class);
        $hasSalesBillLedger = StockLedger::where(function ($q) {
            $q->where('reference_type', 'SalesBill')
                ->orWhere('reference_type', SalesBill::class);
        })
            ->where('reference_id', $salesBill->id)
            ->whereNull('reversal_of')
            ->exists();

        foreach ($salesBill->items as $billItem) {
            $currentStock = (float) (ItemStock::where('item_id', $billItem->item_id)
                ->where('branch_id', $branchId)
                ->value('quantity') ?? 0);
            $billItem->stock = max((float) $billItem->qty, $currentStock + (float) $billItem->qty);

            $batches = $batchService->getItemBatches($billItem->item_id, $branchId, $salesBill->id);
            $matchingBatch = $batches->first(function ($b) use ($billItem) {
                if ($billItem->batch_no && ! empty($b['batch_no'])) {
                    return trim((string) $b['batch_no']) === trim((string) $billItem->batch_no)
                        || trim((string) ($b['raw_batch_no'] ?? '')) === trim((string) $billItem->batch_no);
                }
                if ($billItem->exp_date && ! empty($b['exp_date'])) {
                    return substr((string) $b['exp_date'], 0, 10) === substr((string) $billItem->exp_date, 0, 10);
                }

                return false;
            }) ?? $batches->first();

            $baseBatchQty = $matchingBatch ? (float) ($matchingBatch['remaining_qty'] ?? 0) : $billItem->stock;
            $billItem->batch_stock = max((float) $billItem->qty, $baseBatchQty);
        }

        return view('sales.sales-bills.edit', array_merge(['salesBill' => $salesBill], $this->formOptions($salesBill, $salesBill->items, $salesBill->customer_id)));
    }

    public function show(SalesBill $salesBill)
    {
        $salesBill->load(['customer', 'branch', 'items.item.gstTax', 'payments.tenderType', 'payments.tenderTypeValue']);

        return view('sales.sales-bills.show', compact('salesBill'));
    }

    public function receipt(SalesBill $salesBill)
    {
        $salesBill->load(['customer.pets', 'pet.breed', 'pet.petType', 'branch', 'items.item.gstTax', 'payments.tenderType', 'payments.tenderTypeValue']);

        return view('sales.sales-bills.receipt', [
            'salesBill' => $salesBill,
            'isPublicGuest' => false,
        ]);
    }

    public function openByBillNumber(string $billNumber)
    {
        $cleanNumber = trim(urldecode($billNumber));
        $salesBill = SalesBill::where('bill_number', $cleanNumber)->first();

        if (! $salesBill) {
            $salesBill = SalesBill::where('bill_number', 'like', "%{$cleanNumber}%")->first();
        }

        if ($salesBill) {
            return redirect()->route('sales.sales-bills.show', $salesBill);
        }

        return redirect()->route('sales.sales-bills.index', ['search' => $cleanNumber])
            ->with('warning', "Sales bill \"{$cleanNumber}\" could not be found directly.");
    }

    /**
     * Public guest view for client to access/print receipt from WhatsApp link without login.
     */
    public function publicReceipt(SalesBill $salesBill, string $hash)
    {
        if (! $this->whatsAppService->verifyReceiptHash($salesBill, $hash)) {
            abort(403, 'Invalid or expired receipt security link.');
        }

        $salesBill->load(['customer.pets', 'pet.breed', 'pet.petType', 'branch', 'items.item.gstTax', 'payments.tenderType', 'payments.tenderTypeValue']);

        return view('sales.sales-bills.receipt', [
            'salesBill' => $salesBill,
            'isPublicGuest' => true,
        ]);
    }

    /**
     * Trigger manual dispatch of WhatsApp invoice to client.
     */
    public function sendWhatsApp(Request $request, SalesBill $salesBill)
    {
        $overridePhone = $request->input('phone');
        $result = $this->whatsAppService->sendSalesBillInvoice($salesBill, $overridePhone, force: true);

        if (empty($result['direct_whatsapp_url'])) {
            $cleanPhone = $result['phone'] ?? $this->whatsAppService->sanitizePhone($overridePhone ?: ($salesBill->customer?->phone ?: $salesBill->customer?->mobile));
            if ($cleanPhone) {
                $result['direct_whatsapp_url'] = "https://api.whatsapp.com/send?phone={$cleanPhone}&text=".urlencode($this->whatsAppService->formatInvoiceMessage($salesBill));
            }
        }

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json($result, $result['success'] ? 200 : 422);
        }

        if ($result['success']) {
            return back()->with('status', $result['message']);
        }

        return back()->withErrors(['whatsapp' => $result['error']])
            ->with('direct_whatsapp_url', $result['direct_whatsapp_url'] ?? null);
    }

    public function update(Request $request, SalesBill $salesBill)
    {
        if ($salesBill->hasIrn()) {
            abort(403, "Bill #{$salesBill->bill_number} has an active Government E-Invoice IRN and cannot be edited as per GST compliance.");
        }

        $salesBill->assertEditable();

        $data = $this->validateData($request, $salesBill->id);
        $this->financialYearGuard->assertOpenForPosting($data['header']['bill_date']);
        $oldCustomerId = $salesBill->customer_id;
        $oldTotal = (float) $salesBill->total;

        // Requirement 7: Customer can NEVER be changed on edit in Sales Bill or POS
        $data['header']['customer_id'] = $salesBill->customer_id;

        DB::transaction(function () use ($data, $salesBill, $oldCustomerId, $oldTotal) {
            // Ensure bill_number is completely immutable on update
            $data['header']['bill_number'] = $salesBill->bill_number;

            $isDateReadonly = app(DynamicValidationService::class)->isFieldReadonly('sales_bills', 'bill_date');
            if ($isDateReadonly) {
                $data['header']['bill_date'] = $salesBill->bill_date
                    ? $salesBill->bill_date->copy()->setTimezone('Asia/Kolkata')->format('Y-m-d H:i:s')
                    : Carbon::now('Asia/Kolkata')->format('Y-m-d H:i:s');
            } elseif (! empty($data['header']['bill_date'])) {
                $data['header']['bill_date'] = Carbon::parse($data['header']['bill_date'], 'Asia/Kolkata')->setTimezone('Asia/Kolkata')->format('Y-m-d H:i:s');
            }

            $hasLedger = StockLedger::where(function ($q) {
                $q->where('reference_type', 'SalesBill')
                    ->orWhere('reference_type', SalesBill::class);
            })
                ->where('reference_id', $salesBill->id)
                ->whereNull('reversal_of')
                ->exists();

            if ($hasLedger) {
                $this->stockLedger->reverseByReference(SalesBill::class, $salesBill->id);
            } else {
                // Legacy/imported bill: was never in stock_ledger. Temporarily restore ItemStock
                // for the existing items so assertStockAvailable and postStock work accurately without double-deduction.
                foreach ($salesBill->items as $oldItem) {
                    ItemStock::where('item_id', $oldItem->item_id)
                        ->where('branch_id', $salesBill->branch_id)
                        ->increment('quantity', (float) $oldItem->qty);
                }
            }

            $lines = $this->computeLines($data['items'], $data['header']);
            $this->assertStockAvailable($lines, $data['header']['branch_id']);
            $totals = $this->computeTotals($lines, $data);

            $this->assertCreditPaymentAllowed((int) $data['header']['customer_id'], $data);
            $this->assertCreditLimit((int) $data['header']['customer_id'], $totals['total'], $oldCustomerId, $oldTotal);

            $salesBill->update(array_merge($data['header'], $totals));
            $salesBill->items()->delete();
            $createdItems = $salesBill->items()->createMany($lines);

            $this->postStock($createdItems, $salesBill);
            $this->persistPayments($salesBill, $data, $totals['total']);
            $this->ledgerPosting->postSalesBill($salesBill);
        });

        // Async sync to Follow-up CRM (urban.indianpetcompany.com) on edit
        try {
            \App\Jobs\SyncBillToFollowUpJob::dispatch($salesBill->id);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning("Failed to dispatch SyncBillToFollowUpJob on update for bill {$salesBill->bill_number}: " . $e->getMessage());
        }

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'id' => $salesBill->id,
                'bill_number' => $salesBill->bill_number,
                'total' => $salesBill->total,
                'customer' => $salesBill->customer,
                'message' => "Sales Bill {$salesBill->bill_number} updated successfully.",
            ]);
        }

        return redirect()->route('sales.sales-bills.index')->with('status', "Sales Bill {$salesBill->bill_number} updated successfully.");
    }

    public function destroy(SalesBill $salesBill)
    {
        // No assertEditable() guard here: destroy() already IS the cancel/reversal action.
        $oldValues = $salesBill->only(['bill_number', 'bill_date', 'customer_id', 'branch_id', 'total', 'status']);

        DB::transaction(function () use ($salesBill, $oldValues) {
            if ($salesBill->sales_delivery_note_id) {
                $sdn = SalesDeliveryNote::find($salesBill->sales_delivery_note_id);
                if ($sdn && $sdn->status === 'Invoiced') {
                    $sdn->update([
                        'status' => 'Dispatched',
                        'sales_bill_id' => null,
                    ]);
                }
            } else {
                $this->stockLedger->reverseByReference(SalesBill::class, $salesBill->id);
            }

            $this->ledgerPosting->reverse(SalesBill::class, $salesBill->id);
            $this->loyaltyService->reverseBillPoints($salesBill);
            $this->couponService->reverseForBill($salesBill);
            try {
                app(\App\Services\Consumption\ConsumptionScheduleEngine::class)->cancelForBill($salesBill);
            } catch (\Throwable $e) {
                Log::warning("Consumption cancel failed on bill delete {$salesBill->bill_number}: ".$e->getMessage());
            }
            $this->auditLogger->log('cancel', $salesBill, $oldValues, null);
            $salesBill->delete();
        });

        if (config('services.followup_sync.enabled', false) && $salesBill->customer_id) {
            try {
                \App\Jobs\SyncCustomerToFollowUpJob::dispatch($salesBill->customer_id, 'update');
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning("FollowUp sync failed on bill delete {$salesBill->bill_number}: " . $e->getMessage());
            }
        }

        return redirect()->route('sales.sales-bills.index')->with('status', 'Sales Bill deleted and journal reversed.');
    }

    public function customerLoyalty(Customer $customer)
    {
        $data = $this->loyaltyService->getCustomerLoyalty($customer);
        $channel = strtolower((string) request('channel', 'retail'));
        $branchId = request()->filled('branch_id') ? (int) request('branch_id') : null;
        $coupons = $this->couponService->getAvailableForCustomer($customer->id, $channel, $branchId)
            ->map(fn (CustomerCoupon $cc) => [
                'id' => $cc->id,
                'code' => $cc->unique_code,
                'name' => $cc->coupon?->name,
                'discount_label' => $cc->coupon?->formattedDiscount(),
                'min_bill' => (float) ($cc->coupon?->min_bill_amount ?? 0),
                'expires_at' => $cc->expires_at?->format('d M Y'),
                'allow_with_loyalty' => (bool) ($cc->coupon?->allow_with_loyalty ?? false),
            ])->values();

        $data['available_coupons'] = $coupons;

        return response()->json($data);
    }

    public function previewCoupon(Request $request)
    {
        $request->validate([
            'customer_coupon_id' => ['required', 'integer', 'exists:customer_coupons,id'],
            'customer_id' => ['required', 'integer', 'exists:customers,id'],
            'items' => ['required', 'array', 'min:1'],
            'channel' => ['nullable', 'string'],
            'redeemed_loyalty_points' => ['nullable', 'numeric'],
        ]);

        $cc = CustomerCoupon::findOrFail((int) $request->input('customer_coupon_id'));
        $calc = $this->couponService->calculateDiscount(
            $cc,
            (int) $request->input('customer_id'),
            $request->input('items', []),
            strtolower((string) $request->input('channel', 'retail')),
            (float) $request->input('redeemed_loyalty_points', 0),
            $request->filled('branch_id') ? (int) $request->input('branch_id') : null
        );

        return response()->json([
            'success' => true,
            'customer_coupon_id' => $cc->id,
            'code' => $cc->unique_code,
            'discount' => $calc['discount'],
            'eligible_subtotal' => $calc['eligible_subtotal'],
        ]);
    }

    public function previewConsumptionCycles(Request $request): JsonResponse
    {
        $customerId = $request->filled('customer_id') ? $request->integer('customer_id') : null;
        $lines = is_array($request->input('items')) ? $request->input('items') : [];

        if ($lines === []) {
            return response()->json(['success' => true, 'cycles' => []]);
        }

        $itemIds = collect($lines)->pluck('item_id')->filter()->unique()->values()->all();
        $itemsById = Item::whereIn('id', $itemIds)->get()->keyBy('id');
        $cycleService = app(\App\Services\Consumption\ConsumptionCycleService::class);

        $results = [];
        foreach ($lines as $idx => $line) {
            $itemId = (int) ($line['item_id'] ?? 0);
            $item = $itemsById[$itemId] ?? null;
            if (! $item) {
                $results[$idx] = ['applicable' => false];
                continue;
            }
            $qty = max(1, (float) ($line['qty'] ?? 1));
            $override = ! empty($line['override_cycle_days']) ? (int) $line['override_cycle_days'] : null;
            $results[$idx] = $cycleService->resolveCycle($item, $customerId, $qty, $override);
        }

        return response()->json([
            'success' => true,
            'cycles' => $results,
        ]);
    }

    public function customerInvoices(Request $request, $customer)
    {
        if (! ($customer instanceof Customer)) {
            $customer = Customer::findOrFail($customer);
        }

        $branchId = $this->resolveActiveBranchId($request, allowAll: true);

        $billsQuery = SalesBill::where('customer_id', $customer->id);

        if ($branchId && $branchId !== 'all') {
            $billsQuery->where('branch_id', (int) $branchId);
        }

        $bills = $billsQuery
            ->withCount('items')
            ->orderBy('bill_date', 'desc')
            ->orderBy('id', 'desc')
            ->limit(100)
            ->get(['id', 'bill_number', 'bill_date', 'created_at', 'total', 'invoice_type', 'status'])
            ->map(function ($bill) {
                $formattedDate = '';
                if ($bill->bill_date) {
                    $month = $bill->bill_date->format('M');
                    if ($month === 'Sep') {
                        $month = 'Sept';
                    }
                    $hasTime = $bill->bill_date->format('H:i:s') !== '00:00:00';
                    $timeStr = $hasTime ? $bill->bill_date->format('h:i a') : ($bill->created_at ? $bill->created_at->format('h:i a') : $bill->bill_date->format('h:i a'));
                    $formattedDate = $bill->bill_date->format('d ').$month.$bill->bill_date->format(' y ').$timeStr;
                }

                return [
                    'id' => $bill->id,
                    'bill_number' => $bill->bill_number,
                    'bill_date' => $formattedDate ?: ($bill->bill_date ? $bill->bill_date->format('d M y h:i a') : ''),
                    'raw_date' => $bill->bill_date ? $bill->bill_date->format('Y-m-d H:i:s') : '',
                    'items' => $bill->items_count ?? 1,
                    'total' => number_format((float) $bill->total, 2),
                    'raw_total' => (float) $bill->total,
                    'invoice_type' => $bill->invoice_type,
                    'status' => $bill->status,
                    'view_url' => route('sales.sales-bills.show', $bill),
                    'edit_url' => route('sales.sales-bills.edit', $bill),
                    'print_url' => route('sales.sales-bills.receipt', $bill),
                ];
            });

        $customer->load(['pets.petType', 'pets.breed', 'addresses.area', 'area']);
        $pets = $customer->pets->map(function ($p) {
            $breedName = $p->breed?->name ?? '';
            $typeName = $p->petType?->name ?? '';
            $disp = $p->name
                ? ($breedName ? "{$p->name} ({$breedName})" : ($typeName ? "{$p->name} ({$typeName})" : $p->name))
                : ($breedName ?: ($typeName ?: 'Pet'));

            return [
                'id' => $p->id,
                'name' => $p->name,
                'type' => $typeName,
                'breed' => $breedName,
                'display' => $disp,
            ];
        });

        // Fetch Customer Ledger balance from Indian Pet Company (Read-only view)
        $outstanding = [
            'amount' => 0.0,
            'formatted' => '₹ 0.00',
            'net_balance' => 0.0,
            'is_pending' => false,
            'status' => 'cleared',
            'ledger_url' => null,
        ];

        $remoteCustCat = null;
        $remoteShopCat = null;
        $remoteDaysSince = null;
        $rawPhone = $customer->mobile ?: $customer->phone;
        if (! empty($rawPhone)) {
            $digits = preg_replace('/\D+/', '', (string) $rawPhone);
            $phone10 = strlen($digits) >= 10 ? substr($digits, -10) : $digits;

            if (filled($phone10) && config('services.followup_sync.enabled', true)) {
                try {
                    $baseIpcUrl = config('services.followup_sync.url');
                    $token      = config('services.followup_sync.token');

                    if (filled($baseIpcUrl) && filled($token)) {
                        $ledgerApiUrl = str_replace('/bill', '/customer-ledger', $baseIpcUrl);
                        $res = \Illuminate\Support\Facades\Http::withToken($token)
                            ->timeout(2)
                            ->get($ledgerApiUrl, ['phone' => $phone10]);

                        if ($res->successful()) {
                            $ledgerData = $res->json();
                            $remoteCustCat = $ledgerData['customer_category'] ?? null;
                            $remoteShopCat = $ledgerData['shopping_category'] ?? null;
                            $remoteDaysSince = isset($ledgerData['shopping_days_since']) ? (int) $ledgerData['shopping_days_since'] : null;
                            $net = (float) ($ledgerData['net_balance'] ?? 0);
                            $pending = (float) ($ledgerData['pending_amount'] ?? max(0, $net));
                            $status = $ledgerData['status'] ?? ($net > 0.01 ? 'pending' : ($net < -0.01 ? 'advance' : 'cleared'));
                            $formatted = $ledgerData['formatted_pending'] ?? ('₹ ' . number_format(abs($net), 2));

                            $outstanding = [
                                'amount' => $pending,
                                'net_balance' => $net,
                                'formatted' => $formatted,
                                'is_pending' => ($status === 'pending'),
                                'status' => $status,
                                'ledger_url' => $ledgerData['ledger_url'] ?? null,
                            ];
                        }
                    }
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::warning("customerInvoices: Failed to fetch IPC ledger for customer #{$customer->id}: " . $e->getMessage());
                }
            }
        }

        $shopSvc = app(\App\Services\Coupons\ShoppingCategoryService::class);
        $sBadge = $shopSvc->getCustomerShoppingBadges(collect([$customer]))[$customer->id] ?? [];
        $finalShopCat = $sBadge['shopping_category'] ?? null;
        $finalDays = $sBadge['days_since'] ?? null;
        if ($remoteShopCat && ($finalDays === null || ($remoteDaysSince !== null && $remoteDaysSince < $finalDays))) {
            $finalShopCat = $remoteShopCat;
            $finalDays = $remoteDaysSince;
        }
        $bands = $shopSvc->getBands();
        $finalShopColor = ($finalShopCat && isset($bands[$finalShopCat]['color'])) ? $bands[$finalShopCat]['color'] : ($sBadge['shopping_category_color'] ?? 'badge-secondary');

        return response()->json([
            'customer_id' => $customer->id,
            'customer_name' => $customer->name,
            'customer_mobile' => $customer->mobile ?? '',
            'customer_type' => $customer->customer_type ?? 'RETAIL INVOICE',
            'sales_type' => $customer->sales_type ?? 'Local',
            'customer_category' => $remoteCustCat ?: ($customer->category?->name ?? null),
            'shopping_category' => $finalShopCat,
            'shopping_category_color' => $finalShopColor,
            'shopping_days_since' => $finalDays,
            'payment_mode' => $customer->payment_mode ?? 'Cash Only',
            'is_credit_allowed' => $customer->isCreditAllowed(),
            'outstanding' => $outstanding,
            'outstanding_amount' => $outstanding['amount'],
            'outstanding_formatted' => $outstanding['formatted'],
            'unpaid_bills_count' => 0,
            'is_pending' => $outstanding['is_pending'],
            'ledger_status' => $outstanding['status'],
            'ledger_url' => $outstanding['ledger_url'],
            'outstanding' => $outstanding,
            'customer_edit_url' => url("master/customers/{$customer->id}/edit"),
            'pets' => $pets,
            'pets_summary' => $pets->pluck('display')->filter()->implode(', '),
            'addresses' => $customer->addresses->map(fn($a) => [
                'id' => $a->id,
                'type' => $a->address_type ?: 'Home',
                'line' => $a->address_line ?? '',
                'area' => $a->area_name ?: ($a->area?->name ?? ''),
                'city' => $a->city ?: 'Ahmedabad',
                'state' => $a->state ?: 'Gujarat',
                'postal_code' => $a->postal_code ?? '',
                'is_primary' => (bool) $a->is_primary,
                'formatted' => $a->formatted_address,
                'google_map_link' => $a->google_map_link ?: ($customer->google_map_link ?? ''),
            ]),
            'address1' => $customer->address1 ?? '',
            'google_map_link' => $customer->google_map_link ?? '',
            'postal_code' => $customer->postal_code ?? '',
            'city' => $customer->city ?? '',
            'state' => $customer->state ?? '',
            'total_invoices' => count($bills),
            'invoices' => $bills,
        ]);
    }

    public function customerFavorites(int $customerId, Request $request): JsonResponse
    {
        $branchId = $request->query('branch_id') ?: (session('active_branch_id') ?: auth()->user()?->branch_id);

        $topItems = DB::table('sales_bill_items')
            ->join('sales_bills', 'sales_bill_items.sales_bill_id', '=', 'sales_bills.id')
            ->join('items', 'sales_bill_items.item_id', '=', 'items.id')
            ->leftJoin('gst_taxes', 'items.gst_tax_id', '=', 'gst_taxes.id')
            ->where('sales_bills.customer_id', $customerId)
            ->where('sales_bills.status', '!=', 'Cancelled')
            ->select([
                'items.id',
                'items.name',
                'items.item_code',
                'items.ean_upc_code',
                'items.sell_price',
                'items.mrp',
                'items.cost_price',
                'items.gst_tax_id',
                'gst_taxes.percentage as gst_percentage',
                DB::raw('SUM(sales_bill_items.qty) as total_qty'),
                DB::raw('SUM(sales_bill_items.net_amount) as total_amount'),
                DB::raw('COUNT(DISTINCT sales_bills.id) as bills_count'),
                DB::raw('MAX(sales_bills.bill_date) as last_purchased_date'),
            ])
            ->groupBy(
                'items.id',
                'items.name',
                'items.item_code',
                'items.ean_upc_code',
                'items.sell_price',
                'items.mrp',
                'items.cost_price',
                'items.gst_tax_id',
                'gst_taxes.percentage'
            )
            ->orderByDesc('bills_count')
            ->orderByDesc('total_qty')
            ->limit(30)
            ->get();

        $formatted = $topItems->map(function ($item) use ($branchId) {
            $stock = 0.0;
            if ($branchId) {
                $stock = (float) (DB::table('item_stocks')
                    ->where('item_id', $item->id)
                    ->where('branch_id', $branchId)
                    ->value('quantity') ?? 0);
            }

            return [
                'id' => $item->id,
                'name' => $item->name,
                'item_code' => $item->item_code,
                'ean_upc_code' => $item->ean_upc_code,
                'sell_price' => (float) $item->sell_price,
                'mrp' => (float) $item->mrp,
                'cost_price' => (float) $item->cost_price,
                'gst_tax_id' => $item->gst_tax_id,
                'gst_percentage' => (float) ($item->gst_percentage ?? 0),
                'total_qty' => (float) $item->total_qty,
                'total_amount' => (float) ($item->total_amount ?? 0),
                'bills_count' => (int) $item->bills_count,
                'last_purchased_date' => $item->last_purchased_date ? date('d M Y', strtotime($item->last_purchased_date)) : '',
                'stock' => $stock,
            ];
        });

        return response()->json([
            'success' => true,
            'items' => $formatted,
        ]);
    }

    /**
     * Posts the SALE movement for each line and snapshots the cost the ledger actually
     * released (the item's moving-average cost at this moment) as cost_at_sale — this is
     * what makes gross-profit reporting immune to later purchases changing the average.
     */
    private function postStock($createdItems, SalesBill $salesBill): void
    {
        foreach ($createdItems as $itemLine) {
            $ledgerRow = $this->stockLedger->post(
                itemId: $itemLine->item_id,
                branchId: $salesBill->branch_id,
                movementType: 'SALE',
                qtyDelta: -1 * (float) $itemLine->qty,
                unitCost: null,
                referenceType: SalesBill::class,
                referenceId: $salesBill->id,
                documentDate: $salesBill->bill_date->toDateString(),
                expDate: $itemLine->exp_date?->toDateString(),
                batchNo: $itemLine->batch_no ?? null,
                mrp: (float) ($itemLine->mrp ?? 0),
            );

            $itemLine->update(['cost_at_sale' => $ledgerRow->unit_cost]);
        }
    }

    /**
     * Purely additive: a request with no "payments" key behaves exactly as it always
     * has — payment_type stays a free string, no till linkage, no sales_bill_payments
     * rows, LedgerPostingService keeps debiting the customer ledger as before. Only a
     * request that opts in by sending "payments" gets the new split-tender behavior.
     */
    private function persistPayments(SalesBill $salesBill, array $data, float $total): void
    {
        $payments = $data['payments'] ?? [];

        if (empty($payments)) {
            return;
        }

        $sum = round(collect($payments)->sum('amount'), 2);
        $diff = round($total - $sum, 2);
        if (abs($diff) <= 0.05 && $diff != 0 && count($payments) > 0) {
            $payments[0]['amount'] = round((float) $payments[0]['amount'] + $diff, 2);
            $sum = round(collect($payments)->sum('amount'), 2);
        }

        if (abs($sum - round($total, 2)) > 0.01) {
            throw ValidationException::withMessages([
                'payments' => "Payment total ({$sum}) does not match the bill total ({$total}).",
            ]);
        }

        $salesBill->payments()->delete();
        $salesBill->payments()->createMany(collect($payments)->map(fn ($p) => [
            'tender_type_id' => $p['tender_type_id'],
            'tender_type_value_id' => $p['tender_type_value_id'] ?? null,
            'amount' => $p['amount'],
        ])->all());

        // Sync header payment_type with actual tender payments (e.g. UPI, Card, Cash, Split)
        if (count($payments) === 1) {
            $tt = TenderType::find($payments[0]['tender_type_id']);
            if ($tt) {
                $salesBill->update(['payment_type' => $tt->name]);
            }
        } elseif (count($payments) > 1) {
            $salesBill->update(['payment_type' => 'Split']);
        }
    }

    /**
     * Prevents saving a bill with Credit tender/payment if customer has "No Credit" or "Cash Only" payment mode.
     */
    private function assertCreditPaymentAllowed(int $customerId, array $data): void
    {
        $isCredit = false;

        $paymentType = $data['header']['payment_type'] ?? '';
        if (strcasecmp((string) $paymentType, 'Credit') === 0) {
            $isCredit = true;
        }

        if (! empty($data['payments'])) {
            foreach ($data['payments'] as $p) {
                if ((float) ($p['amount'] ?? 0) > 0) {
                    $tt = TenderType::find($p['tender_type_id'] ?? 0);
                    if ($tt && (strcasecmp((string) $tt->name, 'Credit') === 0 || strcasecmp((string) $tt->type, 'Credit') === 0)) {
                        $isCredit = true;
                        break;
                    }
                }
            }
        }

        if ($isCredit) {
            $customer = Customer::find($customerId);
            if ($customer && ! $customer->isCreditAllowed()) {
                $mode = $customer->payment_mode ?: 'No Credit';
                throw ValidationException::withMessages([
                    'payment_type' => "Credit sale is not allowed for customer '{$customer->name}' (Payment Mode: {$mode}).",
                ]);
            }
        }
    }

    /**
     * Checks the credit-limit delta this save would introduce, not the raw new total —
     * on an edit, the old total is already reflected in the customer's live ledger
     * balance, so only the CHANGE matters. If the customer was switched, the old
     * customer's contribution is removed (a negative delta, never blocking) and the new
     * customer is checked against the full new total (their delta from zero).
     */
    private function assertCreditLimit(int $newCustomerId, float $newTotal, ?int $oldCustomerId = null, float $oldTotal = 0.0): void
    {
        if ($oldCustomerId !== null && $oldCustomerId === $newCustomerId) {
            $this->creditLimitGuard->assertWithinLimit(Customer::findOrFail($newCustomerId), $newTotal - $oldTotal);

            return;
        }

        if ($oldCustomerId !== null) {
            $this->creditLimitGuard->assertWithinLimit(Customer::findOrFail($oldCustomerId), -$oldTotal);
        }

        $this->creditLimitGuard->assertWithinLimit(Customer::findOrFail($newCustomerId), $newTotal);
    }

    private function assertStockAvailable(array $lines, int $branchId): void
    {
        // Group by item_id and sum total requested qty per item
        // This prevents the same item appearing in multiple rows with combined qty > stock
        $totalQtyByItem = [];
        foreach ($lines as $line) {
            $itemId = $line['item_id'];
            $totalQtyByItem[$itemId] = ($totalQtyByItem[$itemId] ?? 0) + (float) $line['qty'];
        }

        foreach ($totalQtyByItem as $itemId => $totalRequested) {
            $item = Item::find($itemId);
            if (! $item || $item->allow_negative_stock || $item->isService()) {
                continue;
            }

            $available = (float) (ItemStock::where('item_id', $itemId)
                ->where('branch_id', $branchId)
                ->lockForUpdate()
                ->value('quantity') ?? 0);

            if (round($totalRequested, 4) > round($available, 4)) {
                $availDisp = ($available == (int) $available) ? (int) $available : $available;
                throw ValidationException::withMessages([
                    'items' => "Insufficient stock. Only {$availDisp} units are available.",
                ]);
            }
        }
    }

    /**
     * Re-check latest stock from backend/database right before checkout/payment in POS terminal.
     */
    public function verifyStock(Request $request)
    {
        $branchId = (int) $this->resolveActiveBranchId($request);
        $items = $request->input('items', []);
        $editId = (int) ($request->input('edit_id') ?: $request->input('sales_bill_id') ?: 0);
        $existingQuantities = [];
        if ($editId > 0) {
            $editingBill = SalesBill::with('items')->find($editId);
            if ($editingBill && (int) $editingBill->branch_id === $branchId) {
                foreach ($editingBill->items as $ebItem) {
                    $existingQuantities[$ebItem->item_id] = ($existingQuantities[$ebItem->item_id] ?? 0.0) + (float) $ebItem->qty;
                }
            }
        }

        $totalQtyByItem = [];
        foreach ($items as $line) {
            $itemId = (int) ($line['item_id'] ?? $line['id'] ?? 0);
            $qty = (float) ($line['qty'] ?? 0);
            if ($itemId > 0 && $qty > 0) {
                $totalQtyByItem[$itemId] = ($totalQtyByItem[$itemId] ?? 0) + $qty;
            }
        }

        foreach ($totalQtyByItem as $itemId => $totalRequested) {
            $item = Item::find($itemId);
            if (! $item || $item->allow_negative_stock || $item->isService()) {
                continue;
            }

            $available = (float) (ItemStock::where('item_id', $itemId)
                ->where('branch_id', $branchId)
                ->value('quantity') ?? 0);

            if (isset($existingQuantities[$itemId])) {
                $available += $existingQuantities[$itemId];
            }

            if (round($totalRequested, 4) > round($available, 4)) {
                $availDisp = ($available == (int) $available) ? (int) $available : $available;

                return response()->json([
                    'success' => false,
                    'item_id' => $itemId,
                    'item_name' => $item->name,
                    'available' => $available,
                    'message' => "Stock changed. Only {$availDisp} units are currently available.",
                ], 422);
            }
        }

        return response()->json(['success' => true]);
    }

    private function previewNextNumber(?int $branchId = null, ?string $paymentType = null): string
    {
        $branchId = $branchId ?: (int) $this->resolveActiveBranchId();
        $isCod = $paymentType && (strcasecmp($paymentType, 'COD') === 0 || stripos($paymentType, 'Cash on Delivery') !== false);
        $docType = ($isCod && DocumentSequence::where('document_type', 'cod_bill')->where('is_active', true)->exists())
            ? 'cod_bill'
            : 'sales_bill';

        return app(DocumentNumberingService::class)->preview(
            $docType,
            $branchId ? (int) $branchId : null
        );
    }

    private function nextNumber(?int $branchId = null, ?string $paymentType = null): string
    {
        $branchId = $branchId ?: (int) $this->resolveActiveBranchId();
        $isCod = $paymentType && (strcasecmp($paymentType, 'COD') === 0 || stripos($paymentType, 'Cash on Delivery') !== false);
        $docType = ($isCod && DocumentSequence::where('document_type', 'cod_bill')->where('is_active', true)->exists())
            ? 'cod_bill'
            : 'sales_bill';

        return app(DocumentNumberingService::class)->generate(
            $docType,
            $branchId ? (int) $branchId : null
        );
    }

    public function itemList(Request $request)
    {
        $branchId = (int) $this->resolveActiveBranchId($request);
        $search = trim((string) $request->input('search', ''));
        $expiry = trim((string) $request->input('expiry', ''));
        $code = trim((string) $request->input('code', ''));
        $showAll = $request->boolean('show_all');

        // --- Single optimised query: items LEFT JOINed with stock & earliest expiry ---
        $limit = 100;
        $where = ['i.status = 1'];
        $params = [$branchId];
        $candJoins = [];
        $candParams = [];

        $editBillId = (int) ($request->input('sales_bill_id') ?: $request->input('edit_id') ?: 0);
        $editBillItemIds = [];
        $editBillItemQtys = [];
        if ($editBillId > 0) {
            $billLines = SalesBillItem::where('sales_bill_id', $editBillId)->get(['item_id', 'qty']);
            foreach ($billLines as $bl) {
                $editBillItemIds[] = (int) $bl->item_id;
                $editBillItemQtys[(int) $bl->item_id] = ($editBillItemQtys[(int) $bl->item_id] ?? 0) + (float) $bl->qty;
            }
        }

        // By default show only products in stock (quantity > 0 or allow_negative_stock or service) unless show_all is checked
        if (! $showAll) {
            if (! empty($editBillItemIds)) {
                $idListStr = implode(',', $editBillItemIds);
                $where[] = "(COALESCE(st.quantity, 0) > 0 OR COALESCE(i.allow_negative_stock, 0) = 1 OR i.product_type IN ('Service', 'Service Component') OR i.id IN ({$idListStr}))";
            } else {
                $where[] = "(COALESCE(st.quantity, 0) > 0 OR COALESCE(i.allow_negative_stock, 0) = 1 OR i.product_type IN ('Service', 'Service Component'))";
            }
        }

        // Filter by customer purchases if customer_id is provided (Task 6 for Sales Return)
        if ($customerId = (int) $request->input('customer_id')) {
            $where[] = 'i.id IN (SELECT DISTINCT sbi.item_id FROM sales_bill_items sbi INNER JOIN sales_bills sb ON sbi.sales_bill_id = sb.id WHERE sb.customer_id = ? AND (sb.status IS NULL OR sb.status != "Cancelled"))';
            $params[] = $customerId;
        }

        $orderSql = 'i.name ASC';
        $orderParams = [];

        if ($search !== '') {
            $sWild = "%{$search}%";
            $sExact = $search;
            $sPrefix = "{$search}%";

            // Multi-token fuzzy matching: e.g. "item 30 kg" matches "item b 30 kg"
            // Also handles unit combos: e.g. "30kg" matches both "30kg" and "30 kg"
            $tokens = array_values(array_filter(preg_split('/\s+/', $search), fn ($t) => $t !== ''));
            $tokenConds = [];
            $tokenParams = [];

            foreach ($tokens as $token) {
                if (preg_match('/^(\d+(?:\.\d+)?)([a-zA-Z]+)$/', $token, $m)) {
                    $num = $m[1];
                    $unit = $m[2];
                    $tokenConds[] = '(name LIKE ? OR (name LIKE ? AND name LIKE ?))';
                    $tokenParams[] = "%{$token}%";
                    $tokenParams[] = "%{$num}%";
                    $tokenParams[] = "%{$unit}%";
                } else {
                    $tokenConds[] = 'name LIKE ?';
                    $tokenParams[] = "%{$token}%";
                }
            }

            $nameWhereSql = $tokenConds ? implode(' AND ', $tokenConds) : 'name LIKE ?';
            if (! $tokenConds) {
                $tokenParams[] = $sWild;
            }

            // Barcode (ean_upc_code) only matches exact or prefix — never substring in middle of 13-digit barcode!
            // Item code matches exact or prefix
            // Item name matches multi-token or contiguous phrase
            // Part number and car compatibility match exact or substring (Automobile Workshop support)
            $candJoins[] = "INNER JOIN (
                SELECT id FROM items WHERE ({$nameWhereSql})
                UNION SELECT id FROM items WHERE item_code = ?
                UNION SELECT id FROM items WHERE item_code LIKE ?
                UNION SELECT id FROM items WHERE ean_upc_code = ?
                UNION SELECT id FROM items WHERE ean_upc_code LIKE ?
                UNION SELECT id FROM items WHERE part_number = ?
                UNION SELECT id FROM items WHERE part_number LIKE ?
                UNION SELECT id FROM items WHERE car_compatibility LIKE ?
            ) cs ON cs.id = i.id";
            $candParams = array_merge($candParams, $tokenParams, [$sExact, $sPrefix, $sExact, $sPrefix, $sExact, $sPrefix, $sWild]);

            // Rank exact code / barcode / part_number match first, then prefix, then exact name, then prefix, then phrase, then car_compatibility, then multi-token
            $orderSql = '
                CASE
                    WHEN i.item_code = ? THEN 1
                    WHEN i.ean_upc_code = ? THEN 2
                    WHEN i.part_number = ? THEN 3
                    WHEN i.item_code LIKE ? THEN 4
                    WHEN i.ean_upc_code LIKE ? THEN 5
                    WHEN i.part_number LIKE ? THEN 6
                    WHEN i.name = ? THEN 7
                    WHEN i.name LIKE ? THEN 8
                    WHEN i.car_compatibility LIKE ? THEN 9
                    WHEN i.name LIKE ? THEN 10
                    ELSE 11
                END ASC,
                i.name ASC
            ';
            $orderParams = [$sExact, $sExact, $sExact, $sPrefix, $sPrefix, $sPrefix, $sExact, $sPrefix, $sWild, $sWild];
        }

        if ($code !== '') {
            $cExact = $code;
            $cPrefix = "{$code}%";
            $candJoins[] = 'INNER JOIN (SELECT id FROM items WHERE item_code = ? UNION SELECT id FROM items WHERE item_code LIKE ? UNION SELECT id FROM items WHERE ean_upc_code = ? UNION SELECT id FROM items WHERE ean_upc_code LIKE ?) cc ON cc.id = i.id';
            $candParams = array_merge($candParams, [$cExact, $cPrefix, $cExact, $cPrefix]);

            if ($search === '') {
                $orderSql = '
                    CASE
                        WHEN i.item_code = ? THEN 1
                        WHEN i.ean_upc_code = ? THEN 2
                        WHEN i.item_code LIKE ? THEN 3
                        WHEN i.ean_upc_code LIKE ? THEN 4
                        ELSE 5
                    END ASC,
                    i.name ASC
                ';
                $orderParams = [$cExact, $cExact, $cPrefix, $cPrefix];
            }
        }

        $whereClause = $where ? 'WHERE '.implode(' AND ', $where) : '';
        $candJoinSql = implode(' ', $candJoins);
        // SQL text order is: stock join (branch), candidate joins, WHERE params
        $params = array_merge([$branchId], $candParams, array_slice($params, 1));

        $isSqlite = DB::connection()->getDriverName() === 'sqlite';
        $sellPriceSub = $isSqlite
            ? 'MIN(pi2.sell_price) AS sell_price'
            : "SUBSTRING_INDEX(GROUP_CONCAT(pi2.sell_price ORDER BY pi2.exp_date ASC SEPARATOR ','), ',', 1) AS sell_price";
        $mrpSub = $isSqlite
            ? 'MIN(pi2.mrp) AS mrp'
            : "SUBSTRING_INDEX(GROUP_CONCAT(pi2.mrp ORDER BY pi2.exp_date ASC SEPARATOR ','), ',', 1) AS mrp";

        $sql = "
            SELECT
                i.id,
                i.name,
                COALESCE(i.product_type, 'Standard') AS product_type,
                COALESCE(i.allow_negative_stock, 0) AS allow_negative_stock,
                i.consumption_category,
                i.default_cycle_days,
                COALESCE(i.multiply_cycle_by_qty, 1) AS multiply_cycle_by_qty,
                COALESCE(i.item_code, '')  AS item_code,
                COALESCE(i.ean_upc_code, '') AS ean_upc_code,
                COALESCE(i.part_number, '') AS part_number,
                COALESCE(i.car_compatibility, '') AS car_compatibility,
                COALESCE(i.warranty_months, 0) AS warranty_months,
                COALESCE(st.quantity, 0)   AS qty,
                COALESCE(NULLIF(st.sell_price, 0), NULLIF(i.sell_price, 0), 0) AS sell_price,
                COALESCE(NULLIF(st.mrp, 0), NULLIF(i.mrp, 0), 0)        AS mrp,
                NULL                       AS exp_date,
                COALESCE(gt.percentage, 0) AS gst_percent
            FROM items i
            LEFT JOIN item_stocks st
                   ON st.item_id = i.id AND st.branch_id = ?
            {$candJoinSql}
            LEFT JOIN gst_taxes gt ON gt.id = i.gst_tax_id
            {$whereClause}
            ORDER BY {$orderSql}
            LIMIT {$limit}
        ";

        $finalParams = array_merge($params, $orderParams);
        $rows = DB::select($sql, $finalParams);

        if (! empty($editBillItemQtys)) {
            foreach ($rows as $r) {
                if (isset($editBillItemQtys[$r->id])) {
                    $r->qty = (float) $r->qty + $editBillItemQtys[$r->id];
                }
            }
        }

        // Branch-specific expiry/price, looked up ONLY for the (<=100) rows returned. It used to be a derived
        // table aggregating every purchase_invoice_items row before the join (cost grew with purchase history).
        if (! empty($rows)) {
            $ids = array_map(fn ($r) => $r->id, $rows);
            $batchService = app(BatchStockService::class);
            $todayDateStr = Carbon::today()->format('Y-m-d');
            $ei = [];

            // 1. Resolve active batches via BatchStockService first for accurate stock-backed expiry & prices.
            // This ensures expiry is based on actual remaining stock (remaining_qty > 0) and unexpired batches,
            // avoiding false "EXPIRED" flags caused by depleted 0-stock historical purchase batches.
            foreach ($ids as $mId) {
                $itemBatches = $batchService->getItemBatches($mId, $branchId);
                if ($itemBatches->isNotEmpty()) {
                    $posBatches = $itemBatches->filter(fn ($b) => (float) ($b['remaining_qty'] ?? 0) > 0);
                    // Prioritize unexpired batch with positive stock; fallback to positive batch, then unexpired batch, then first batch
                    $unexpiredBatches = $posBatches->filter(fn ($b) => empty($b['exp_date']) || $b['exp_date'] >= $todayDateStr)->sortBy(fn ($b) => empty($b['exp_date']) ? '9999-12-31' : (string) $b['exp_date']);
                    $activeBatch = $unexpiredBatches->first() ?: ($posBatches->first() ?: $itemBatches->filter(fn ($b) => empty($b['exp_date']) || $b['exp_date'] >= $todayDateStr)->first() ?: $itemBatches->first());
                    if ($activeBatch) {
                        $ei[$mId] = (object) [
                            'item_id' => $mId,
                            'exp_date' => $activeBatch['exp_date'] ?? null,
                            'sell_price' => (float) ($activeBatch['sell_price'] ?? 0),
                            'mrp' => (float) ($activeBatch['mrp'] ?? 0),
                        ];
                    }
                }
            }

            // 2. For any item without resolved batches, fall back to purchase invoices (prioritizing unexpired)
            $missingBranchExpIds = array_values(array_filter($ids, fn ($id) => ! isset($ei[$id])));
            if (! empty($missingBranchExpIds)) {
                $ph0 = implode(',', array_fill(0, count($missingBranchExpIds), '?'));
                $eiSql = "
                    SELECT pi2.item_id,
                           COALESCE(
                               MIN(CASE WHEN pi2.exp_date >= '{$todayDateStr}' THEN pi2.exp_date ELSE NULL END),
                               MIN(pi2.exp_date)
                           ) AS exp_date,
                           {$sellPriceSub},
                           {$mrpSub}
                    FROM purchase_invoice_items pi2
                    INNER JOIN purchase_invoices pih ON pih.id = pi2.purchase_invoice_id AND pih.branch_id = ?
                    WHERE pi2.item_id IN ({$ph0})
                      AND pi2.exp_date IS NOT NULL
                      AND CAST(pi2.exp_date AS CHAR) NOT IN ('', '0000-00-00')
                    GROUP BY pi2.item_id
                ";
                foreach (DB::select($eiSql, array_merge([$branchId], $missingBranchExpIds)) as $e) {
                    $ei[$e->item_id] = $e;
                }
            }

            // 3. Also check inward stock transfers for this branch if still missing expiry
            $missingBranchTransferIds = array_values(array_filter($ids, fn ($id) => ! isset($ei[$id])));
            if (! empty($missingBranchTransferIds)) {
                $phTransfer = implode(',', array_fill(0, count($missingBranchTransferIds), '?'));
                $stiSql = "
                    SELECT sti.item_id,
                           COALESCE(
                               MIN(CASE WHEN sti.exp_date >= '{$todayDateStr}' THEN sti.exp_date ELSE NULL END),
                               MIN(sti.exp_date)
                           ) AS exp_date,
                           COALESCE(NULLIF(MIN(sti.sell_price), 0), MIN(sti.mrp)) AS sell_price,
                           MIN(sti.mrp) AS mrp
                    FROM stock_transfer_items sti
                    INNER JOIN stock_transfers sth ON sth.id = sti.stock_transfer_id AND sth.to_branch_id = ? AND sth.status = 'Received'
                    WHERE sti.item_id IN ({$phTransfer})
                      AND sti.exp_date IS NOT NULL
                      AND CAST(sti.exp_date AS CHAR) NOT IN ('', '0000-00-00')
                    GROUP BY sti.item_id
                ";
                foreach (DB::select($stiSql, array_merge([$branchId], $missingBranchTransferIds)) as $te) {
                    $ei[$te->item_id] = $te;
                }
            }

            foreach ($rows as $row) {
                if (isset($ei[$row->id])) {
                    $row->exp_date = $ei[$row->id]->exp_date;
                    if ((float) ($row->sell_price ?? 0) <= 0 && isset($ei[$row->id]->sell_price) && (float) ($ei[$row->id]->sell_price ?? 0) > 0) {
                        $row->sell_price = $ei[$row->id]->sell_price;
                    }
                    if ((float) ($row->mrp ?? 0) <= 0 && isset($ei[$row->id]->mrp) && (float) ($ei[$row->id]->mrp ?? 0) > 0) {
                        $row->mrp = $ei[$row->id]->mrp;
                    }
                }
                if ($row->mrp > 0 && (float) $row->sell_price > (float) $row->mrp) {
                    $row->sell_price = $row->mrp;
                }
            }
        }

        // Fallback: for rows without branch-specific expiry, try all branches (prioritizing unexpired)
        $noExpIds = collect($rows)->filter(fn ($r) => empty($r->exp_date))->pluck('id')->all();
        $expiryFallback = [];
        if (! empty($noExpIds)) {
            $todayDateStr = Carbon::today()->format('Y-m-d');
            $ph = implode(',', array_fill(0, count($noExpIds), '?'));
            $fbSql = "
                SELECT pi2.item_id,
                       COALESCE(
                           MIN(CASE WHEN pi2.exp_date >= '{$todayDateStr}' THEN pi2.exp_date ELSE NULL END),
                           MIN(pi2.exp_date)
                       ) AS exp_date,
                       {$sellPriceSub},
                       {$mrpSub}
                FROM purchase_invoice_items pi2
                WHERE pi2.item_id IN ({$ph})
                  AND pi2.exp_date IS NOT NULL
                  AND CAST(pi2.exp_date AS CHAR) NOT IN ('', '0000-00-00')
                GROUP BY pi2.item_id
            ";
            foreach (DB::select($fbSql, $noExpIds) as $fb) {
                $expiryFallback[$fb->item_id] = $fb;
            }
        }

        $otherStocksByItem = [];
        if (! empty($rows)) {
            $itemIds = array_map(fn ($r) => (int) $r->id, $rows);
            $branchStocks = DB::table('item_stocks')
                ->join('branches', 'item_stocks.branch_id', '=', 'branches.id')
                ->whereIn('item_stocks.item_id', $itemIds)
                ->where('branches.status', 1)
                ->select('item_stocks.item_id', 'item_stocks.branch_id', 'branches.name as branch_name', 'item_stocks.quantity')
                ->get();

            foreach ($branchStocks as $bs) {
                if ((int) $bs->branch_id !== (int) $branchId) {
                    $otherStocksByItem[$bs->item_id][] = [
                        'branch_id' => (int) $bs->branch_id,
                        'branch_name' => $bs->branch_name,
                        'stock' => (float) $bs->quantity,
                    ];
                }
            }
        }

        $result = [];
        foreach ($rows as $row) {
            $expRaw = $row->exp_date ?? null;

            // Use cross-branch fallback expiry if main query returned null
            if (empty($expRaw) && isset($expiryFallback[$row->id])) {
                $fb = $expiryFallback[$row->id];
                $expRaw = $fb->exp_date;
                // Never let another branch's purchase price overwrite this branch's existing price
                if ((float) ($row->sell_price ?? 0) <= 0 && (float) ($fb->sell_price ?? 0) > 0) {
                    $row->sell_price = $fb->sell_price;
                }
                if ((float) ($row->mrp ?? 0) <= 0 && (float) ($fb->mrp ?? 0) > 0) {
                    $row->mrp = $fb->mrp;
                }
            }

            // Normalise expiry date
            $exp = null;
            if (! empty($expRaw) && $expRaw !== '0000-00-00') {
                try {
                    $exp = Carbon::parse($expRaw)->format('Y-m-d');
                } catch (\Exception $e) {
                    $exp = substr((string) $expRaw, 0, 10) ?: null;
                }
            }

            // Apply expiry filter if requested
            if ($expiry !== '' && (! $exp || strpos($exp, $expiry) === false)) {
                continue;
            }

            $isService = in_array($row->product_type ?? 'Standard', ['Service', 'Service Component', 'Service Item', 'Non-Inventory'], true) || stripos($row->name ?? '', 'Pickup and Drop Service') !== false;

            $result[] = [
                'id' => (int) $row->id,
                'name' => $row->name,
                'code' => $row->item_code ?: ($row->ean_upc_code ?: ''),
                'part_number' => $row->part_number ?? '',
                'car_compatibility' => $row->car_compatibility ?? '',
                'warranty_months' => (int) ($row->warranty_months ?? 0),
                'exp_date' => $exp,
                'qty' => $isService ? 999999 : (float) $row->qty,
                'stock' => $isService ? 999999 : (float) $row->qty,
                'is_service' => $isService,
                'product_type' => $row->product_type ?? 'Standard',
                'other_stocks' => $otherStocksByItem[$row->id] ?? [],
                'sell_price' => (float) $row->sell_price,
                'mrp' => (float) $row->mrp,
                'gst_percent' => (float) $row->gst_percent,
                'allow_negative_stock' => $isService ? true : (bool) ($row->allow_negative_stock ?? false),
                'consumption_category' => $row->consumption_category ?? null,
                'default_cycle_days' => !empty($row->default_cycle_days) ? (int) $row->default_cycle_days : null,
                'multiply_cycle_by_qty' => (bool) ($row->multiply_cycle_by_qty ?? true),
            ];
        }

        return response()->json(['items' => $result]);
    }

    public function lookupItem(Request $request)
    {
        $itemId = $request->input('item_id');
        $query = trim((string) ($request->input('query') ?: $request->input('q', '')));
        $branchId = (int) $this->resolveActiveBranchId($request);

        $exactMatchOnly = $request->boolean('exact_match_only');

        $item = null;
        if (! empty($itemId)) {
            $item = Item::where('status', true)->with('gstTax:id,percentage')->find($itemId);
        }

        if (! $item && $query !== '') {
            // Check exact item_code, ean_upc_code, or part_number first (crucial for barcode / code / OEM inputs)
            $item = Item::where('status', true)
                ->where(function ($q) use ($query) {
                    $q->where('item_code', $query)
                        ->orWhere('ean_upc_code', $query)
                        ->orWhere('part_number', $query)
                        ->orWhere('alias', $query);
                })
                ->with('gstTax:id,percentage')
                ->first();

            // Check item name, part number, car compatibility only if NOT exact_match_only
            if (! $item && ! $exactMatchOnly) {
                $item = Item::where('status', true)
                    ->with('gstTax:id,percentage')
                    ->where(function ($subQ) use ($query) {
                        $subQ->where('name', 'like', "%{$query}%")
                             ->orWhere('part_number', 'like', "%{$query}%")
                             ->orWhere('car_compatibility', 'like', "%{$query}%");
                    })
                    ->first();
            }
        }

        if (! $item) {
            return response()->json(['found' => false]);
        }

        // Get total available stock in the selected branch
        $stock = (float) (ItemStock::where('item_id', $item->id)
            ->where('branch_id', $branchId)
            ->value('quantity') ?? 0);

        $salesBillId = $request->input('sales_bill_id') ?: $request->input('edit_id');
        $billBatchQtys = [];
        if ($salesBillId) {
            $alreadyInBill = (float) (SalesBillItem::where('sales_bill_id', $salesBillId)
                ->where('item_id', $item->id)
                ->sum('qty') ?? 0);
            $stock += $alreadyInBill;

            $billItems = SalesBillItem::where('sales_bill_id', $salesBillId)
                ->where('item_id', $item->id)
                ->get();
            foreach ($billItems as $bi) {
                $bRaw = trim((string) ($bi->batch_no ?? ''));
                if ($bRaw !== '') {
                    $billBatchQtys[$bRaw] = ($billBatchQtys[$bRaw] ?? 0.0) + (float) $bi->qty;
                }
            }
        }

        // 1. Fetch batch records from Purchase Invoices in this branch (and Opening Stock)
        $batchService = app(BatchStockService::class);
        $resolvedBatches = $batchService->getItemBatches($item->id, $branchId, $salesBillId ? (int) $salesBillId : null);

        $hasPositiveNamedBatches = collect($resolvedBatches)->some(fn ($b) => ! empty($b['raw_batch_no']) && (float) ($b['remaining_qty'] ?? 0) > 0);
        $hasActualBatchOrExpiry = collect($resolvedBatches)->some(fn ($b) => ! empty($b['raw_batch_no']) || ! empty($b['exp_date']));

        $batches = [];
        if ($item->batch_expiry_details !== 'Not Required' || $hasActualBatchOrExpiry || ! empty($billBatchQtys)) {
            foreach ($resolvedBatches as $b) {
                $rawBatchNo = ! empty($b['raw_batch_no']) ? trim($b['raw_batch_no']) : '';
                $displayBatchNo = ! empty($b['batch_no']) ? trim($b['batch_no']) : ($rawBatchNo ?: '');

                $isBillBatch = isset($billBatchQtys[$rawBatchNo]) || isset($billBatchQtys[$displayBatchNo]);
                unset($billBatchQtys[$rawBatchNo], $billBatchQtys[$displayBatchNo]);

                $bQty = (float) ($b['remaining_qty'] ?? 0);
                if ($hasPositiveNamedBatches && ! empty($b['raw_batch_no']) && $bQty <= 0 && ! $isBillBatch) {
                    continue; // When active named batches exist, exclude depleted named batches unless part of this bill
                }

                $batches[] = [
                    'productname' => $item->name,
                    'code' => $item->item_code ?: ($item->ean_upc_code ?: ''),
                    'batch_no' => $displayBatchNo,
                    'raw_batch_no' => $rawBatchNo,
                    'exp_date' => $b['exp_date'],
                    'in_qty' => $b['purchased_qty'],
                    'qty' => $bQty,
                    'cost_price' => $b['cost_price'],
                    'sell_price' => $b['sell_price'],
                    'mrp' => $b['mrp'],
                    'source' => $b['source'] ?? 'purchase',
                ];
            }

            // Also include any batches that were present on the bill but not in current purchases
            foreach ($billBatchQtys as $unmatchedBNo => $unmatchedQty) {
                if ($unmatchedQty > 0) {
                    $batches[] = [
                        'productname' => $item->name,
                        'code' => $item->item_code ?: ($item->ean_upc_code ?: ''),
                        'batch_no' => $unmatchedBNo,
                        'raw_batch_no' => $unmatchedBNo,
                        'exp_date' => null,
                        'in_qty' => $unmatchedQty,
                        'qty' => $unmatchedQty,
                        'cost_price' => (float) ($item->cost_price ?? 0),
                        'sell_price' => (float) ($item->sell_price ?? 0),
                        'mrp' => (float) ($item->mrp ?? 0),
                        'source' => 'bill_item',
                    ];
                }
            }
        }

        // Sort: prioritize unexpired batches first, then batches with expiry dates, then chronological by expiry date (FIFO)
        $todayStr = Carbon::today()->format('Y-m-d');
        usort($batches, function ($a, $b) use ($todayStr) {
            $aExp = $a['exp_date'] ?? '';
            $bExp = $b['exp_date'] ?? '';
            $aExpired = $aExp !== '' && $aExp < $todayStr;
            $bExpired = $bExp !== '' && $bExp < $todayStr;
            if ($aExpired !== $bExpired) {
                return $aExpired ? 1 : -1; // Unexpired comes first
            }
            if ($aExp !== '' && $bExp === '') {
                return -1;
            }
            if ($aExp === '' && $bExp !== '') {
                return 1;
            }

            return strcmp($aExp, $bExp);
        });

        $batchStockSum = 0.0;
        foreach ($batches as $b) {
            $batchStockSum += max(0, (float) ($b['qty'] ?? 0));
        }
        if (! empty($batches) && ! $salesBillId) {
            if ($batchStockSum > 0 || $stock <= 0) {
                $stock = $batchStockSum;
            }
        } elseif (! empty($batches) && $salesBillId) {
            if ($batchStockSum > 0 && $batchStockSum > $stock) {
                $stock = $batchStockSum;
            }
        }

        $branchStock = ItemStock::where('item_id', $item->id)->where('branch_id', $branchId)->first();
        $todayDateStr = Carbon::today()->format('Y-m-d');
        $posBatches = array_values(array_filter($batches, fn ($b) => (float) ($b['qty'] ?? 0) > 0));
        $unexpBatches = array_values(array_filter($posBatches, fn ($b) => empty($b['exp_date']) || $b['exp_date'] >= $todayDateStr));
        $activeBatch = ! empty($unexpBatches) ? $unexpBatches[0] : (! empty($posBatches) ? $posBatches[0] : (! empty($batches) ? $batches[0] : null));

        if ($activeBatch) {
            $defaultExp = $activeBatch['exp_date'] ?? null;
            $defaultBatchNo = $activeBatch['raw_batch_no'] ?? ($activeBatch['batch_no'] ?? null);
            $defaultCost = (float) ($activeBatch['cost_price'] ?? 0) > 0 ? (float) $activeBatch['cost_price'] : ($branchStock && (float) $branchStock->cost_price > 0 ? (float) $branchStock->cost_price : (float) ($item->cost_price ?? 0));
            $defaultMrp = (float) ($activeBatch['mrp'] ?? 0) > 0 ? (float) $activeBatch['mrp'] : ($branchStock && (float) $branchStock->mrp > 0 ? (float) $branchStock->mrp : (float) ($item->mrp ?? 0));
            $defaultSell = (float) ($activeBatch['sell_price'] ?? 0) > 0 ? (float) $activeBatch['sell_price'] : ($branchStock && (float) $branchStock->sell_price > 0 ? (float) $branchStock->sell_price : (float) ($item->sell_price ?? 0));
        } else {
            $defaultExp = null;
            $defaultBatchNo = null;
            $defaultCost = $branchStock && (float) $branchStock->cost_price > 0 ? (float) $branchStock->cost_price : (float) ($item->cost_price ?? 0);
            $defaultMrp = $branchStock && (float) $branchStock->mrp > 0 ? (float) $branchStock->mrp : (float) ($item->mrp ?? 0);
            $defaultSell = $branchStock && (float) $branchStock->sell_price > 0 ? (float) $branchStock->sell_price : (float) ($item->sell_price ?? 0);
        }

        if ($defaultMrp > 0 && $defaultSell > $defaultMrp) {
            $defaultSell = $defaultMrp;
        }

        $otherStocks = DB::table('item_stocks')
            ->join('branches', 'item_stocks.branch_id', '=', 'branches.id')
            ->where('item_stocks.item_id', $item->id)
            ->where('branches.status', 1)
            ->where('item_stocks.branch_id', '!=', $branchId)
            ->select('item_stocks.branch_id', 'branches.name as branch_name', 'item_stocks.quantity')
            ->get()
            ->map(fn ($s) => [
                'branch_id' => (int) $s->branch_id,
                'branch_name' => $s->branch_name,
                'stock' => (float) $s->quantity,
            ])
            ->values()
            ->all();

        $isService = $item->isService();
        $effectiveStock = $isService ? 999999 : $stock;

        return response()->json([
            'found' => true,
            'item' => [
                'id' => $item->id,
                'name' => $item->name,
                'item_code' => $item->item_code,
                'ean_upc_code' => $item->ean_upc_code,
                'part_number' => $item->part_number ?? '',
                'car_compatibility' => $item->car_compatibility ?? '',
                'warranty_months' => (int) ($item->warranty_months ?? 0),
                'cost_price' => (float) $defaultCost,
                'sell_price' => (float) $defaultSell,
                'mrp' => (float) $defaultMrp,
                'exp_date' => $defaultExp,
                'batch_no' => $defaultBatchNo,
                'stock' => $effectiveStock,
                'total_branch_stock' => $isService ? 999999 : ($salesBillId ? $stock : (float) (ItemStock::where('item_id', $item->id)->where('branch_id', $branchId)->value('quantity') ?? 0)),
                'is_service' => $isService,
                'product_type' => $item->product_type,
                'other_stocks' => $otherStocks,
                'gst_percent' => (float) ($item->gstTax?->percentage ?? 0),
                'batch_expiry_details' => $item->batch_expiry_details ?? 'Not Required',
                'allow_negative_stock' => $isService ? true : (bool) ($item->allow_negative_stock ?? false),
                'consumption_category' => $item->consumption_category,
                'default_cycle_days' => $item->default_cycle_days ? (int) $item->default_cycle_days : null,
                'multiply_cycle_by_qty' => (bool) ($item->multiply_cycle_by_qty ?? true),
            ],
            'other_stocks' => $otherStocks,
            'batches' => $batches,
        ]);
    }

    public function customerSearch(Request $request)
    {
        $q = trim((string) $request->input('q', ''));
        if ($q === '') {
            $customerModels = Customer::where('status', true)
                ->with(['category:id,name', 'pets.petType', 'pets.breed', 'addresses.area', 'area'])
                ->orderBy('name')
                ->limit(30)
                ->get();

            // $balances = Customer::getBatchOutstandingBalances($customerModels->pluck('id')->all());
            $balances = [];
            $shoppingBadges = app(\App\Services\Coupons\ShoppingCategoryService::class)->getCustomerShoppingBadges($customerModels);

            $customers = $customerModels->map(function ($c) use ($balances, $shoppingBadges) {
                $sBadge = $shoppingBadges[$c->id] ?? ['shopping_category' => null, 'shopping_category_color' => 'badge-secondary', 'days_since' => null];
                $bal = $balances[$c->id] ?? ['amount' => 0.0, 'formatted' => '₹ 0.00', 'unpaid_bills_count' => 0, 'is_pending' => false];
                $pets = $c->pets->map(function ($p) {
                    $breedName = $p->breed?->name ?? '';
                    $typeName = $p->petType?->name ?? '';
                    $disp = $p->name
                        ? ($breedName ? "{$p->name} ({$breedName})" : ($typeName ? "{$p->name} ({$typeName})" : $p->name))
                        : ($breedName ?: ($typeName ?: 'Pet'));

                    return [
                        'id' => $p->id,
                        'name' => $p->name,
                        'type' => $typeName,
                        'breed' => $breedName,
                        'display' => $disp,
                    ];
                });

                $mainAddrParts = array_filter([
                    $c->address1,
                    $c->area?->name,
                    $c->city ?: 'Ahmedabad',
                    $c->state ?: 'Gujarat',
                    $c->postal_code,
                ]);
                $formattedMainAddr = !empty($mainAddrParts) ? implode(', ', $mainAddrParts) : '';

                return [
                    'id' => $c->id,
                    'text' => $c->mobile ? "{$c->name} ({$c->mobile})" : $c->name,
                    'name' => $c->name,
                    'mobile' => $c->mobile ?? '',
                    'address1' => $c->address1 ?? '',
                    'google_map_link' => $c->google_map_link ?? '',
                    'city' => $c->city ?? 'Ahmedabad',
                    'state' => $c->state ?? 'Gujarat',
                    'postal_code' => $c->postal_code ?? '',
                    'area_name' => $c->area?->name ?? '',
                    'formatted_address' => $formattedMainAddr,
                    'customer_type' => $c->customer_type ?? 'RETAIL INVOICE',
                    'customer_category' => $c->category?->name ?? null,
                    'shopping_category' => $sBadge['shopping_category'],
                    'shopping_category_color' => $sBadge['shopping_category_color'],
                    'shopping_days_since' => $sBadge['days_since'],
                    'sales_type' => $c->sales_type ?? 'Local',
                    'payment_mode' => $c->payment_mode ?? 'Cash Only',
                    'is_credit_allowed' => $c->isCreditAllowed(),
                    'outstanding_amount' => $bal['amount'],
                    'outstanding_formatted' => $bal['formatted'],
                    'unpaid_bills_count' => $bal['unpaid_bills_count'],
                    'is_pending' => $bal['is_pending'],
                    'outstanding' => $bal,
                    'edit_url' => (auth()->user()?->can('customers.edit') ? url("master/customers/{$c->id}/edit") : url("sales/sales-bills/quick-customer/{$c->id}")),
                    'pets' => $pets,
                    'addresses' => $c->addresses->map(fn($a) => [
                        'id' => $a->id,
                        'type' => $a->address_type ?: 'Home',
                        'line' => $a->address_line ?? '',
                        'area' => $a->area_name ?: ($a->area?->name ?? ''),
                        'city' => $a->city ?: 'Ahmedabad',
                        'state' => $a->state ?: 'Gujarat',
                        'postal_code' => $a->postal_code ?? '',
                        'is_primary' => (bool) $a->is_primary,
                        'formatted' => $a->formatted_address,
                        'google_map_link' => $a->google_map_link ?: ($c->google_map_link ?? ''),
                    ]),
                ];
            });

            return response()->json(['results' => $customers]);
        }

        $exactHit = Customer::where('status', true)->where(fn ($e) => $e->where('mobile', $q)->orWhere('phone', $q))->exists();
        $customerModels = Customer::where('status', true)
            ->with(['category:id,name', 'pets.petType', 'pets.breed', 'addresses.area', 'area'])
            ->when($exactHit, function ($query) use ($q) {
                // Exact mobile / phone: index lookup, strictly no customer_code matching.
                $query->where(fn ($e) => $e->where('mobile', $q)->orWhere('phone', $q));
            })
            ->when(! $exactHit, function ($query) use ($q) {
                // Resolve matching ids with index-only probes (only name, mobile, phone).
                $query->whereIn('id', Customer::pickerMatchIds($q));
            })
            ->orderBy('name')
            ->limit(30)
            ->get();

        // $balances = Customer::getBatchOutstandingBalances($customerModels->pluck('id')->all());
        $balances = [];
        $shoppingBadges = app(\App\Services\Coupons\ShoppingCategoryService::class)->getCustomerShoppingBadges($customerModels);

        $customers = $customerModels->map(function ($c) use ($balances, $shoppingBadges) {
            $sBadge = $shoppingBadges[$c->id] ?? ['shopping_category' => null, 'shopping_category_color' => 'badge-secondary', 'days_since' => null];
            $bal = $balances[$c->id] ?? ['amount' => 0.0, 'formatted' => '₹ 0.00', 'unpaid_bills_count' => 0, 'is_pending' => false];
            $pets = $c->pets->map(function ($p) {
                $breedName = $p->breed?->name ?? '';
                $typeName = $p->petType?->name ?? '';
                $disp = $p->name
                    ? ($breedName ? "{$p->name} ({$breedName})" : ($typeName ? "{$p->name} ({$typeName})" : $p->name))
                    : ($breedName ?: ($typeName ?: 'Pet'));

                return [
                    'id' => $p->id,
                    'name' => $p->name,
                    'type' => $typeName,
                    'breed' => $breedName,
                    'display' => $disp,
                ];
            });

            $mainAddrParts = array_filter([
                $c->address1,
                $c->area?->name,
                $c->city ?: 'Ahmedabad',
                $c->state ?: 'Gujarat',
                $c->postal_code,
            ]);
            $formattedMainAddr = !empty($mainAddrParts) ? implode(', ', $mainAddrParts) : '';

            return [
                'id' => $c->id,
                'text' => $c->mobile ? "{$c->name} ({$c->mobile})" : $c->name,
                'name' => $c->name,
                'mobile' => $c->mobile ?? '',
                'address1' => $c->address1 ?? '',
                'google_map_link' => $c->google_map_link ?? '',
                'city' => $c->city ?? 'Ahmedabad',
                'state' => $c->state ?? 'Gujarat',
                'postal_code' => $c->postal_code ?? '',
                'area_name' => $c->area?->name ?? '',
                'formatted_address' => $formattedMainAddr,
                'customer_type' => $c->customer_type ?? 'RETAIL INVOICE',
                'customer_category' => $c->category?->name ?? null,
                'shopping_category' => $sBadge['shopping_category'],
                'shopping_category_color' => $sBadge['shopping_category_color'],
                'shopping_days_since' => $sBadge['days_since'],
                'sales_type' => $c->sales_type ?? 'Local',
                'purchase_type' => $c->sales_type ?? 'Local',
                'payment_mode' => $c->payment_mode ?? 'Cash Only',
                'is_credit_allowed' => $c->isCreditAllowed(),
                'outstanding_amount' => $bal['amount'],
                'outstanding_formatted' => $bal['formatted'],
                'unpaid_bills_count' => $bal['unpaid_bills_count'],
                'is_pending' => $bal['is_pending'],
                'outstanding' => $bal,
                'edit_url' => (auth()->user()?->can('customers.edit') ? url("master/customers/{$c->id}/edit") : url("sales/sales-bills/quick-customer/{$c->id}")),
                'pets' => $pets,
                'pets_summary' => $pets->pluck('display')->filter()->implode(', '),
                'addresses' => $c->addresses->map(fn($a) => [
                    'id' => $a->id,
                    'type' => $a->address_type ?: 'Home',
                    'line' => $a->address_line ?? '',
                    'area' => $a->area_name ?: ($a->area?->name ?? ''),
                    'city' => $a->city ?: 'Ahmedabad',
                    'state' => $a->state ?: 'Gujarat',
                    'postal_code' => $a->postal_code ?? '',
                    'is_primary' => (bool) $a->is_primary,
                    'formatted' => $a->formatted_address,
                    'google_map_link' => $a->google_map_link ?: ($c->google_map_link ?? ''),
                ]),
            ];
        });

        return response()->json(['results' => $customers]);
    }

    public function quickCustomerStore(Request $request)
    {
        $defaults = [
            'payment_mode' => 'Cash Only',
            'state' => 'Gujarat',
            'city' => 'Ahmedabad',
            'country' => 'India',
            'credit_limit' => 0,
            'credit_balance' => 0,
            'monthly_credit_balance' => 0,
            'credit_days' => 0,
            'status' => 1,
            'sms_consent' => 1,
            'gst_type' => 'Un Register',
            'customer_type' => 'RETAIL INVOICE',
            'sales_type' => 'Local',
        ];
        foreach ($defaults as $key => $val) {
            if (! $request->has($key) || $request->input($key) === null || $request->input($key) === '') {
                $request->merge([$key => $val]);
            }
        }

        return app(CustomerController::class)->store($request);
    }

    public function quickCustomerShow(Request $request, Customer $customer)
    {
        return app(CustomerController::class)->show($request, $customer);
    }

    public function quickCustomerUpdate(Request $request, Customer $customer)
    {
        $request->mergeIfMissing([
            'status' => $customer->status ?? true,
            'gst_type' => $customer->gst_type ?? 'Unregistered',
            'sms_consent' => $customer->sms_consent ?? false,
            'payment_mode' => $customer->payment_mode ?? 'Cash Only',
            'sales_type' => $customer->sales_type ?? 'Local',
            'customer_type' => $customer->customer_type ?? (CustomerType::where('status', true)->value('name') ?? 'Regular'),
            'credit_limit' => $customer->credit_limit ?? 0,
            'credit_balance' => $customer->credit_balance ?? 0,
            'monthly_credit_balance' => $customer->monthly_credit_balance ?? 0,
            'credit_days' => $customer->credit_days ?? 0,
        ]);

        return app(CustomerController::class)->update($request, $customer);
    }

    private function formOptions(?SalesBill $salesBill = null, $convertedItems = null, ?int $explicitCustomerId = null): array
    {
        // 1. Initial customers (top 20 active plus selected customer if editing or converting)
        $selectedCustId = old('customer_id', old('header.customer_id', $explicitCustomerId ?? $salesBill?->customer_id));
        $customers = Customer::where('status', true)
            ->orderBy('name')
            ->limit(20)
            ->get(['id', 'name', 'mobile', 'customer_type', 'sales_type'])
            ->mapWithKeys(fn ($c) => [$c->id => $c->mobile ? "{$c->name} ({$c->mobile})" : $c->name]);

        $selectedCustomer = null;
        if ($selectedCustId) {
            $selectedCustomer = Customer::find($selectedCustId);
            if ($selectedCustomer && ! isset($customers[$selectedCustId])) {
                $customers->put($selectedCustomer->id, $selectedCustomer->mobile ? "{$selectedCustomer->name} ({$selectedCustomer->mobile})" : $selectedCustomer->name);
            }
        }

        // 2. Only load items that are currently in the bill (edit/convert mode/validation reload), NOT all 8,597 items!
        $oldItems = old('items');
        $oldItemIds = is_array($oldItems) ? collect($oldItems)->pluck('item_id')->filter() : collect();
        $existingItemIds = collect($salesBill?->items ?? ($convertedItems ?? []))->pluck('item_id')->merge($oldItemIds)->filter()->unique();
        $items = $existingItemIds->isNotEmpty()
            ? Item::whereIn('id', $existingItemIds)->with('gstTax:id,percentage')->get([
                'id', 'name', 'item_code', 'ean_upc_code', 'cost_price', 'sell_price', 'mrp', 'gst_tax_id', 'batch_expiry_details', 'allow_negative_stock',
            ])
            : collect();

        $tenderTypes = TenderType::with(['values' => fn ($q) => $q->where('status', true)])->where('status', true)->orderBy('id')->get();
        if ($tenderTypes->isEmpty()) {
            (new TenderTypeSeeder)->run();
            $tenderTypes = TenderType::with(['values' => fn ($q) => $q->where('status', true)])->where('status', true)->orderBy('id')->get();
        }

        $customerTypes = CustomerType::where('status', true)->orderBy('name')->pluck('name', 'name');
        if ($customerTypes->isEmpty()) {
            $customerTypes = collect([
                'Retail Invoice' => 'Retail Invoice',
                'Tax Invoice' => 'Tax Invoice',
                'Exempted' => 'Exempted',
            ]);
        } else {
            $customerTypes = $customerTypes->mapWithKeys(function ($name) {
                $mapped = match (strtoupper($name)) {
                    'TAX INVOICE' => 'Tax Invoice',
                    'EXEMPTED' => 'Exempted',
                    default => 'Retail Invoice',
                };

                return [$mapped => $mapped];
            })->unique();
        }

        $activeBranchId = (int) ($salesBill?->branch_id ?: $this->resolveActiveBranchId());

        $salesTypes = SalesType::where('status', true)
            ->where('branch_id', $activeBranchId)
            ->whereNotIn('name', ['Local', 'Interstate'])
            ->orderBy('name')
            ->pluck('name', 'name');

        if ($salesTypes->isEmpty()) {
            $salesTypes = SalesType::where('status', true)
                ->whereNotIn('name', ['Local', 'Interstate'])
                ->orderBy('name')
                ->pluck('name', 'name');
        }

        if ($salesTypes->isEmpty()) {
            $salesTypes = collect([
                'Retail' => 'Retail',
                'Home' => 'Home',
            ]);
        }

        $allBranchSalesTypes = SalesType::where('status', true)
            ->whereNotIn('name', ['Local', 'Interstate'])
            ->orderBy('name')
            ->get(['id', 'name', 'code', 'branch_id']);

        $branchStaff = User::where(function ($q) use ($activeBranchId) {
            $q->where('branch_id', $activeBranchId)
                ->orWhereNull('branch_id');
        })
            ->orderByRaw('CASE WHEN branch_id = ? THEN 0 ELSE 1 END', [$activeBranchId])
            ->orderBy('name')
            ->pluck('name', 'id');

        $allBranchStaff = User::orderBy('name')->get(['id', 'name', 'branch_id']);

        return [
            'customers' => $customers,
            'selectedCustomer' => $selectedCustomer,
            'branches' => Branch::where('status', true)->orderBy('name')->pluck('name', 'id'),
            'items' => $items,
            'tenderTypes' => $tenderTypes,
            'customerTypes' => $customerTypes,
            'salesTypes' => $salesTypes,
            'allBranchSalesTypes' => $allBranchSalesTypes,
            'branchStaff' => $branchStaff,
            'allBranchStaff' => $allBranchStaff,
            'selectedStaffId' => old('user_id', $salesBill?->user_id ?? auth()->id()),
        ];
    }

    private function computeLines(array $items, array $header): array
    {
        $itemsById = Item::with('gstTax')->whereIn('id', collect($items)->pluck('item_id')->unique())->get()->keyBy('id');
        $isInterstate = ($header['purchase_type'] ?? null) === 'Interstate' || ($header['sales_type'] ?? null) === 'Interstate';

        return collect($items)->map(function ($line) use ($itemsById, $isInterstate) {
            $qty = (float) $line['qty'];
            $item = $itemsById[$line['item_id']];
            $mrp = isset($line['mrp']) && (float) $line['mrp'] > 0 ? (float) $line['mrp'] : (float) ($item->mrp ?? 0);
            $sellPrice = (float) $line['sell_price'];
            if ($mrp > 0 && $sellPrice > $mrp) {
                $sellPrice = $mrp;
            }

            $discPercent = (float) ($line['disc_percent'] ?? 0);
            $discAmount = (float) ($line['disc_amount'] ?? 0);

            $tax = $this->taxEngine->calculate(
                $qty,
                $sellPrice,
                $item,
                $discPercent,
                $discAmount,
                0.0,
                $isInterstate,
                isTaxInclusive: true
            );

            $batchNo = ! empty($line['batch_no']) ? trim($line['batch_no']) : null;
            $lineExp = $this->normalizeDate($line['exp_date'] ?? null);
            if (! $lineExp) {
                $purchaseExpQ = PurchaseInvoiceItem::where('item_id', $item->id)
                    ->whereNotNull('exp_date')
                    ->where('exp_date', '!=', '')
                    ->where('exp_date', '!=', '0000-00-00');
                if ($batchNo) {
                    $purchaseExpQ->where('batch_no', $batchNo);
                }
                $purchaseExp = $purchaseExpQ->latest('id')->value('exp_date');
                if ($purchaseExp) {
                    try {
                        $lineExp = \Illuminate\Support\Carbon::parse($purchaseExp)->toDateString();
                    } catch (\Exception $e) {
                        $lineExp = substr((string) $purchaseExp, 0, 10);
                    }
                }
            }

            return [
                'item_id' => $line['item_id'],
                'batch_no' => $batchNo,
                'exp_date' => $lineExp,
                'qty' => $qty,
                'sell_price' => $sellPrice,
                'mrp' => $mrp,
                'disc_percent' => $discPercent,
                'disc_amount' => $tax['disc_amount'],
                'gst_percent' => $tax['gst_percent'],
                'gst_tax_amount' => $tax['gst_tax_amount'],
                'cgst_amount' => $tax['cgst_amount'],
                'sgst_amount' => $tax['sgst_amount'],
                'igst_amount' => $tax['igst_amount'],
                'net_amount' => $tax['net_amount'],
            ];
        })->all();
    }

    private function computeTotals(array $lines, array $data): array
    {
        $collection = collect($lines);
        $roundOff = (float) ($data['header']['round_off'] ?? 0);
        $totalExtraCess = (float) ($data['header']['total_extra_cess'] ?? 0);
        $gstCalamityCess = (float) ($data['header']['gst_calamity_cess'] ?? 0);
        $billDiscount = max(0, (float) ($data['header']['bill_discount'] ?? 0));
        $itemDisc = $collection->sum('disc_amount');
        $totalDisc = $itemDisc + $billDiscount;
        $netAfterBillDisc = max(0, $collection->sum('net_amount') - $billDiscount);

        return [
            'item_disc_amount' => $itemDisc,
            'bill_discount' => $billDiscount,
            'disc_amount' => $totalDisc,
            'total_gst' => $collection->sum('gst_tax_amount'),
            'total_cgst' => $collection->sum('cgst_amount'),
            'total_sgst' => $collection->sum('sgst_amount'),
            'total_igst' => $collection->sum('igst_amount'),
            'total_qty' => $collection->sum('qty'),
            'total' => round($netAfterBillDisc + $roundOff + $totalExtraCess + $gstCalamityCess, 2),
            'round_off' => $roundOff,
            'total_extra_cess' => $totalExtraCess,
            'gst_calamity_cess' => $gstCalamityCess,
        ];
    }

    private function validateData(Request $request, ?int $ignoreId = null): array
    {
        // Filter out empty rows (where item_id is missing or qty <= 0) before validation
        $rawItems = $request->input('items', []);
        $filteredItems = collect($rawItems)->filter(function ($item) {
            return ! empty($item['item_id']) && (float) ($item['qty'] ?? 0) > 0;
        })->values()->all();
        $request->merge(['items' => $filteredItems]);

        // Note: Final unique bill number is atomically assigned in store() to prevent burning sequence numbers on load/validate.

        // Auto-heal invalid, missing, or stale branch_id
        $branchId = $request->input('branch_id');
        $validBranch = ! empty($branchId) && Branch::where('status', true)->where('id', $branchId)->exists();
        if (! $validBranch) {
            $user = $request->user();
            $fallbackBranchId = session('active_branch_id')
                ?? ($user?->branch_id && Branch::where('status', true)->where('id', $user->branch_id)->exists() ? $user->branch_id : null)
                ?? Branch::where('status', true)->orderBy('id')->value('id')
                ?? 1;
            $request->merge(['branch_id' => $fallbackBranchId]);
        }

        // Purchase Type strictly originates from Customer Master and cannot be changed manually
        $custId = $request->input('customer_id');
        $cust = $custId ? Customer::find($custId) : null;
        $customerPt = ($cust && in_array($cust->sales_type, ['Local', 'Interstate'])) ? $cust->sales_type : 'Local';
        $request->merge(['purchase_type' => $customerPt]);

        if ($request->filled('fulfillment') && ! $request->filled('delivery_type')) {
            $request->merge(['delivery_type' => $request->input('fulfillment')]);
        } elseif ($request->filled('delivery_type') && ! $request->filled('fulfillment')) {
            $request->merge(['fulfillment' => $request->input('delivery_type')]);
        }

        $now = now()->setTimezone('Asia/Kolkata')->addMinutes(5)->format('Y-m-d H:i:s');
        $headerRules = [
            'bill_number' => ['nullable', 'string', 'max:16'],
            'bill_date' => ['required', 'date', 'after_or_equal:2020-01-01 00:00:00', "before_or_equal:{$now}"],
            'customer_id' => ['required', 'exists:customers,id'],
            'customer_address_id' => ['nullable', 'exists:customer_addresses,id'],
            'customer_pet_id' => ['nullable', 'exists:customer_pets,id'],
            'branch_id' => ['required', 'exists:branches,id'],
            'user_id' => ['nullable', 'exists:users,id'],
            'sales_delivery_note_id' => ['nullable', 'exists:sales_delivery_notes,id'],
            'invoice_type' => ['required', 'in:Retail Invoice,Tax Invoice,Exempted'],
            'delivery_type' => ['required', 'string', 'max:255'],
            'fulfillment' => ['nullable', 'string', 'max:50'],
            'delivery_time' => ['nullable', 'date_format:H:i'],
            'sales_type' => ['required', 'string', 'max:100'],
            'purchase_type' => ['nullable', 'string', 'max:50'],
            'payment_type' => ['nullable', 'string', 'max:255'],
            'till_session_id' => ['nullable', 'exists:till_sessions,id'],
            'round_off' => ['nullable', 'numeric'],
            'bill_discount' => ['nullable', 'numeric', 'min:0'],
            'total_extra_cess' => ['nullable', 'numeric', 'min:0'],
            'gst_calamity_cess' => ['nullable', 'numeric', 'min:0'],
            'total_weight' => ['nullable', 'numeric', 'min:0'],
            'remarks' => ['nullable', 'string'],
            'message' => ['nullable', 'string'],
            'posting_key' => ['nullable', 'string', 'max:100'],
        ];

        $headerMessages = [
            'bill_date.before_or_equal' => 'Future date and time is not allowed for Bill Date.',
            'bill_date.after_or_equal' => 'Bill Date must be a valid date from year 2020 onwards.',
        ];

        $currentBill = $ignoreId ?: $request->route('sales_bill');
        $currentId = is_object($currentBill) ? $currentBill->id : (int) $currentBill;

        $dynamicService = app(DynamicValidationService::class);
        $dynamicService->applyTo('sales_bills', $headerRules, $headerMessages, $currentId);

        $header = $request->validate($headerRules, $headerMessages);

        if (! empty($header['fulfillment']) && empty($header['delivery_type'])) {
            $header['delivery_type'] = $header['fulfillment'];
        } elseif (! empty($header['delivery_type']) && empty($header['fulfillment'])) {
            $header['fulfillment'] = $header['delivery_type'];
        }

        // Purchase Type strictly originates from Customer Master and cannot be overridden manually in POS or Sales Bill
        $billCustomer = Customer::find($header['customer_id'] ?? null);
        if ($billCustomer) {
            $custPt = $billCustomer->sales_type ?: 'Local';
            $header['purchase_type'] = in_array($custPt, ['Local', 'Interstate']) ? $custPt : 'Local';
        } else {
            $header['purchase_type'] = in_array($header['purchase_type'] ?? '', ['Local', 'Interstate']) ? $header['purchase_type'] : 'Local';
        }

        $configs = $dynamicService->getConfigsForModule('sales_bills');

        if (! empty($header['bill_number']) && ($configs['bill_number']->is_unique ?? true)) {
            // On PUT/PATCH (edit), enforce strict uniqueness excluding current record
            if ($request->isMethod('put') || $request->isMethod('patch') || $ignoreId) {
                $checkBill = $ignoreId ?: $request->route('sales_bill');
                $checkId = is_object($checkBill) ? $checkBill->id : (int) $checkBill;
                $duplicateBill = SalesBill::where('bill_number', $header['bill_number'])
                    ->when($checkId, fn ($q) => $q->where('id', '!=', $checkId))
                    ->exists();

                if ($duplicateBill) {
                    $msg = ! empty($configs['bill_number']->custom_error_message)
                        ? $configs['bill_number']->custom_error_message
                        : "Bill Number '{$header['bill_number']}' already exists.";
                    throw ValidationException::withMessages([
                        'bill_number' => $msg,
                    ]);
                }
            }
            // Note: On POST (new bill creation), store() assigns the final guaranteed unique
            // number via atomic nextNumber(). If the readonly preview was loaded by multiple
            // counters simultaneously, we do not reject the cashier's sale here.
        }

        // Duplicate-submit protection is transactional idempotency (posting_key, see store()), NOT a
        // content/time heuristic: a repeat customer legitimately buys the same item twice within seconds.

        $header['bill_date'] = \Illuminate\Support\Carbon::parse($header['bill_date'])->format('Y-m-d H:i:s');
        if (empty($header['payment_type']) || strtolower(trim($header['payment_type'])) === 'none') {
            $header['payment_type'] = 'Cash';
        }

        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.item_id' => ['required', 'exists:items,id'],
            'items.*.batch_no' => ['nullable', 'string', 'max:100'],
            'items.*.exp_date' => ['nullable', 'date'],
            'items.*.qty' => ['required', 'integer', 'min:1'],
            'items.*.sell_price' => ['required', 'numeric', 'min:0'],
            'items.*.mrp' => ['nullable', 'numeric', 'min:0'],
            'items.*.disc_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'items.*.disc_amount' => ['nullable', 'numeric', 'min:0'],
            'items.*.gst_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
        ]);

        foreach ($validated['items'] as $idx => $line) {
            $qty = (float) ($line['qty'] ?? 0);
            $sellPrice = (float) ($line['sell_price'] ?? 0);
            $mrp = (float) ($line['mrp'] ?? 0);
            $discAmount = (float) ($line['disc_amount'] ?? 0);
            $gross = round($qty * $sellPrice, 2);
            if ($gross > 0 && $discAmount > $gross) {
                throw ValidationException::withMessages([
                    "items.{$idx}.disc_amount" => ['Row #'.($idx + 1).": Discount amount (₹{$discAmount}) cannot exceed item gross total (₹{$gross})."],
                ]);
            }
            if ($mrp > 0 && $sellPrice > $mrp) {
                $err = ! empty($configs['sell_price']->custom_error_message)
                    ? $configs['sell_price']->custom_error_message
                    : 'Row #'.($idx + 1).": Selling price (₹{$sellPrice}) cannot exceed MRP (₹{$mrp}).";
                throw ValidationException::withMessages([
                    "items.{$idx}.sell_price" => [$err],
                ]);
            }
        }

        $paymentsValidated = $request->validate([
            'payments' => ['nullable', 'array'],
            'payments.*.tender_type_id' => ['required_with:payments', 'exists:tender_types,id'],
            'payments.*.tender_type_value_id' => ['nullable', 'exists:tender_type_values,id'],
            'payments.*.amount' => ['required_with:payments', 'numeric', 'min:0.01'],
        ]);

        $todayStr = now()->toDateString();
        $expiredItems = [];
        foreach ($validated['items'] as $line) {
            if (! empty($line['exp_date'])) {
                try {
                    $expDate = \Illuminate\Support\Carbon::parse($line['exp_date'])->toDateString();
                    if ($expDate < $todayStr) {
                        $itemModel = Item::find($line['item_id']);
                        $itemName = $itemModel ? $itemModel->name : "Item #{$line['item_id']}";
                        $expiredItems[] = "{$itemName} (Expired: {$expDate})";
                    }
                } catch (\Exception $e) {
                    // Ignore date parsing failure here, rule 'date' will capture it
                }
            }
        }

        if (! empty($expiredItems)) {
            throw ValidationException::withMessages([
                'items' => 'Cannot sell expired products: '.implode(', ', $expiredItems).'. Selling expired items is not permitted.',
            ]);
        }

        return ['header' => $header, 'items' => $validated['items'], 'payments' => $paymentsValidated['payments'] ?? []];
    }
}
