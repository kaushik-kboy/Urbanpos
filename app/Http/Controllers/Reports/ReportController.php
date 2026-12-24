<?php

namespace App\Http\Controllers\Reports;

use App\Exports\GenericReportExport;
use App\Exports\GstPurchaseSummaryInvoiceWiseExport;
use App\Exports\GstSalesTaxwiseExport;
use App\Exports\PurchaseDetailExport;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Brand;
use App\Models\Breed;
use App\Models\Customer;
use App\Models\CustomerCategory;
use App\Models\DailySalesSummary;
use App\Models\DamageStock;
use App\Models\Item;
use App\Models\ItemCategoryValue;
use App\Models\ItemStock;
use App\Models\PetType;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseOrder;
use App\Models\SalesBill;
use App\Models\SalesBillItem;
use App\Models\SalesBillPayment;
use App\Models\SalesOrder;
use App\Models\SalesQuotation;
use App\Models\SalesReturn;
use App\Models\StockLedger;
use App\Models\StockTransfer;
use App\Models\Supplier;
use App\Models\TenderType;
use App\Models\TillSession;
use App\Models\User;
use App\Services\Reports\DynamicReportService;
use App\Services\Reports\ReportPermissionRegistry;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportController extends Controller
{
    protected function checkReportAccess(string $slug, string $action = 'view'): void
    {
        $user = auth()->user();
        if (! $user) {
            abort(401);
        }
        if (! ReportPermissionRegistry::canAccess($user, $slug, $action)) {
            abort(403, "Unauthorized access. You do not have permission to {$action} the '{$slug}' report.");
        }
    }

    public function index()
    {
        $user = auth()->user();
        if (! $user) {
            abort(401);
        }
        if (! ReportPermissionRegistry::hasAnyReportAccess($user)) {
            abort(403, 'Unauthorized access to reports center.');
        }

        return view('reports.index');
    }

    public function salesSummary(Request $request)
    {
        $this->checkReportAccess('sales-summary');
        [$from, $to, $branchId] = $this->dateAndBranchFilter($request);

        $rows = collect();

        // 1. Fetch from imported DailySalesSummary if records exist
        if (Schema::hasTable('daily_sales_summaries')) {
            $summaryRecords = DailySalesSummary::with('branch')
                ->whereBetween('summary_date', [$from, $to])
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                ->orderBy('summary_date', 'desc')
                ->orderBy('branch_id')
                ->get();

            foreach ($summaryRecords as $s) {
                $storeName = $s->store_name ?: ($s->branch?->name ?? ($s->branch_id ? "Branch #{$s->branch_id}" : 'All Branches'));
                $dateStr = Carbon::parse($s->summary_date)->format('Y-m-d');
                $rows->push((object) [
                    'store' => $storeName,
                    'bill_date' => $dateStr,
                    'branch_id' => $s->branch_id,
                    'bill_amount' => (float) $s->bill_amount,
                    'tax' => (float) $s->tax,
                    'disc_amount' => (float) $s->disc_amount,
                    'scheme_amount' => (float) $s->scheme_amount,
                    'cash' => (float) $s->cash,
                    'card' => (float) $s->card,
                    'cheque' => (float) $s->cheque,
                    'coupon' => (float) $s->coupon,
                    'wallet_amt' => (float) $s->wallet_amt,
                    'credit' => (float) $s->credit,
                    'due' => (float) $s->due,
                    'compliment' => (float) $s->compliment,
                    'approval' => (float) $s->approval,
                    'advance_adjusted' => (float) $s->advance_adjusted,
                    'rounded_off' => (float) $s->rounded_off,
                    'profit' => (float) $s->profit,
                    'item_discount' => (float) $s->item_discount,
                    'bill_discount' => (float) $s->bill_discount,
                    'freight' => (float) $s->freight,
                    'total_bills' => (int) $s->total_bills,
                    'gst_tax_amt' => (float) $s->gst_tax_amt,
                    'sgst_tax_amt' => (float) $s->sgst_tax_amt,
                    'cgst_tax_amt' => (float) $s->cgst_tax_amt,
                    'igst_tax_amt' => (float) $s->igst_tax_amt,
                    'gst_cess_amt' => (float) $s->gst_cess_amt,
                    'redeemed_point' => (float) $s->redeemed_point,
                ]);
            }
        }

        // 2. Fetch from live SalesBill for dates/branches not already in daily summaries
        $existingDateBranchKeys = $rows->map(fn ($r) => $r->bill_date.'_'.($r->branch_id ?? '0'))->all();

        $billsQuery = SalesBill::with(['branch', 'payments.tenderType', 'items.item'])
            ->where('status', '!=', 'Cancelled')
            ->where('bill_date', '>=', $from.' 00:00:00')
            ->where('bill_date', '<=', $to.' 23:59:59')
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId));

        $bills = $billsQuery->orderBy('bill_date', 'desc')->get();

        $liveGroups = $bills->groupBy(function ($b) {
            return Carbon::parse($b->bill_date)->format('Y-m-d').'_'.($b->branch_id ?? '0');
        });

        $returnsQuery = SalesReturn::with(['branch', 'items.item'])
            ->where('status', '!=', 'Cancelled')
            ->whereDate('return_date', '>=', $from)
            ->whereDate('return_date', '<=', $to)
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->get();

        $returnGroups = $returnsQuery->groupBy(function ($r) {
            return Carbon::parse($r->return_date)->format('Y-m-d').'_'.($r->branch_id ?? '0');
        });

        foreach ($liveGroups as $key => $group) {
            if (in_array($key, $existingDateBranchKeys, true)) {
                continue;
            }

            $first = $group->first();
            $dateStr = Carbon::parse($first->bill_date)->format('Y-m-d');
            $storeName = $first->branch?->name ?? 'Main Branch';

            $totalBills = $group->count();
            $billAmount = (float) $group->sum('total');
            $tax = (float) ($group->sum('total_tax') ?: $group->sum('total_gst'));
            $discAmount = (float) $group->sum('disc_amount');
            $roundOff = (float) $group->sum('round_off');
            $freight = (float) $group->sum('freight');

            $cash = 0.0;
            $card = 0.0;
            $cheque = 0.0;
            $coupon = 0.0;
            $wallet = 0.0;
            $credit = 0.0;
            $due = 0.0;
            $redeemedPoint = 0.0;
            $itemDiscount = 0.0;
            $cgst = 0.0;
            $sgst = 0.0;
            $igst = 0.0;
            $cess = 0.0;
            $profit = 0.0;

            foreach ($group as $bill) {
                $billPaid = 0.0;
                $billPayments = $bill->payments;

                if ($billPayments && $billPayments->isNotEmpty()) {
                    foreach ($billPayments as $pmt) {
                        $amt = (float) $pmt->amount;
                        $tName = strtolower($pmt->tenderType?->name ?? '');
                        $billPaid += $amt;

                        if (str_contains($tName, 'cash')) {
                            $cash += $amt;
                        } elseif (str_contains($tName, 'card')) {
                            $card += $amt;
                        } elseif (str_contains($tName, 'cheque')) {
                            $cheque += $amt;
                        } elseif (str_contains($tName, 'coupon') || str_contains($tName, 'voucher')) {
                            $coupon += $amt;
                        } elseif (str_contains($tName, 'wallet') || str_contains($tName, 'upi')) {
                            $wallet += $amt;
                        } elseif (str_contains($tName, 'credit') || str_contains($tName, 'khata')) {
                            $credit += $amt;
                        } else {
                            $cash += $amt;
                        }
                    }
                } else {
                    $pType = strtolower($bill->payment_type ?? 'cash');
                    $amt = (float) $bill->total;
                    $billPaid += $amt;
                    if (str_contains($pType, 'card')) {
                        $card += $amt;
                    } elseif (str_contains($pType, 'upi') || str_contains($pType, 'wallet')) {
                        $wallet += $amt;
                    } elseif (str_contains($pType, 'cheque')) {
                        $cheque += $amt;
                    } elseif (str_contains($pType, 'coupon')) {
                        $coupon += $amt;
                    } elseif (str_contains($pType, 'credit')) {
                        $credit += $amt;
                    } else {
                        $cash += $amt;
                    }
                }

                if ((float) $bill->total > $billPaid) {
                    $due += ((float) $bill->total - $billPaid);
                }

                if (! empty($bill->points_redeemed_amount)) {
                    $redeemedPoint += (float) $bill->points_redeemed_amount;
                }

                if ($bill->items) {
                    foreach ($bill->items as $it) {
                        $itemDiscount += (float) ($it->disc_amount ?? 0);
                        $itTax = (float) ($it->tax_amount ?? $it->gst_amount ?? 0);
                        $cgst += (float) ($it->cgst_amount ?? ($itTax / 2));
                        $sgst += (float) ($it->sgst_amount ?? ($itTax / 2));
                        $igst += (float) ($it->igst_amount ?? 0);
                        $cess += (float) ($it->cess_amount ?? 0);

                        $cost = (float) ($it->cost_price ?? $it->item?->cost_price ?? 0);
                        $qty = (float) ($it->qty ?? 1);
                        $netLine = (float) ($it->net_amount ?? (($it->sell_price ?? 0) * $qty));
                        $profit += ($netLine - ($cost * $qty));
                    }
                }
            }

            $billDiscount = max(0.0, $discAmount - $itemDiscount);

            // Subtract Sales Returns for this date & branch so Sales Summary reflects Net Sales
            if ($returnGroups->has($key)) {
                foreach ($returnGroups->get($key) as $ret) {
                    $retAmt = (float) ($ret->total ?? 0);
                    $retTax = (float) ($ret->total_gst ?? 0);
                    $billAmount -= $retAmt;
                    $tax -= $retTax;
                    $cgst -= (float) ($ret->total_cgst ?? 0);
                    $sgst -= (float) ($ret->total_sgst ?? 0);
                    $igst -= (float) ($ret->total_igst ?? 0);

                    $rMode = strtolower((string) ($ret->return_mode ?? ''));
                    if (str_contains($rMode, 'cash')) {
                        $cash -= $retAmt;
                    } elseif (str_contains($rMode, 'card')) {
                        $card -= $retAmt;
                    } elseif (str_contains($rMode, 'credit')) {
                        $credit -= $retAmt;
                    }

                    if ($ret->items && $ret->items->isNotEmpty()) {
                        foreach ($ret->items as $rit) {
                            $rCost = (float) ($rit->cost_at_sale ?? $rit->item?->cost_price ?? 0);
                            $rQty = (float) ($rit->qty ?? 1);
                            $rNet = (float) ($rit->net_amount ?? (($rit->sell_price ?? 0) * $rQty));
                            $profit -= ($rNet - ($rCost * $rQty));
                        }
                    }
                }
            }

            $rows->push((object) [
                'store' => $storeName,
                'bill_date' => $dateStr,
                'branch_id' => $first->branch_id,
                'bill_amount' => $billAmount,
                'tax' => $tax,
                'disc_amount' => $discAmount,
                'scheme_amount' => 0.0,
                'cash' => $cash,
                'card' => $card,
                'cheque' => $cheque,
                'coupon' => $coupon,
                'wallet_amt' => $wallet,
                'credit' => $credit,
                'due' => $due,
                'compliment' => 0.0,
                'approval' => 0.0,
                'advance_adjusted' => 0.0,
                'rounded_off' => $roundOff,
                'profit' => $profit,
                'item_discount' => $itemDiscount,
                'bill_discount' => $billDiscount,
                'freight' => $freight,
                'total_bills' => $totalBills,
                'gst_tax_amt' => $tax,
                'sgst_tax_amt' => $igst > 0 ? $sgst : round(max(0.0, $tax - $igst) / 2, 2),
                'cgst_tax_amt' => $igst > 0 ? $cgst : round(max(0.0, $tax - $igst) / 2, 2),
                'igst_tax_amt' => $igst,
                'gst_cess_amt' => $cess,
                'redeemed_point' => $redeemedPoint,
            ]);
        }

        $rows = $rows->sortByDesc('bill_date')->values();

        $totals = (object) [
            'bill_amount' => (float) $rows->sum('bill_amount'),
            'tax' => (float) $rows->sum('tax'),
            'disc_amount' => (float) $rows->sum('disc_amount'),
            'scheme_amount' => (float) $rows->sum('scheme_amount'),
            'cash' => (float) $rows->sum('cash'),
            'card' => (float) $rows->sum('card'),
            'cheque' => (float) $rows->sum('cheque'),
            'coupon' => (float) $rows->sum('coupon'),
            'wallet_amt' => (float) $rows->sum('wallet_amt'),
            'credit' => (float) $rows->sum('credit'),
            'due' => (float) $rows->sum('due'),
            'compliment' => (float) $rows->sum('compliment'),
            'approval' => (float) $rows->sum('approval'),
            'advance_adjusted' => (float) $rows->sum('advance_adjusted'),
            'rounded_off' => (float) $rows->sum('rounded_off'),
            'profit' => (float) $rows->sum('profit'),
            'item_discount' => (float) $rows->sum('item_discount'),
            'bill_discount' => (float) $rows->sum('bill_discount'),
            'freight' => (float) $rows->sum('freight'),
            'total_bills' => (int) $rows->sum('total_bills'),
            'gst_tax_amt' => (float) $rows->sum('gst_tax_amt'),
            'sgst_tax_amt' => (float) $rows->sum('sgst_tax_amt'),
            'cgst_tax_amt' => (float) $rows->sum('cgst_tax_amt'),
            'igst_tax_amt' => (float) $rows->sum('igst_tax_amt'),
            'gst_cess_amt' => (float) $rows->sum('gst_cess_amt'),
            'redeemed_point' => (float) $rows->sum('redeemed_point'),
        ];

        if (in_array($request->query('export'), ['excel', 'xlsx', 'csv'])) {
            return $this->exportQueryOrData(
                $rows,
                [
                    'Store' => fn ($r) => $r->store,
                    'Date' => fn ($r) => Carbon::parse($r->bill_date)->format('d-m-Y'),
                    'Bill amount' => fn ($r) => number_format((float) $r->bill_amount, 2, '.', ''),
                    'Tax' => fn ($r) => number_format((float) $r->tax, 2, '.', ''),
                    'Disc. Amount' => fn ($r) => number_format((float) $r->disc_amount, 2, '.', ''),
                    'Scheme amount' => fn ($r) => number_format((float) $r->scheme_amount, 2, '.', ''),
                    'Cash' => fn ($r) => number_format((float) $r->cash, 2, '.', ''),
                    'Card' => fn ($r) => number_format((float) $r->card, 2, '.', ''),
                    'Cheque' => fn ($r) => number_format((float) $r->cheque, 2, '.', ''),
                    'Coupon' => fn ($r) => number_format((float) $r->coupon, 2, '.', ''),
                    'Wallet Amt' => fn ($r) => number_format((float) $r->wallet_amt, 2, '.', ''),
                    'Credit' => fn ($r) => number_format((float) $r->credit, 2, '.', ''),
                    'Due' => fn ($r) => number_format((float) $r->due, 2, '.', ''),
                    'Compliment' => fn ($r) => number_format((float) $r->compliment, 2, '.', ''),
                    'Approval' => fn ($r) => number_format((float) $r->approval, 2, '.', ''),
                    'Advance adjusted' => fn ($r) => number_format((float) $r->advance_adjusted, 2, '.', ''),
                    'Rounded off' => fn ($r) => number_format((float) $r->rounded_off, 2, '.', ''),
                    'Profit' => fn ($r) => number_format((float) $r->profit, 2, '.', ''),
                    'Item discount' => fn ($r) => number_format((float) $r->item_discount, 2, '.', ''),
                    'Bill discount' => fn ($r) => number_format((float) $r->bill_discount, 2, '.', ''),
                    'Freight' => fn ($r) => number_format((float) $r->freight, 2, '.', ''),
                    'Total bills' => fn ($r) => $r->total_bills,
                    'GST TaxAmt' => fn ($r) => number_format((float) $r->gst_tax_amt, 2, '.', ''),
                    'SGST TaxAmt' => fn ($r) => number_format((float) $r->sgst_tax_amt, 2, '.', ''),
                    'CGST TaxAmt' => fn ($r) => number_format((float) $r->cgst_tax_amt, 2, '.', ''),
                    'IGST TaxAmt' => fn ($r) => number_format((float) $r->igst_tax_amt, 2, '.', ''),
                    'GST Cess Amt' => fn ($r) => number_format((float) $r->gst_cess_amt, 2, '.', ''),
                    'Redeemed Point' => fn ($r) => number_format((float) $r->redeemed_point, 2, '.', ''),
                ],
                'Daily_Sale_Store_Wise_'.$from.'_to_'.$to.'.xlsx',
                null,
                $request->query('export') === 'csv' ? 'csv' : 'excel'
            );
        }

        $branches = $this->getBranchesForUser();

        return view('reports.sales-summary', compact(
            'rows', 'totals', 'from', 'to', 'branchId', 'branches'
        ));
    }

    public function billwiseSales(Request $request)
    {
        [$from, $to, $branchId] = $this->dateAndBranchFilter($request);
        $search = $request->input('search');
        $customerId = $request->input('customer_id');
        $invoiceType = $request->input('invoice_type');

        $query = SalesBill::with(['customer', 'branch', 'items.item'])
            ->where('bill_date', '>=', $from.' 00:00:00')
            ->where('bill_date', '<=', $to.' 23:59:59')
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when($customerId, fn ($q) => $q->where('customer_id', $customerId))
            ->when($invoiceType, fn ($q) => $q->where('invoice_type', $invoiceType));

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('bill_number', 'like', "%{$search}%")
                    ->orWhereHas('customer', function ($cq) use ($search) {
                        $cq->where('name', 'like', "%{$search}%")
                            ->orWhere('mobile', 'like', "%{$search}%")
                            ->orWhere('phone', 'like', "%{$search}%");
                    });
            });
        }

        $query->orderBy('bill_date')->orderBy('id');

        // Full-dataset export is server-side and streamed; the on-page table only holds one page of bills.
        if (in_array($request->query('export'), ['excel', 'xlsx', 'csv'])) {
            return $this->exportQueryOrData($query, [
                'Bill Date' => '', 'Bill No' => '', 'Customer' => '', 'Item' => '', 'Qty' => '', 'MRP' => '', 'Net Amount' => '', 'Branch' => '',
            ], 'billwise-sales_'.$from.'_to_'.$to.'.xlsx', function ($bill) {
                return $bill->items->map(fn ($line) => [
                    $bill->bill_date ? Carbon::parse($bill->bill_date)->format('d-m-Y') : '',
                    $bill->bill_number,
                    $bill->customer?->name,
                    $line->item?->name,
                    $line->qty,
                    number_format((float) $line->mrp, 2, '.', ''),
                    number_format((float) $line->net_amount, 2, '.', ''),
                    $bill->branch?->name,
                ])->all();
            }, $request->query('export') === 'csv' ? 'csv' : 'excel');
        }

        // Paginated: bills + their lines are hydrated per page, never for the whole date range.
        $bills = $query->paginate(100)->withQueryString();

        $branches = $this->getBranchesForUser();
        $customerId = $request->input('customer_id');
        $selectedCustForFilter = $customerId ? Customer::find($customerId) : null;
        $customers = Customer::where('status', true)->orderBy('name')->limit(30)->get(['id', 'name', 'mobile'])
            ->mapWithKeys(fn ($c) => [$c->id => $c->mobile ? "{$c->name} ({$c->mobile})" : $c->name]);
        if ($selectedCustForFilter && ! isset($customers[$customerId])) {
            $customers->put($selectedCustForFilter->id, $selectedCustForFilter->mobile ? "{$selectedCustForFilter->name} ({$selectedCustForFilter->mobile})" : $selectedCustForFilter->name);
        }
        // Uses idx_sb_invoice_type (loose index scan) instead of scanning every bill.
        $invoiceTypes = SalesBill::select('invoice_type')->distinct()->whereNotNull('invoice_type')->pluck('invoice_type');

        return view('reports.billwise-sales', compact('bills', 'from', 'to', 'branchId', 'branches', 'customers', 'invoiceTypes', 'search', 'customerId', 'invoiceType'));
    }

    public function gstSalesSummary(Request $request)
    {
        [$from, $to, $branchId] = $this->dateAndBranchFilter($request);

        // Aggregated in SQL (was: every bill + line hydrated into PHP models: 10 s / 190 MB per year of data).
        // Cancelled bills are excluded - they must not appear in a GST return.
        $rows = DB::table('sales_bill_items as sbi')
            ->join('sales_bills as sb', 'sb.id', '=', 'sbi.sales_bill_id')
            ->leftJoin('items as it', 'it.id', '=', 'sbi.item_id')
            ->where('sb.bill_date', '>=', $from.' 00:00:00')
            ->where('sb.bill_date', '<=', $to.' 23:59:59')
            ->where(fn ($q) => $q->whereNull('sb.status')->orWhere('sb.status', '!=', 'Cancelled'))
            ->when($branchId, fn ($q) => $q->where('sb.branch_id', $branchId))
            ->groupByRaw('it.hsn_code, sbi.gst_percent')
            ->orderByRaw("COALESCE(NULLIF(it.hsn_code, ''), 'N/A'), sbi.gst_percent")
            ->selectRaw("COALESCE(NULLIF(it.hsn_code, ''), 'N/A') as hsn_code, sbi.gst_percent, SUM(sbi.net_amount - sbi.gst_tax_amount) as taxable_amount, SUM(sbi.gst_tax_amount) as gst_amount")
            ->get();

        if (in_array($request->query('export'), ['excel', 'xlsx', 'csv'])) {
            return $this->exportQueryOrData(
                $rows,
                [
                    'HSN Code' => 'hsn_code',
                    'GST Rate (%)' => fn ($r) => $r->gst_percent.'%',
                    'Taxable Amount' => fn ($r) => number_format((float) $r->taxable_amount, 2),
                    'GST Tax Amount' => fn ($r) => number_format((float) $r->gst_amount, 2),
                    'Total Amount' => fn ($r) => number_format((float) ($r->taxable_amount + $r->gst_amount), 2),
                ],
                'gst-sales-summary_'.$from.'_to_'.$to.'.xlsx',
                null,
                $request->query('export') === 'csv' ? 'csv' : 'excel'
            );
        }

        $branches = $this->getBranchesForUser();

        return view('reports.gst-sales-summary', compact('rows', 'from', 'to', 'branchId', 'branches'));
    }

    public function purchaseDetail(Request $request)
    {
        [$from, $to, $branchId] = $this->dateAndBranchFilter($request);
        $search = $request->input('search');
        $supplierId = $request->input('supplier_id');
        $purchaseType = $request->input('purchase_type');

        // Sargable range (same rows as whereDate(): DATE(x) >= from AND DATE(x) <= to) so idx (branch_id, invoice_date) is usable.
        $query = PurchaseInvoice::with(['supplier', 'branch', 'items.item'])
            ->where('invoice_date', '>=', $from.' 00:00:00')
            ->where('invoice_date', '<=', $to.' 23:59:59')
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when($supplierId, fn ($q) => $q->where('supplier_id', $supplierId))
            ->when($purchaseType, fn ($q) => $q->where('purchase_type', $purchaseType));

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('invoice_number', 'like', "%{$search}%")
                    ->orWhere('supplier_inv_no', 'like', "%{$search}%")
                    ->orWhereHas('supplier', fn ($sq) => $sq->where('name', 'like', "%{$search}%"));
            });
        }

        $query->orderBy('invoice_date')->orderBy('id');

        // Excel export: real .xlsx download matching exact 16 columns
        if (in_array($request->query('export'), ['excel', 'xlsx'])) {
            $filename = 'purchase-detail_'.$from.'_to_'.$to.'.xlsx';

            return (new PurchaseDetailExport($from, $to, $branchId, $supplierId, $purchaseType, $search))
                ->download($filename);
        }

        // Full-dataset export is server-side and streamed; ONE ROW PER INVOICE
        if ($request->query('export') === 'csv') {
            return $this->exportQueryToCsv($query, [
                'Invoice Date' => '', 'Invoice No' => '', 'Supplier' => '', 'GST No' => '', 'Taxable Amount' => '', 'GST %' => '', 'CGST' => '', 'SGST' => '', 'IGST' => '', 'Freight' => '', 'TCS' => '', 'Total Amount' => '', 'Branch' => '',
            ], 'purchase-detail-report.csv', function ($invoice) {
                $hasItems = $invoice->items && $invoice->items->isNotEmpty();
                $taxable = $hasItems
                    ? $invoice->items->sum(fn ($i) => (float) $i->net_amount - (float) $i->gst_tax_amount)
                    : max(0.0, (float) $invoice->total - (float) $invoice->total_gst - (float) $invoice->freight - (float) $invoice->tcs_amount - (float) $invoice->round_off);
                $taxPercents = $hasItems
                    ? $invoice->items->pluck('gst_percent')->filter(fn ($p) => ! is_null($p))->unique()->sort()->implode(', ')
                    : ($taxable > 0 && (float) $invoice->total_gst > 0 ? (string) round(((float) $invoice->total_gst / $taxable) * 100, 1) : '');
                $cgst = (float) ($invoice->total_cgst ?: ($hasItems ? $invoice->items->sum('cgst_amount') : 0));
                $sgst = (float) ($invoice->total_sgst ?: ($hasItems ? $invoice->items->sum('sgst_amount') : 0));
                $igst = (float) ($invoice->total_igst ?: ($hasItems ? $invoice->items->sum('igst_amount') : 0));

                $primaryInvNo = ! empty($invoice->supplier_inv_no) ? $invoice->supplier_inv_no : $invoice->invoice_number;

                return [[
                    $invoice->invoice_date->format('d-m-Y'),
                    $primaryInvNo,
                    $invoice->supplier?->name,
                    $invoice->supplier_gstin ?: $invoice->supplier?->gst_no,
                    number_format($taxable, 2, '.', ''),
                    $taxPercents,
                    number_format($cgst, 2, '.', ''),
                    number_format($sgst, 2, '.', ''),
                    number_format($igst, 2, '.', ''),
                    number_format((float) $invoice->freight, 2, '.', ''),
                    number_format((float) $invoice->tcs_amount, 2, '.', ''),
                    number_format((float) $invoice->total, 2, '.', ''),
                    $invoice->branch?->name,
                ]];
            });
        }

        // Paginated: invoices + their lines are hydrated per page, never for the whole date range.
        $invoices = $query->paginate(100)->withQueryString();

        $branches = $this->getBranchesForUser();
        $suppliers = Supplier::orderBy('name')->get();
        $purchaseTypes = PurchaseInvoice::select('purchase_type')->distinct()->whereNotNull('purchase_type')->pluck('purchase_type');

        return view('reports.purchase-detail', compact('invoices', 'from', 'to', 'branchId', 'branches', 'suppliers', 'purchaseTypes', 'search', 'supplierId', 'purchaseType'));
    }

    /**
     * Purchase Detail — dedicated invoice-wise real .xlsx export.
     */
    public function exportPurchaseDetail(Request $request)
    {
        [$from, $to, $branchId] = $this->dateAndBranchFilter($request);
        $search = $request->input('search');
        $supplierId = $request->input('supplier_id');
        $purchaseType = $request->input('purchase_type');

        $filename = 'purchase-detail_'.$from.'_to_'.$to.'.xlsx';

        return (new PurchaseDetailExport($from, $to, $branchId, $supplierId, $purchaseType, $search))
            ->download($filename);
    }

    public function currentStock(Request $request)
    {
        [$from, $to, $branchId] = $this->dateAndBranchFilter($request);
        $brandId = $request->input('brand_id');
        $supplierId = $request->input('supplier_id');
        $categoryValueId = $request->input('category_value_id');
        $search = $request->input('search');
        $itemCode = trim((string) $request->input('item_code'));

        $rawAsOn = trim((string) $request->input('as_on_date'));
        $asOnDate = null;
        if ($rawAsOn !== '') {
            try {
                $asOnDate = Carbon::parse($rawAsOn)->format('Y-m-d');
            } catch (\Exception $e) {
                $asOnDate = null;
            }
        }
        $isHistoricalAsOn = $asOnDate !== null && $asOnDate < now()->format('Y-m-d');

        $query = ItemStock::with(['item.brand', 'item.supplier', 'item.categoryValue', 'branch']);
        if (! $isHistoricalAsOn) {
            $query->where('quantity', '>', 0);
        }

        if ($branchId) {
            $query->where('branch_id', $branchId);
        }

        if ($search) {
            $query->whereHas('item', function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('item_code', 'like', "%{$search}%")
                    ->orWhere('ean_upc_code', 'like', "%{$search}%");
            });
        }

        if ($itemCode) {
            $query->whereHas('item', fn ($q) => $q->where('item_code', 'like', "%{$itemCode}%"));
        }

        if ($brandId) {
            $query->whereHas('item', fn ($q) => $q->where('brand_id', $brandId));
        }

        if ($supplierId) {
            $query->whereHas('item', fn ($q) => $q->where('supplier_id', $supplierId));
        }

        if ($categoryValueId) {
            $query->whereHas('item', fn ($q) => $q->where('category_value_id', $categoryValueId));
        }

        if ($isHistoricalAsOn) {
            // Read-only historical rollback via StockLedger: qty(as_on) = live_qty - SUM(qty_in - qty_out after as_on)
            $afterMap = StockLedger::whereDate('document_date', '>', $asOnDate)
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                ->groupBy('branch_id', 'item_id')
                ->selectRaw('branch_id, item_id, SUM(qty_in - qty_out) as net_after')
                ->get()
                ->keyBy(fn ($r) => $r->branch_id . '_' . $r->item_id);

            $allStocks = $query->orderBy('branch_id')->orderBy('item_stocks.id')->get();
            $filtered = collect();
            $sumQty = 0.0;
            $sumCostVal = 0.0;
            $sumSellVal = 0.0;
            $combinedStocks = [];

            foreach ($allStocks as $st) {
                $k = $st->branch_id . '_' . $st->item_id;
                $netAfter = isset($afterMap[$k]) ? (float) $afterMap[$k]->net_after : 0.0;
                $histQty = round((float) $st->quantity - $netAfter, 3);
                if ($histQty <= 0) {
                    continue;
                }
                $st->quantity = $histQty;
                $cost = (float) ($st->cost_price > 0 ? $st->cost_price : ($st->item?->cost_price ?? 0));
                $sell = (float) ($st->sell_price > 0 ? $st->sell_price : ($st->item?->sell_price ?? 0));
                $sumQty += $histQty;
                $sumCostVal += ($histQty * $cost);
                $sumSellVal += ($histQty * $sell);
                $combinedStocks[$st->item_id] = ($combinedStocks[$st->item_id] ?? 0.0) + $histQty;
                $filtered->push($st);
            }

            if (in_array($request->query('export'), ['excel', 'xlsx', 'csv'])) {
                return $this->exportCurrentStockCollection($filtered, 'current-stock-as-on-'.$asOnDate.'.xlsx', $request->query('export'));
            }

            $totals = (object) [
                'qty' => $sumQty,
                'cost_value' => $sumCostVal,
                'sell_value' => $sumSellVal,
            ];
            $page = max(1, (int) $request->input('page', 1));
            $perPage = 100;
            $rows = new \Illuminate\Pagination\LengthAwarePaginator(
                $filtered->forPage($page, $perPage)->values(),
                $filtered->count(),
                $perPage,
                $page,
                ['path' => $request->url(), 'query' => $request->query()]
            );
        } else {
            if (in_array($request->query('export'), ['excel', 'xlsx', 'csv'])) {
                return $this->exportCurrentStockCollection(
                    $query->orderBy('branch_id')->orderBy('item_stocks.id')->get(),
                    'current-stock-report_'.date('Y-m-d').'.xlsx',
                    $request->query('export')
                );
            }

            // Totals for the whole filtered set come from SQL; only one page of rows is loaded/rendered.
            $totals = (clone $query)->join('items as ti', 'ti.id', '=', 'item_stocks.item_id')
                ->selectRaw('COALESCE(SUM(item_stocks.quantity * COALESCE(NULLIF(item_stocks.cost_price,0), ti.cost_price, 0)),0) as cost_value, COALESCE(SUM(item_stocks.quantity * COALESCE(NULLIF(item_stocks.sell_price,0), ti.sell_price, 0)),0) as sell_value, COALESCE(SUM(item_stocks.quantity),0) as qty')->first();
            $rows = $query->orderBy('branch_id')->orderBy('item_stocks.id')->paginate(100)->withQueryString();

            // Calculate combined stocks across all branches per item for multi-branch view
            $combinedStocks = ItemStock::where('quantity', '>', 0)
                ->groupBy('item_id')
                ->selectRaw('item_id, SUM(quantity) as total_combined_qty')
                ->pluck('total_combined_qty', 'item_id');
        }

        $branches = $this->getBranchesForUser();
        $brands = Brand::orderBy('name')->pluck('name', 'id');
        $suppliers = Supplier::orderBy('name')->pluck('name', 'id');
        $categories = ItemCategoryValue::whereHas('category', fn ($q) => $q->where('name', 'CATEGORY'))->orderBy('name')->pluck('name', 'id');

        return view('reports.current-stock', compact('rows', 'totals', 'branchId', 'branches', 'brands', 'suppliers', 'categories', 'brandId', 'supplierId', 'categoryValueId', 'search', 'itemCode', 'from', 'to', 'combinedStocks', 'asOnDate', 'isHistoricalAsOn'));
    }

    private function exportCurrentStockCollection($collection, string $filename, ?string $exportType)
    {
        $exportRows = [];
        $sumQty = 0.0;
        $sumCostVal = 0.0;
        $sumSellVal = 0.0;

        foreach ($collection as $r) {
            $qty = (float) $r->quantity;
            $cost = (float) ($r->cost_price > 0 ? $r->cost_price : ($r->item?->cost_price ?? 0));
            $sell = (float) ($r->sell_price > 0 ? $r->sell_price : ($r->item?->sell_price ?? 0));
            $costVal = round($qty * $cost, 2);
            $sellVal = round($qty * $sell, 2);

            $sumQty += $qty;
            $sumCostVal += $costVal;
            $sumSellVal += $sellVal;

            $exportRows[] = [
                $r->item?->item_code ?? '',
                $r->item?->name ?? '',
                $r->item?->brand?->name ?? '',
                $r->item?->supplier?->name ?? '',
                $r->item?->categoryValue?->name ?? '',
                $r->branch?->name ?? '',
                $qty,
                round($cost, 2),
                $costVal,
                round($sell, 2),
                $sellVal,
            ];
        }

        $exportRows[] = [
            'Total', '', '', '', '', '',
            round($sumQty, 3),
            '',
            round($sumCostVal, 2),
            '',
            round($sumSellVal, 2),
        ];

        $cols = [
            'Item Code', 'Item Name', 'Brand', 'Supplier', 'Category', 'Branch / Location',
            'Stock Qty', 'Cost Price', 'Value on Cost (Excl. GST)', 'Selling Price', 'Selling Value',
        ];

        return $this->exportQueryOrData(
            $exportRows,
            array_combine($cols, array_keys($cols)),
            $filename,
            null,
            $exportType === 'csv' ? 'csv' : 'excel'
        );
    }

    public function salesReturnSummary(Request $request)
    {
        [$from, $to, $branchId] = $this->dateAndBranchFilter($request);
        $search = $request->input('search');
        $customerId = $request->input('customer_id');
        $returnMode = $request->input('return_mode');

        $query = SalesReturn::with(['customer', 'branch', 'salesBill'])
            ->whereDate('return_date', '>=', $from)
            ->whereDate('return_date', '<=', $to)
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when($customerId, fn ($q) => $q->where('customer_id', $customerId))
            ->when($returnMode, fn ($q) => $q->where('return_mode', $returnMode));

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('return_number', 'like', "%{$search}%")
                    ->orWhereHas('salesBill', fn ($bq) => $bq->where('bill_number', 'like', "%{$search}%"))
                    ->orWhereHas('customer', fn ($cq) => $cq->where('name', 'like', "%{$search}%"));
            });
        }

        $returns = $query->orderBy('return_date')->get();

        if (in_array($request->query('export'), ['excel', 'xlsx', 'csv'])) {
            return $this->exportQueryOrData(
                $returns,
                [
                    'Return Date' => fn ($r) => Carbon::parse($r->return_date)->format('d-m-Y'),
                    'Return No' => 'return_number',
                    'Original Bill No' => fn ($r) => $r->salesBill?->bill_number ?? '',
                    'Customer' => fn ($r) => $r->customer?->name ?? 'Walk-in',
                    'Return Mode' => 'return_mode',
                    'Total Amount' => fn ($r) => number_format((float) $r->total, 2),
                    'Branch' => fn ($r) => $r->branch?->name ?? '',
                ],
                'sales-return-summary_'.$from.'_to_'.$to.'.xlsx',
                null,
                $request->query('export') === 'csv' ? 'csv' : 'excel'
            );
        }

        $branches = $this->getBranchesForUser();
        $customerId = $request->input('customer_id');
        $selectedCustForFilter = $customerId ? Customer::find($customerId) : null;
        $customers = Customer::where('status', true)->orderBy('name')->limit(30)->get(['id', 'name', 'mobile'])
            ->mapWithKeys(fn ($c) => [$c->id => $c->mobile ? "{$c->name} ({$c->mobile})" : $c->name]);
        if ($selectedCustForFilter && ! isset($customers[$customerId])) {
            $customers->put($selectedCustForFilter->id, $selectedCustForFilter->mobile ? "{$selectedCustForFilter->name} ({$selectedCustForFilter->mobile})" : $selectedCustForFilter->name);
        }
        $returnModes = SalesReturn::select('return_mode')->distinct()->whereNotNull('return_mode')->pluck('return_mode');

        return view('reports.sales-return-summary', compact('returns', 'from', 'to', 'branchId', 'branches', 'customers', 'returnModes', 'search', 'customerId', 'returnMode'));
    }

    public function customerMaster(Request $request)
    {
        $query = Customer::with(['category', 'branch']);

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('customer_code', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%");
            });
        }

        if ($request->filled('category_id')) {
            $query->where('customer_category_id', $request->category_id);
        }

        $branchId = $request->input('branch_id');
        if ($branchId && $branchId !== 'all') {
            $query->where(function ($q) use ($branchId) {
                $q->where('branch_id', (int) $branchId)
                    ->orWhereNull('branch_id');
            });
        }

        if ($request->filled('status')) {
            $query->where('status', (bool) $request->status);
        }

        if (in_array($request->query('export'), ['excel', 'xlsx', 'csv'])) {
            return $this->exportQueryOrData(
                $query->orderBy('name'),
                [
                    'Code' => fn ($c) => $c->customer_code,
                    'Customer Name' => fn ($c) => $c->name,
                    'Mobile / Phone' => fn ($c) => $c->phone,
                    'City' => fn ($c) => $c->city,
                    'GST No' => fn ($c) => $c->gst_no,
                    'Category' => fn ($c) => $c->category?->name ?? '',
                    'Branch' => fn ($c) => $c->branch?->name ?? 'All Branches',
                    'Credit Balance' => fn ($c) => number_format((float) $c->credit_balance, 2),
                    'Status' => fn ($c) => $c->status ? 'Active' : 'Inactive',
                ],
                'customer-master-report.xlsx',
                null,
                $request->query('export') === 'csv' ? 'csv' : 'excel'
            );
        }

        $customers = $query->orderBy('name')->paginate(50)->withQueryString();
        $categories = CustomerCategory::orderBy('name')->pluck('name', 'id');
        $branches = $this->getBranchesForUser();

        return view('reports.customer-master', compact('customers', 'categories', 'branches', 'branchId'));
    }

    public function customerPetDetails(Request $request)
    {
        $query = Customer::with(['pets.petType', 'pets.breed'])
            ->whereHas('pets');

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('customer_code', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%")
                    ->orWhereHas('pets', fn ($pq) => $pq->where('name', 'like', "%{$search}%"));
            });
        }

        if ($request->filled('pet_type_id')) {
            $query->whereHas('pets', fn ($pq) => $pq->where('pet_type_id', $request->pet_type_id));
        }

        if ($request->filled('breed_id')) {
            $query->whereHas('pets', fn ($pq) => $pq->where('breed_id', $request->breed_id));
        }

        if (in_array($request->query('export'), ['excel', 'xlsx', 'csv'])) {
            return $this->exportQueryOrData(
                $query->orderBy('name'),
                [
                    'Customer Code',
                    'Customer Name',
                    'Pet Name',
                    'Pet Type',
                    'Breed',
                    'Gender',
                    'Age',
                    'Birth Date',
                ],
                'customer-pet-details-report.xlsx',
                function ($customer) {
                    $lines = [];
                    foreach ($customer->pets as $pet) {
                        $lines[] = [
                            $customer->customer_code,
                            $customer->name,
                            $pet->name,
                            $pet->petType?->name ?? '-',
                            $pet->breed?->name ?? '-',
                            $pet->gender ?: '-',
                            $pet->age ?: '-',
                            $pet->birth_date ? optional($pet->birth_date)->format('d-m-Y') : '-',
                        ];
                    }

                    return $lines;
                },
                $request->query('export') === 'csv' ? 'csv' : 'excel'
            );
        }

        $customers = $query->orderBy('name')->paginate(50)->withQueryString();
        $petTypes = PetType::orderBy('name')->pluck('name', 'id');
        $breeds = Breed::orderBy('name')->pluck('name', 'id');

        return view('reports.customer-pet-details', compact('customers', 'petTypes', 'breeds'));
    }

    /**
     * Spec §14's EOD field list (sales/returns/discounts/GST/cash/UPI/card/credit/
     * outstanding/till-variance), scoped to a branch+date range or a single till session.
     * Payment totals are grouped by TenderType.type (Cash/Card/Wallet/Credit/...) rather
     * than hard-coded "cash/UPI/card" buckets — this schema has no distinct "UPI" enum
     * value, so whatever a store actually configures (e.g. UPI under type=Wallet) shows
     * under its own real type instead of being force-fit into a bucket that doesn't
     * exist here. Bills with no sales_bill_payments rows at all (old-style, or any bill
     * that never opted into split-tender) are surfaced separately as "unattributed"
     * rather than silently guessed at.
     */
    public function eod(Request $request)
    {
        [$from, $to, $branchId] = $this->dateAndBranchFilter($request);
        $tillSessionId = $request->input('till_session_id');

        $bills = SalesBill::with('payments.tenderType')
            ->where('status', '!=', 'Cancelled')
            ->where('bill_date', '>=', $from.' 00:00:00')
            ->where('bill_date', '<=', $to.' 23:59:59')
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when($tillSessionId, fn ($q) => $q->where('till_session_id', $tillSessionId))
            ->get();

        $returns = SalesReturn::where('status', '!=', 'Cancelled')
            ->whereDate('return_date', '>=', $from)
            ->whereDate('return_date', '<=', $to)
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->get();

        $paymentTotals = $bills->flatMap->payments
            ->groupBy(fn ($payment) => $payment->tenderType->type)
            ->map(fn ($group) => $group->sum('amount'));

        $unattributedTotal = $bills->reject(fn ($bill) => $bill->payments->isNotEmpty())->sum('total');

        $tillSessions = $tillSessionId
            ? TillSession::whereKey($tillSessionId)->get()
            : TillSession::whereDate('opened_at', '>=', $from)->whereDate('opened_at', '<=', $to)
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                ->get();

        $summary = [
            'sales_count' => $bills->count(),
            'sales_total' => (float) $bills->sum('total'),
            'returns_count' => $returns->count(),
            'returns_total' => (float) $returns->sum('total'),
            'discount_total' => (float) $bills->sum('disc_amount'),
            'gst_total' => (float) $bills->sum('total_gst'),
            'payment_totals' => $paymentTotals,
            'unattributed_total' => (float) $unattributedTotal,
            'till_variance_total' => (float) $tillSessions->whereNotNull('variance')->sum('variance'),
        ];

        if (in_array($request->query('export'), ['excel', 'xlsx', 'csv'])) {
            return $this->exportQueryOrData(
                $tillSessions,
                [
                    'Session ID' => 'id',
                    'Branch' => fn ($s) => $s->branch?->name ?? 'Default',
                    'Cashier' => fn ($s) => $s->user?->name ?? 'User #'.$s->user_id,
                    'Opened At' => fn ($s) => $s->opened_at ? Carbon::parse($s->opened_at)->format('d-m-Y H:i') : '-',
                    'Closed At' => fn ($s) => $s->closed_at ? Carbon::parse($s->closed_at)->format('d-m-Y H:i') : 'Open',
                    'Opening Cash' => fn ($s) => number_format((float) $s->opening_cash, 2),
                    'Expected Cash' => fn ($s) => number_format((float) $s->expected_cash, 2),
                    'Closing Cash' => fn ($s) => number_format((float) $s->closing_cash, 2),
                    'Variance' => fn ($s) => number_format((float) $s->variance, 2),
                    'Status' => 'status',
                ],
                'eod-settlement-report_'.$from.'_to_'.$to.'.xlsx',
                null,
                $request->query('export') === 'csv' ? 'csv' : 'excel'
            );
        }

        $branches = $this->getBranchesForUser();

        return view('reports.eod', compact('summary', 'tillSessions', 'from', 'to', 'branchId', 'tillSessionId', 'branches'));
    }

    public function itemMaster(Request $request)
    {
        $query = Item::with(['brand', 'gstTax', 'categoryValue']);

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('item_code', 'like', "%{$search}%")
                    ->orWhere('ean_upc_code', 'like', "%{$search}%")
                    ->orWhere('alias', 'like', "%{$search}%");
            });
        }

        if ($request->filled('brand_id')) {
            $query->where('brand_id', $request->brand_id);
        }

        if ($request->filled('category_value_id')) {
            $query->where('category_value_id', $request->category_value_id);
        }

        if ($request->filled('status')) {
            $query->where('status', (bool) $request->status);
        }

        if (in_array($request->query('export'), ['excel', 'xlsx', 'csv'])) {
            return $this->exportQueryOrData(
                $query->orderBy('name'),
                [
                    'Code' => fn ($i) => $i->item_code,
                    'Barcode' => fn ($i) => $i->ean_upc_code ?: '-',
                    'Item Name' => fn ($i) => $i->name,
                    'Brand' => fn ($i) => $i->brand?->name ?? '-',
                    'Category' => fn ($i) => $i->categoryValue?->name ?? '-',
                    'UOM' => fn ($i) => $i->base_uom ?: '-',
                    'HSN' => fn ($i) => $i->hsn_code ?: '-',
                    'Tax %' => fn ($i) => $i->gstTax ? $i->gstTax->percentage.'%' : '-',
                    'Cost Price' => fn ($i) => number_format((float) $i->cost_price, 2),
                    'Sell Price' => fn ($i) => number_format((float) $i->sell_price, 2),
                    'MRP' => fn ($i) => number_format((float) $i->mrp, 2),
                    'Status' => fn ($i) => $i->status ? 'Active' : 'Inactive',
                ],
                'item-master-report.xlsx',
                null,
                $request->query('export') === 'csv' ? 'csv' : 'excel'
            );
        }

        $items = $query->orderBy('name')->paginate(50)->withQueryString();
        $brands = Brand::orderBy('name')->pluck('name', 'id');
        $categories = ItemCategoryValue::whereHas('category', fn ($q) => $q->where('name', 'CATEGORY'))->orderBy('name')->pluck('name', 'id');

        return view('reports.item-master', compact('items', 'brands', 'categories'));
    }

    public function supplierMaster(Request $request)
    {
        $query = Supplier::query();

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('mobile', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('gst_no', 'like', "%{$search}%")
                    ->orWhere('city', 'like', "%{$search}%");
            });
        }

        if ($request->filled('state')) {
            $query->where('state', $request->state);
        }

        if ($request->filled('status')) {
            $query->where('status', (bool) $request->status);
        }

        if (in_array($request->query('export'), ['excel', 'xlsx', 'csv'])) {
            return $this->exportQueryOrData(
                $query->orderBy('name'),
                [
                    'Supplier Name' => fn ($s) => $s->name,
                    'Mobile' => fn ($s) => $s->mobile ?: '-',
                    'Phone' => fn ($s) => $s->phone ?: '-',
                    'Email' => fn ($s) => $s->email ?: '-',
                    'GST No' => fn ($s) => $s->gst_no ?: '-',
                    'City / State' => fn ($s) => $s->city ? $s->city.($s->state ? ', '.$s->state : '') : ($s->state ?: '-'),
                    'Address' => fn ($s) => $s->address ?: '-',
                    'Credit Limit' => fn ($s) => number_format((float) $s->credit_limit, 2),
                    'Credit Balance' => fn ($s) => number_format((float) $s->credit_balance, 2),
                    'Status' => fn ($s) => $s->status ? 'Active' : 'Inactive',
                ],
                'supplier-master-report.xlsx',
                null,
                $request->query('export') === 'csv' ? 'csv' : 'excel'
            );
        }

        $suppliers = $query->orderBy('name')->paginate(50)->withQueryString();
        $states = Supplier::select('state')->distinct()->whereNotNull('state')->pluck('state');

        return view('reports.supplier-master', compact('suppliers', 'states'));
    }

    public function gstPurchaseSummary(Request $request)
    {
        [$from, $to, $branchId] = $this->dateAndBranchFilter($request);

        // Aggregated in SQL (was: every invoice + line hydrated into PHP). Cancelled invoices are excluded.
        $rows = DB::table('purchase_invoice_items as pii')
            ->join('purchase_invoices as pi', 'pi.id', '=', 'pii.purchase_invoice_id')
            ->leftJoin('items as it', 'it.id', '=', 'pii.item_id')
            ->where('pi.invoice_date', '>=', $from)
            ->where('pi.invoice_date', '<=', $to)
            ->where(fn ($q) => $q->whereNull('pi.status')->orWhere('pi.status', '!=', 'Cancelled'))
            ->when($branchId, fn ($q) => $q->where('pi.branch_id', $branchId))
            ->groupByRaw('it.hsn_code, pii.gst_percent')
            ->orderByRaw("COALESCE(NULLIF(it.hsn_code, ''), 'N/A'), COALESCE(pii.gst_percent, 0)")
            ->selectRaw("COALESCE(NULLIF(it.hsn_code, ''), 'N/A') as hsn_code, COALESCE(pii.gst_percent, 0) as gst_percent, SUM(pii.net_amount - pii.gst_tax_amount) as taxable_amount, SUM(COALESCE(pii.cgst_amount,0)) as cgst_amount, SUM(COALESCE(pii.sgst_amount,0)) as sgst_amount, SUM(COALESCE(pii.igst_amount,0)) as igst_amount, SUM(COALESCE(pii.gst_tax_amount,0)) as gst_amount")
            ->get();

        if (in_array($request->query('export'), ['excel', 'xlsx', 'csv'])) {
            return $this->exportQueryOrData(
                $rows,
                [
                    'HSN Code' => 'hsn_code',
                    'GST Rate (%)' => fn ($r) => $r->gst_percent.'%',
                    'Taxable Amount' => fn ($r) => number_format((float) $r->taxable_amount, 2),
                    'CGST' => fn ($r) => number_format((float) $r->cgst_amount, 2),
                    'SGST' => fn ($r) => number_format((float) $r->sgst_amount, 2),
                    'IGST' => fn ($r) => number_format((float) $r->igst_amount, 2),
                    'Total GST' => fn ($r) => number_format((float) $r->gst_amount, 2),
                    'Total Amount' => fn ($r) => number_format((float) ($r->taxable_amount + $r->gst_amount), 2),
                ],
                'gst-purchase-summary_'.$from.'_to_'.$to.'.xlsx',
                null,
                $request->query('export') === 'csv' ? 'csv' : 'excel'
            );
        }

        $branches = $this->getBranchesForUser();

        return view('reports.gst-purchase-summary', compact('rows', 'from', 'to', 'branchId', 'branches'));
    }

    public function purchaseOrderSummary(Request $request)
    {
        [$from, $to, $branchId] = $this->dateAndBranchFilter($request);
        $supplierId = $request->input('supplier_id');
        $status = $request->input('status');
        $search = $request->input('search');

        $query = PurchaseOrder::with(['supplier', 'branch'])
            ->whereDate('po_date', '>=', $from)
            ->whereDate('po_date', '<=', $to)
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when($supplierId, fn ($q) => $q->where('supplier_id', $supplierId))
            ->when($status, fn ($q) => $q->where('status', $status));

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('po_number', 'like', "%{$search}%")
                    ->orWhereHas('supplier', fn ($sq) => $sq->where('name', 'like', "%{$search}%"));
            });
        }

        if (in_array($request->query('export'), ['excel', 'xlsx', 'csv'])) {
            return $this->exportQueryOrData(
                $query->orderByDesc('po_date'),
                [
                    'PO Number' => fn ($po) => $po->po_number,
                    'PO Date' => fn ($po) => $po->po_date->format('d-m-Y'),
                    'Supplier' => fn ($po) => $po->supplier?->name ?? '-',
                    'Branch' => fn ($po) => $po->branch?->name ?? '-',
                    'Total Qty' => fn ($po) => number_format((float) $po->total_qty, 2),
                    'Freight' => fn ($po) => number_format((float) $po->freight, 2),
                    'Total GST' => fn ($po) => number_format((float) $po->total_gst, 2),
                    'Total Amount' => fn ($po) => number_format((float) $po->total, 2),
                    'Status' => fn ($po) => $po->status,
                ],
                'purchase-order-summary_'.$from.'_to_'.$to.'.xlsx',
                null,
                $request->query('export') === 'csv' ? 'csv' : 'excel'
            );
        }

        $purchaseOrders = $query->orderByDesc('po_date')->paginate(30)->withQueryString();
        $branches = $this->getBranchesForUser();
        $suppliers = Supplier::orderBy('name')->pluck('name', 'id');
        $statuses = PurchaseOrder::select('status')->distinct()->whereNotNull('status')->pluck('status');

        return view('reports.purchase-order-summary', compact('purchaseOrders', 'from', 'to', 'branchId', 'branches', 'suppliers', 'statuses', 'supplierId', 'status', 'search'));
    }

    public function stockTransferSummary(Request $request)
    {
        [$from, $to, $branchId] = $this->dateAndBranchFilter($request);
        $toBranchId = $request->input('to_branch_id');
        $status = $request->input('status');
        $search = $request->input('search');

        $query = StockTransfer::with(['fromBranch', 'toBranch'])
            ->whereDate('transfer_date', '>=', $from)
            ->whereDate('transfer_date', '<=', $to)
            ->when($branchId, fn ($q) => $q->where('from_branch_id', $branchId))
            ->when($toBranchId, fn ($q) => $q->where('to_branch_id', $toBranchId))
            ->when($status, fn ($q) => $q->where('status', $status));

        if ($search) {
            $query->where('transfer_number', 'like', "%{$search}%");
        }

        if (in_array($request->query('export'), ['excel', 'xlsx', 'csv'])) {
            return $this->exportQueryOrData(
                $query->orderByDesc('transfer_date'),
                [
                    'Transfer Number' => fn ($t) => $t->transfer_number,
                    'Transfer Date' => fn ($t) => $t->transfer_date->format('d-m-Y'),
                    'From Branch' => fn ($t) => $t->fromBranch?->name ?? '-',
                    'To Branch' => fn ($t) => $t->toBranch?->name ?? '-',
                    'Total Qty' => fn ($t) => number_format((float) $t->total_qty, 2),
                    'Dispatched At' => fn ($t) => $t->dispatched_at ? $t->dispatched_at->format('d-m-Y H:i') : '-',
                    'Received At' => fn ($t) => $t->received_at ? $t->received_at->format('d-m-Y H:i') : '-',
                    'Status' => fn ($t) => $t->status,
                ],
                'stock-transfer-summary_'.$from.'_to_'.$to.'.xlsx',
                null,
                $request->query('export') === 'csv' ? 'csv' : 'excel'
            );
        }

        $transfers = $query->orderByDesc('transfer_date')->paginate(30)->withQueryString();
        $branches = $this->getBranchesForUser();
        $statuses = StockTransfer::select('status')->distinct()->whereNotNull('status')->pluck('status');

        return view('reports.stock-transfer-summary', compact('transfers', 'from', 'to', 'branchId', 'toBranchId', 'branches', 'statuses', 'status', 'search'));
    }

    public function damageStockSummary(Request $request)
    {
        [$from, $to, $branchId] = $this->dateAndBranchFilter($request);
        $search = $request->input('search');
        $wastageType = $request->input('wastage_type');
        $supplierId = $request->input('supplier_id');

        $query = DamageStock::with(['branch', 'creator', 'approver', 'items.item.brand', 'items.item.supplier'])
            ->whereDate('entry_date', '>=', $from)
            ->whereDate('entry_date', '<=', $to)
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when($wastageType, fn ($q) => $q->where('wastage_type', $wastageType))
            ->when($supplierId, fn ($q) => $q->whereHas('items.item', fn ($iq) => $iq->where('supplier_id', $supplierId)));

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('damage_number', 'like', "%{$search}%")
                  ->orWhere('remarks', 'like', "%{$search}%")
                  ->orWhereHas('items.item', function ($iq) use ($search) {
                      $iq->where('name', 'like', "%{$search}%")
                         ->orWhere('item_code', 'like', "%{$search}%");
                  });
            });
        }

        $totalLostAmount = (float) (clone $query)->sum('total_cost');
        $totalDamagedQty = (float) (clone $query)->sum('total_qty');
        $totalEntries = (clone $query)->count();

        if (in_array($request->query('export'), ['excel', 'xlsx', 'csv'])) {
            return $this->exportQueryOrData(
                $query->orderByDesc('entry_date'),
                [
                    'Entry Number' => fn ($ds) => $ds->damage_number,
                    'Entry Date' => fn ($ds) => $ds->entry_date->format('d-m-Y'),
                    'Branch' => fn ($ds) => $ds->branch?->name ?? '-',
                    'Wastage Type' => fn ($ds) => ucfirst($ds->wastage_type ?: 'Damage'),
                    'Created By' => fn ($ds) => $ds->creator?->name ?? 'Admin',
                    'Approved By' => fn ($ds) => $ds->approver?->name ?? 'Admin',
                    'Total Damaged Qty' => fn ($ds) => number_format((float) $ds->total_qty, 2),
                    'Total Loss Cost' => fn ($ds) => number_format((float) $ds->total_cost, 2),
                    'Remarks' => fn ($ds) => $ds->remarks ?: '-',
                    'Status' => fn ($ds) => $ds->status,
                ],
                'damage-stock-summary_'.$from.'_to_'.$to.'.xlsx',
                null,
                $request->query('export') === 'csv' ? 'csv' : 'excel'
            );
        }

        $damageStocks = $query->orderByDesc('entry_date')->paginate(30)->withQueryString();
        $branches = $this->getBranchesForUser();
        $wastageTypes = DamageStock::whereNotNull('wastage_type')->distinct()->pluck('wastage_type');
        $suppliers = Supplier::orderBy('name')->pluck('name', 'id');

        return view('reports.damage-stock-summary', compact('damageStocks', 'from', 'to', 'branchId', 'branches', 'search', 'wastageType', 'supplierId', 'wastageTypes', 'suppliers', 'totalLostAmount', 'totalDamagedQty', 'totalEntries'));
    }

    public function tenderSummary(Request $request)
    {
        [$from, $to, $branchId] = $this->dateAndBranchFilter($request);
        $tenderTypeId = $request->input('tender_type_id');

        $query = SalesBillPayment::with(['tenderType', 'tenderTypeValue', 'salesBill.branch'])
            ->whereHas('salesBill', function ($q) use ($from, $to, $branchId) {
                $q->where('status', '!=', 'Cancelled')
                    ->where('bill_date', '>=', $from.' 00:00:00')
                    ->where('bill_date', '<=', $to.' 23:59:59')
                    ->when($branchId, fn ($bq) => $bq->where('branch_id', $branchId));
            })
            ->when($tenderTypeId, fn ($q) => $q->where('tender_type_id', $tenderTypeId));

        $payments = $query->get();

        $rows = $payments->groupBy(fn ($p) => $p->tenderType?->name ?? 'Unknown')
            ->map(function ($group, $name) {
                return (object) [
                    'tender_name' => $name,
                    'type' => $group->first()->tenderType?->type ?? 'Other',
                    'count' => $group->count(),
                    'total_amount' => (float) $group->sum('amount'),
                ];
            })
            ->values();

        if (in_array($request->query('export'), ['excel', 'xlsx', 'csv'])) {
            return $this->exportQueryOrData(
                $rows,
                [
                    'Payment Mode / Tender' => 'tender_name',
                    'Category' => 'type',
                    'Transaction Count' => 'count',
                    'Total Amount' => fn ($r) => number_format((float) $r->total_amount, 2),
                ],
                'tender-summary_'.$from.'_to_'.$to.'.xlsx',
                null,
                $request->query('export') === 'csv' ? 'csv' : 'excel'
            );
        }

        $totalCollected = (float) $rows->sum('total_amount');
        $branches = $this->getBranchesForUser();
        $tenderTypes = TenderType::orderBy('name')->pluck('name', 'id');

        return view('reports.tender-summary', compact('rows', 'totalCollected', 'from', 'to', 'branchId', 'branches', 'tenderTypes', 'tenderTypeId'));
    }

    public function auditLogs(Request $request)
    {
        $from = $request->input('from', now()->startOfMonth()->format('Y-m-d'));
        $to = $request->input('to', now()->format('Y-m-d'));
        $userId = $request->input('user_id');
        $action = $request->input('action');
        $search = $request->input('search');

        $query = AuditLog::with(['user', 'branch'])
            ->whereDate('created_at', '>=', $from)
            ->whereDate('created_at', '<=', $to)
            ->when($userId, fn ($q) => $q->where('user_id', $userId))
            ->when($action, fn ($q) => $q->where('action', $action));

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('auditable_type', 'like', "%{$search}%")
                    ->orWhere('reason', 'like', "%{$search}%")
                    ->orWhere('ip_address', 'like', "%{$search}%");
            });
        }

        if (in_array($request->query('export'), ['excel', 'xlsx', 'csv'])) {
            return $this->exportQueryOrData(
                $query->orderByDesc('created_at'),
                [
                    'Date & Time' => fn ($log) => $log->created_at->format('d-m-Y H:i:s'),
                    'User' => fn ($log) => $log->user?->name ?? 'System',
                    'Action' => fn ($log) => strtoupper($log->action),
                    'Entity' => fn ($log) => class_basename($log->auditable_type),
                    'Entity ID' => fn ($log) => $log->auditable_id,
                    'Reason / Description' => fn ($log) => $log->reason ?: '-',
                    'IP Address' => fn ($log) => $log->ip_address ?: '-',
                ],
                'audit-logs-report_'.$from.'_to_'.$to.'.xlsx',
                null,
                $request->query('export') === 'csv' ? 'csv' : 'excel'
            );
        }

        $logs = $query->orderByDesc('created_at')->paginate(50)->withQueryString();
        $users = User::orderBy('name')->pluck('name', 'id');
        $actions = AuditLog::select('action')->distinct()->whereNotNull('action')->pluck('action');

        return view('reports.audit-logs', compact('logs', 'from', 'to', 'userId', 'action', 'search', 'users', 'actions'));
    }

    // ----------------------------------------------------------------
    //  Phase 5 — Sales Margin, Quotation/Order Summary, Re-order Report
    // ----------------------------------------------------------------

    /**
     * Itemwise sales margin — uses cost_at_sale stored at bill-creation time
     * (Foundation Phase 1) so gross profit is always historically accurate even
     * after item cost changes.
     */
    public function salesMarginItemwise(Request $request)
    {
        [$from, $to, $branchId] = $this->dateAndBranchFilter($request);
        $brandId = $request->input('brand_id');
        $categoryValueId = $request->input('category_value_id');
        $customerId = $request->input('customer_id');
        $search = $request->input('search');

        $query = SalesBillItem::with(['item.brand', 'item.categoryValue', 'salesBill.customer', 'salesBill.branch'])
            ->whereHas('salesBill', function ($q) use ($from, $to, $branchId) {
                $q->where('status', '!=', 'Cancelled')
                    ->where('bill_date', '>=', $from.' 00:00:00')
                    ->where('bill_date', '<=', $to.' 23:59:59')
                    ->when($branchId, fn ($bq) => $bq->where('branch_id', $branchId));
            })
            ->when($brandId, fn ($q) => $q->whereHas('item', fn ($iq) => $iq->where('brand_id', $brandId)))
            ->when($categoryValueId, fn ($q) => $q->whereHas('item', fn ($iq) => $iq->where('category_value_id', $categoryValueId)))
            ->when($customerId, fn ($q) => $q->whereHas('salesBill', fn ($bq) => $bq->where('customer_id', $customerId)))
            ->when($search, fn ($q) => $q->whereHas('item', fn ($iq) => $iq->where('name', 'like', "%{$search}%")->orWhere('item_code', 'like', "%{$search}%")));

        // Period totals come from one SQL aggregate over the whole filtered set (was: every line hydrated
        // into PHP with 4 eager-load levels, then summed); only one page of lines is rendered.
        $agg = (clone $query)->toBase()->selectRaw(
            'COALESCE(SUM(COALESCE(sales_bill_items.net_amount, 0)), 0) as sell_total, '
            .'COALESCE(SUM(COALESCE(sales_bill_items.cost_at_sale, 0) * sales_bill_items.qty), 0) as cog_total'
        )->first();
        $totals = [
            'sell_total' => (float) $agg->sell_total,
            'cog_total' => (float) $agg->cog_total,
        ];
        $totals['gross_margin'] = $totals['sell_total'] - $totals['cog_total'];
        $totals['margin_pct'] = $totals['sell_total'] > 0
            ? ($totals['gross_margin'] / $totals['sell_total']) * 100 : 0;

        $query->orderBy('sales_bill_items.id', 'desc');

        $mapLine = function ($line) {
            $sellTotal = (float) $line->net_amount;
            $cogTotal = (float) ($line->cost_at_sale * $line->qty);
            $margin = $sellTotal - $cogTotal;
            $marginPct = $sellTotal > 0 ? ($margin / $sellTotal) * 100 : 0;

            return (object) [
                'bill_date' => $line->salesBill?->bill_date,
                'bill_number' => $line->salesBill?->bill_number,
                'customer_name' => $line->salesBill?->customer?->name ?? 'Walk-in',
                'branch_name' => $line->salesBill?->branch?->name,
                'item_code' => $line->item?->item_code,
                'item_name' => $line->item?->name,
                'brand_name' => $line->item?->brand?->name,
                'category_name' => $line->item?->categoryValue?->name,
                'qty' => $line->qty,
                'sell_price' => $line->sell_price,
                'sell_total' => $sellTotal,
                'cost_at_sale' => $line->cost_at_sale,
                'cog_total' => $cogTotal,
                'gross_margin' => $margin,
                'margin_pct' => $marginPct,
            ];
        };

        // Full-dataset export is server-side and streamed; the on-page table only holds one page.
        if (in_array($request->query('export'), ['excel', 'xlsx', 'csv'])) {
            return $this->exportQueryOrData($query, [
                'Date' => '', 'Bill No' => '', 'Customer' => '', 'Branch' => '', 'Item Code' => '', 'Item' => '', 'Brand' => '', 'Category' => '',
                'Qty' => '', 'Sell/unit' => '', 'Cost/unit' => '', 'Sell Total' => '', 'COGS' => '', 'Gross Profit' => '', 'Margin %' => '',
            ], 'sales-margin-itemwise_'.$from.'_to_'.$to.'.xlsx', function ($line) use ($mapLine) {
                $l = $mapLine($line);

                return [
                    $l->bill_date ? Carbon::parse($l->bill_date)->format('d-m-Y') : '',
                    $l->bill_number, $l->customer_name, $l->branch_name, $l->item_code, $l->item_name, $l->brand_name, $l->category_name,
                    $l->qty,
                    number_format((float) $l->sell_price, 2, '.', ''),
                    number_format((float) $l->cost_at_sale, 2, '.', ''),
                    number_format($l->sell_total, 2, '.', ''),
                    number_format($l->cog_total, 2, '.', ''),
                    number_format($l->gross_margin, 2, '.', ''),
                    number_format($l->margin_pct, 1, '.', ''),
                ];
            }, $request->query('export') === 'csv' ? 'csv' : 'excel');
        }

        $lines = $query->paginate(100)->withQueryString()->through($mapLine);

        $branches = $this->getBranchesForUser();
        $brands = Brand::orderBy('name')->pluck('name', 'id');
        $categories = ItemCategoryValue::whereHas('category', fn ($q) => $q->where('name', 'CATEGORY'))->orderBy('name')->pluck('name', 'id');
        $customerId = $request->input('customer_id');
        $selectedCustForFilter = $customerId ? Customer::find($customerId) : null;
        $customers = Customer::where('status', true)->orderBy('name')->limit(30)->pluck('name', 'id');
        if ($selectedCustForFilter && ! isset($customers[$customerId])) {
            $customers->put($selectedCustForFilter->id, $selectedCustForFilter->name);
        }

        return view('reports.sales-margin-itemwise', compact(
            'lines', 'totals', 'from', 'to', 'branchId', 'brandId', 'categoryValueId',
            'customerId', 'search', 'branches', 'brands', 'categories', 'customers'
        ));
    }

    /**
     * Categorywise sales margin — aggregate gross profit grouped by item category.
     */
    public function salesMarginCategorywise(Request $request)
    {
        [$from, $to, $branchId] = $this->dateAndBranchFilter($request);

        // Aggregated in SQL by category name (was: every line hydrated with item + category, grouped in PHP:
        // 2.9 s / 98 MB for a year of sales). Same rules: cancelled bills excluded, no category => 'Uncategorised'.
        $grouped = DB::table('sales_bill_items as sbi')
            ->join('sales_bills as sb', 'sb.id', '=', 'sbi.sales_bill_id')
            ->leftJoin('items as it', 'it.id', '=', 'sbi.item_id')
            ->leftJoin('item_category_values as icv', 'icv.id', '=', 'it.category_value_id')
            ->where('sb.status', '!=', 'Cancelled')
            ->where('sb.bill_date', '>=', $from.' 00:00:00')
            ->where('sb.bill_date', '<=', $to.' 23:59:59')
            ->when($branchId, fn ($q) => $q->where('sb.branch_id', $branchId))
            ->groupByRaw("COALESCE(icv.name, 'Uncategorised')")
            ->selectRaw("COALESCE(icv.name, 'Uncategorised') as category_name, SUM(sbi.qty) as qty, "
                .'SUM(COALESCE(sbi.net_amount, 0)) as sell_total, SUM(COALESCE(sbi.cost_at_sale, 0) * sbi.qty) as cog_total')
            ->get()
            ->map(function ($row) {
                $sellTotal = (float) $row->sell_total;
                $cogTotal = (float) $row->cog_total;
                $margin = $sellTotal - $cogTotal;

                return (object) [
                    'category_name' => $row->category_name,
                    'qty' => $row->qty + 0,
                    'sell_total' => $sellTotal,
                    'cog_total' => $cogTotal,
                    'gross_margin' => $margin,
                    'margin_pct' => $sellTotal > 0 ? ($margin / $sellTotal) * 100 : 0,
                ];
            })
            ->sortBy([['gross_margin', 'desc'], ['category_name', 'asc']])
            ->values();

        if (in_array($request->query('export'), ['excel', 'xlsx', 'csv'])) {
            return $this->exportQueryOrData(
                $grouped,
                [
                    'Category' => 'category_name',
                    'Total Qty' => 'qty',
                    'Sell Total' => fn ($r) => number_format((float) $r->sell_total, 2),
                    'Cost of Goods (COGS)' => fn ($r) => number_format((float) $r->cog_total, 2),
                    'Gross Margin' => fn ($r) => number_format((float) $r->gross_margin, 2),
                    'Margin %' => fn ($r) => number_format((float) $r->margin_pct, 1).'%',
                ],
                'sales-margin-categorywise_'.$from.'_to_'.$to.'.xlsx',
                null,
                $request->query('export') === 'csv' ? 'csv' : 'excel'
            );
        }

        $totals = [
            'sell_total' => $grouped->sum('sell_total'),
            'cog_total' => $grouped->sum('cog_total'),
            'gross_margin' => $grouped->sum('gross_margin'),
        ];
        $totals['margin_pct'] = $totals['sell_total'] > 0
            ? ($totals['gross_margin'] / $totals['sell_total']) * 100 : 0;

        // Top-10 for chart
        $chartLabels = $grouped->take(10)->pluck('category_name');
        $chartMargin = $grouped->take(10)->pluck('gross_margin');
        $chartSales = $grouped->take(10)->pluck('sell_total');

        $branches = $this->getBranchesForUser();

        return view('reports.sales-margin-categorywise', compact(
            'grouped', 'totals', 'from', 'to', 'branchId', 'branches',
            'chartLabels', 'chartMargin', 'chartSales'
        ));
    }

    /**
     * Purchase Margin Analysis — Last 6 purchases per item with right-to-left trend comparison.
     */
    public function purchaseMarginAnalysis(Request $request)
    {
        $asOfDate = $request->input('as_of_date') ?: Carbon::now('Asia/Kolkata')->toDateString();
        $branches = $this->getBranchesForUser();
        $branchId = $request->input('branch_id');
        if (count($branches) <= 1 && empty($branchId)) {
            $branchId = array_key_first($branches instanceof \Illuminate\Support\Collection ? $branches->toArray() : (array) $branches);
        }
        $supplierId = $request->input('supplier_id');
        $brandId = $request->input('brand_id');
        $categoryValueId = $request->input('category_value_id');
        $trendFilter = $request->input('trend', 'all');
        $search = trim((string) $request->input('search', ''));

        $where = ['pi.invoice_date <= ?', "(pi.status IS NULL OR pi.status NOT IN ('Cancelled', 'Draft'))"];
        $params = [$asOfDate];

        if ($branchId && $branchId !== 'all') {
            $where[] = 'pi.branch_id = ?';
            $params[] = (int) $branchId;
        } elseif (! empty($branches) && count($branches) > 0 && ! auth()->user()?->hasRole(['Owner', 'Admin', 'Super Admin', 'Administrator'])) {
            $branchIds = array_map('intval', array_keys($branches instanceof \Illuminate\Support\Collection ? $branches->toArray() : (array) $branches));
            $ph = implode(',', array_fill(0, count($branchIds), '?'));
            $where[] = "pi.branch_id IN ({$ph})";
            $params = array_merge($params, $branchIds);
        }

        if ($supplierId) {
            $where[] = 'pi.supplier_id = ?';
            $params[] = (int) $supplierId;
        }
        if ($brandId) {
            $where[] = 'i.brand_id = ?';
            $params[] = (int) $brandId;
        }
        if ($categoryValueId) {
            $where[] = 'i.category_value_id = ?';
            $params[] = (int) $categoryValueId;
        }
        if ($search !== '') {
            $sWild = "%{$search}%";
            $sPrefix = "{$search}%";
            $where[] = '(i.item_code LIKE ? OR i.ean_upc_code LIKE ? OR i.name LIKE ?)';
            $params = array_merge($params, [$sPrefix, $sPrefix, $sWild]);
        }

        $whereSql = implode(' AND ', $where);

        $sql = "
            SELECT * FROM (
                SELECT
                    pii.item_id,
                    i.item_code,
                    i.ean_upc_code,
                    i.name AS item_name,
                    i.mrp AS item_mrp,
                    pi.id AS invoice_id,
                    pi.invoice_number,
                    pi.invoice_date,
                    COALESCE(sup.name, '') AS supplier_name,
                    COALESCE(b.name, '') AS branch_name,
                    pii.qty,
                    pii.free_qty,
                    pii.cost_price,
                    pii.effective_cost,
                    pii.disc_amount,
                    pii.sell_price,
                    pii.mrp,
                    pii.gst_percent,
                    ROW_NUMBER() OVER (PARTITION BY pii.item_id ORDER BY pi.invoice_date DESC, pi.id DESC, pii.id DESC) AS rn
                FROM purchase_invoice_items pii
                INNER JOIN purchase_invoices pi ON pi.id = pii.purchase_invoice_id
                INNER JOIN items i ON i.id = pii.item_id
                LEFT JOIN suppliers sup ON sup.id = pi.supplier_id
                LEFT JOIN branches b ON b.id = pi.branch_id
                WHERE {$whereSql}
            ) ranked
            WHERE rn <= 6
            ORDER BY item_name ASC, rn ASC
        ";

        $rawRows = DB::select($sql, $params);

        $groupedByItem = [];
        foreach ($rawRows as $r) {
            $itemId = (int) $r->item_id;
            if (! isset($groupedByItem[$itemId])) {
                $groupedByItem[$itemId] = [
                    'item_id' => $itemId,
                    'item_code' => $r->item_code ?: ($r->ean_upc_code ?: ('#' . $itemId)),
                    'item_name' => $r->item_name,
                    'latest_mrp' => (float) ($r->mrp > 0 ? $r->mrp : $r->item_mrp),
                    'latest_date' => $r->invoice_date,
                    'slots' => array_fill(0, 6, null),
                ];
            }

            $slotIdx = (int) $r->rn - 1;
            if ($slotIdx < 0 || $slotIdx >= 6) {
                continue;
            }

            $totalUnits = (float) $r->qty + (float) $r->free_qty;
            $landingCost = (float) $r->effective_cost > 0
                ? (float) $r->effective_cost
                : ($totalUnits > 0 ? max(0, ((float) $r->qty * (float) $r->cost_price) - (float) $r->disc_amount) / $totalUnits : (float) $r->cost_price);
            $baseSell = (float) $r->sell_price > 0 ? (float) $r->sell_price : (float) $r->mrp;
            $gstPct = (float) ($r->gst_percent ?? 0);
            $sellExclGst = $baseSell > 0 ? ($baseSell / (1 + ($gstPct / 100))) : 0;
            $marginPct = ($sellExclGst > 0 && $landingCost > 0)
                ? round((($sellExclGst - $landingCost) / $sellExclGst) * 100, 1)
                : null;

            $groupedByItem[$itemId]['slots'][$slotIdx] = (object) [
                'margin' => $marginPct,
                'trend' => 'oldest',
                'date_short' => $r->invoice_date ? Carbon::parse($r->invoice_date)->format('d M') : '—',
                'date_full' => $r->invoice_date ? Carbon::parse($r->invoice_date)->format('d-m-Y') : '—',
                'invoice_id' => (int) $r->invoice_id,
                'invoice_number' => $r->invoice_number,
                'supplier_name' => $r->supplier_name,
                'branch_name' => $r->branch_name,
                'landing_cost' => round($landingCost, 2),
                'sell_price' => round((float) $r->sell_price, 2),
                'mrp' => round((float) $r->mrp, 2),
            ];
        }

        // Compute right-to-left comparison trend for each slot
        $rows = collect();
        foreach ($groupedByItem as $itemData) {
            $slots = $itemData['slots'];
            for ($k = 0; $k < 6; $k++) {
                if ($slots[$k] === null) {
                    continue;
                }
                $curr = $slots[$k]->margin;
                $prev = ($k + 1 < 6 && $slots[$k + 1] !== null) ? $slots[$k + 1]->margin : null;

                if ($prev === null || $curr === null) {
                    $slots[$k]->trend = ($k + 1 < 6 && $slots[$k + 1] !== null) ? 'none' : 'oldest';
                } elseif ($curr > $prev) {
                    $slots[$k]->trend = 'up';
                } elseif ($curr < $prev) {
                    $slots[$k]->trend = 'down';
                } else {
                    $slots[$k]->trend = 'same';
                }
            }

            $latestTrend = $slots[0]?->trend ?? 'none';
            if ($trendFilter === 'dropped' && $latestTrend !== 'down') {
                continue;
            }
            if ($trendFilter === 'increased' && $latestTrend !== 'up') {
                continue;
            }

            $itemData['slots'] = $slots;
            $rows->push((object) $itemData);
        }

        // Sort by Latest invoice date DESC, then Item Name ASC
        $rows = $rows->sortBy([
            ['latest_date', 'desc'],
            ['item_name', 'asc'],
        ])->values();

        if (in_array($request->query('export'), ['excel', 'xlsx', 'csv'])) {
            $formatSlot = function ($slot) {
                if (! $slot || $slot->margin === null) {
                    return '—';
                }
                $arrow = $slot->trend === 'up' ? ' ↑' : ($slot->trend === 'down' ? ' ↓' : ($slot->trend === 'same' ? ' =' : ''));

                return number_format($slot->margin, 1) . '%' . $arrow . ' (' . $slot->date_short . ')';
            };

            return $this->exportQueryOrData(
                $rows,
                [
                    'Item Code' => 'item_code',
                    'Item Name' => 'item_name',
                    'Latest MRP' => fn ($r) => number_format((float) $r->latest_mrp, 2, '.', ''),
                    'Latest' => fn ($r) => $formatSlot($r->slots[0] ?? null),
                    '2nd Last' => fn ($r) => $formatSlot($r->slots[1] ?? null),
                    '3rd Last' => fn ($r) => $formatSlot($r->slots[2] ?? null),
                    '4th Last' => fn ($r) => $formatSlot($r->slots[3] ?? null),
                    '5th Last' => fn ($r) => $formatSlot($r->slots[4] ?? null),
                    '6th Last' => fn ($r) => $formatSlot($r->slots[5] ?? null),
                ],
                'purchase-margin-analysis_as_of_' . $asOfDate . '.xlsx',
                null,
                $request->query('export') === 'csv' ? 'csv' : 'excel'
            );
        }

        $perPage = (int) $request->input('per_page', 50);
        if (! in_array($perPage, [25, 50, 100], true)) {
            $perPage = 50;
        }
        $currentPage = \Illuminate\Pagination\LengthAwarePaginator::resolveCurrentPage();
        $pagedItems = $rows->slice(($currentPage - 1) * $perPage, $perPage)->values();
        $items = new \Illuminate\Pagination\LengthAwarePaginator(
            $pagedItems,
            $rows->count(),
            $perPage,
            $currentPage,
            ['path' => $request->url(), 'query' => $request->query()]
        );

        $suppliers = Supplier::where('status', true)->orderBy('name')->pluck('name', 'id');
        $brands = Brand::orderBy('name')->pluck('name', 'id');
        $categories = ItemCategoryValue::whereHas('category', fn ($q) => $q->where('name', 'CATEGORY'))->orderBy('name')->pluck('name', 'id');

        return view('reports.purchase-margin-analysis', compact(
            'items', 'asOfDate', 'branchId', 'supplierId', 'brandId',
            'categoryValueId', 'trendFilter', 'search', 'perPage',
            'branches', 'suppliers', 'brands', 'categories'
        ));
    }

    /**
     * Combined Quotation + Order summary report with status tracking.
     */
    public function quotationOrderSummary(Request $request)
    {
        [$from, $to, $branchId] = $this->dateAndBranchFilter($request);
        $type = $request->input('type');   // 'quotation' | 'order'
        $status = $request->input('status');
        $customerId = $request->input('customer_id');

        $quotations = collect();
        $orders = collect();

        if (! $type || $type === 'quotation') {
            $quotations = SalesQuotation::with(['customer', 'branch', 'items'])
                ->whereDate('quotation_date', '>=', $from)
                ->whereDate('quotation_date', '<=', $to)
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                ->when($status, fn ($q) => $q->where('status', $status))
                ->when($customerId, fn ($q) => $q->where('customer_id', $customerId))
                ->orderByDesc('quotation_date')
                ->get()
                ->map(fn ($q) => (object) [
                    'type' => 'Quotation',
                    'number' => $q->quotation_number,
                    'date' => $q->quotation_date,
                    'valid_until' => $q->valid_until,
                    'customer' => $q->customer?->name ?? 'Walk-in',
                    'branch' => $q->branch?->name,
                    'items_count' => $q->items->count(),
                    'total' => $q->total,
                    'status' => $q->status,
                    'converted_bill_id' => $q->converted_sales_bill_id,
                    'show_url' => route('sales.sales-quotations.show', $q),
                ]);
        }

        if (! $type || $type === 'order') {
            $orders = SalesOrder::with(['customer', 'branch', 'items'])
                ->whereDate('order_date', '>=', $from)
                ->whereDate('order_date', '<=', $to)
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                ->when($status, fn ($q) => $q->where('status', $status))
                ->when($customerId, fn ($q) => $q->where('customer_id', $customerId))
                ->orderByDesc('order_date')
                ->get()
                ->map(fn ($o) => (object) [
                    'type' => 'Order',
                    'number' => $o->order_number,
                    'date' => $o->order_date,
                    'valid_until' => $o->expected_delivery_date,
                    'customer' => $o->customer?->name ?? 'Walk-in',
                    'branch' => $o->branch?->name,
                    'items_count' => $o->items->count(),
                    'total' => $o->total,
                    'status' => $o->status,
                    'converted_bill_id' => $o->converted_sales_bill_id,
                    'show_url' => route('sales.sales-orders.show', $o),
                ]);
        }

        // toBase(): an empty Eloquent collection would otherwise try to merge plain objects by model key and crash.
        $rows = $quotations->toBase()->merge($orders->toBase())->sortByDesc('date')->values();

        if (in_array($request->query('export'), ['excel', 'xlsx', 'csv'])) {
            return $this->exportQueryOrData(
                $rows,
                [
                    'Type' => 'type',
                    'Doc Number' => 'number',
                    'Date' => fn ($r) => $r->date ? Carbon::parse($r->date)->format('d-m-Y') : '',
                    'Valid Until / Delivery' => fn ($r) => $r->valid_until ? Carbon::parse($r->valid_until)->format('d-m-Y') : '',
                    'Customer' => 'customer',
                    'Branch' => 'branch',
                    'Items Count' => 'items_count',
                    'Total Amount' => fn ($r) => number_format((float) $r->total, 2),
                    'Status' => 'status',
                ],
                'quotation-order-summary_'.$from.'_to_'.$to.'.xlsx',
                null,
                $request->query('export') === 'csv' ? 'csv' : 'excel'
            );
        }

        $summary = [
            'total_quotations' => $quotations->count(),
            'total_orders' => $orders->count(),
            'open' => $rows->whereIn('status', ['Draft', 'Sent', 'Accepted', 'Open', 'Partially Fulfilled', 'Confirmed'])->count(),
            'converted' => $rows->where('status', 'Converted')->count(),
            'cancelled' => $rows->where('status', 'Cancelled')->count(),
        ];

        $branches = $this->getBranchesForUser();
        $filterCustId = $request->input('customer_id');
        $customers = Customer::where('status', true)->orderBy('name')->limit(30)->pluck('name', 'id');
        if ($filterCustId && ! isset($customers[$filterCustId])) {
            $fc = Customer::find($filterCustId);
            if ($fc) {
                $customers->put($fc->id, $fc->name);
            }
        }
        $statuses = ['Draft', 'Sent', 'Accepted', 'Open', 'Partially Fulfilled', 'Converted', 'Cancelled'];

        return view('reports.quotation-order-summary', compact(
            'rows', 'summary', 'from', 'to', 'branchId', 'type', 'status',
            'customerId', 'branches', 'customers', 'statuses'
        ));
    }

    /**
     * Re-order / Low Stock Report — items with quantity at or below a threshold (≤5),
     * plus items that are completely out of stock.
     */
    public function reorderReport(Request $request)
    {
        $branchId = $this->resolveBranchId($request);
        $brandId = $request->input('brand_id');
        $categoryValueId = $request->input('category_value_id');
        $stockStatus = $request->input('stock_status'); // 'out' | 'low'
        $search = $request->input('search');
        $threshold = (int) $request->input('threshold', 5); // default low-stock threshold

        $query = ItemStock::with(['item.brand', 'item.categoryValue', 'item.supplier', 'branch'])
            ->where('quantity', '<=', max($threshold, 0))
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when($brandId, fn ($q) => $q->whereHas('item', fn ($iq) => $iq->where('brand_id', $brandId)))
            ->when($categoryValueId, fn ($q) => $q->whereHas('item', fn ($iq) => $iq->where('category_value_id', $categoryValueId)))
            ->when($stockStatus === 'out', fn ($q) => $q->where('quantity', '<=', 0))
            ->when($stockStatus === 'low', fn ($q) => $q->where('quantity', '>', 0)->where('quantity', '<=', $threshold))
            ->when($search, fn ($q) => $q->whereHas('item', fn ($iq) => $iq->where('name', 'like', "%{$search}%")->orWhere('item_code', 'like', "%{$search}%")
            ));

        // KPIs for the whole filtered set come from one SQL aggregate; only a page of rows is ever loaded.
        $kpiRow = (clone $query)->toBase()->selectRaw(
            'COALESCE(SUM(item_stocks.quantity <= 0), 0) as out_of_stock, COALESCE(SUM(item_stocks.quantity > 0), 0) as low_stock, COUNT(*) as total_skus'
        )->first();
        $kpi = [
            'out_of_stock' => (int) $kpiRow->out_of_stock,
            'low_stock' => (int) $kpiRow->low_stock,
            'total_skus' => (int) $kpiRow->total_skus,
        ];

        $query->orderBy('item_stocks.quantity')->orderBy('item_stocks.id');

        // Full-dataset export is server-side (the on-page table only holds one page).
        if (in_array($request->query('export'), ['excel', 'xlsx', 'csv'])) {
            return $this->exportQueryOrData($query, [
                'Item Code' => fn ($s) => $s->item?->item_code,
                'Item Name' => fn ($s) => $s->item?->name,
                'Brand' => fn ($s) => $s->item?->brand?->name,
                'Category' => fn ($s) => $s->item?->categoryValue?->name,
                'Branch' => fn ($s) => $s->branch?->name,
                'Current Qty' => fn ($s) => $s->quantity,
                'Sell Price' => fn ($s) => number_format((float) $s->sell_price, 2, '.', ''),
                'MRP' => fn ($s) => number_format((float) $s->mrp, 2, '.', ''),
                'Supplier' => fn ($s) => $s->item?->supplier?->name,
                'Status' => fn ($s) => $s->quantity <= 0 ? 'Out of Stock' : 'Low Stock',
            ], 'reorder-stock-report.xlsx', null, $request->query('export') === 'csv' ? 'csv' : 'excel');
        }

        $rows = $query->paginate(100)->withQueryString()->through(function ($stock) {
            return (object) [
                'item_code' => $stock->item?->item_code,
                'item_name' => $stock->item?->name,
                'brand_name' => $stock->item?->brand?->name,
                'category_name' => $stock->item?->categoryValue?->name,
                'branch_name' => $stock->branch?->name,
                'branch_id' => $stock->branch_id,
                'quantity' => $stock->quantity,
                'sell_price' => $stock->sell_price,
                'mrp' => $stock->mrp,
                'supplier_id' => $stock->item?->supplier_id,
                'supplier_name' => $stock->item?->supplier?->name,
                'status' => $stock->quantity <= 0 ? 'Out of Stock' : 'Low Stock',
            ];
        });

        $branches = $this->getBranchesForUser();
        $brands = Brand::orderBy('name')->pluck('name', 'id');
        $categories = ItemCategoryValue::whereHas('category', fn ($q) => $q->where('name', 'CATEGORY'))->orderBy('name')->pluck('name', 'id');

        return view('reports.reorder-report', compact(
            'rows', 'kpi', 'branchId', 'brandId', 'categoryValueId', 'stockStatus',
            'search', 'threshold', 'branches', 'brands', 'categories'
        ));
    }

    public function stockStatementDrilldown(Request $request): \Illuminate\Http\JsonResponse
    {
        $itemId = (int) $request->input('item_id');
        $rawBranch = $request->input('branch_id');
        $branchId = ($rawBranch && $rawBranch !== 'all' && $rawBranch !== '0') ? (string) $rawBranch : null;
        $flow = $request->input('flow', 'all');
        $from = $request->input('from', now()->subDays(60)->format('Y-m-d'));
        $to = $request->input('to', now()->format('Y-m-d'));

        $item = Item::with(['brand', 'supplier'])->find($itemId);
        if (! $item) {
            return response()->json(['success' => false, 'message' => 'Item not found'], 404);
        }

        $records = [];

        // 1. Inward: Purchases
        if ($flow === 'inward' || $flow === 'all' || $flow === 'closing') {
            $purs = DB::table('purchase_invoice_items')
                ->join('purchase_invoices', 'purchase_invoice_items.purchase_invoice_id', '=', 'purchase_invoices.id')
                ->leftJoin('suppliers', 'purchase_invoices.supplier_id', '=', 'suppliers.id')
                ->leftJoin('branches', 'purchase_invoices.branch_id', '=', 'branches.id')
                ->where('purchase_invoice_items.item_id', $itemId)
                ->whereDate('purchase_invoices.invoice_date', '>=', $from)
                ->whereDate('purchase_invoices.invoice_date', '<=', $to)
                ->where('purchase_invoices.status', '!=', 'Cancelled')
                ->when($branchId, fn ($q) => $q->where('purchase_invoices.branch_id', $branchId))
                ->selectRaw('purchase_invoices.invoice_date as trans_date, purchase_invoices.invoice_number as doc_no, purchase_invoices.supplier_inv_no as supplier_inv_no, "Purchase (Inward)" as trans_type, purchase_invoice_items.qty as qty, COALESCE(purchase_invoice_items.free_qty, 0) as free_qty, (purchase_invoice_items.qty + COALESCE(purchase_invoice_items.free_qty, 0)) as total_qty, COALESCE(suppliers.name, "Vendor") as party_name, COALESCE(branches.name, "-") as branch_name, purchase_invoices.id as doc_id, "purchase" as doc_kind')
                ->get();
            foreach ($purs as $p) {
                $freeQty = (float) ($p->free_qty ?? 0);
                $totalQty = (float) ($p->total_qty ?? $p->qty);
                $transType = $p->trans_type;
                if ($freeQty > 0) {
                    $transType .= ' (' . rtrim(rtrim(number_format((float) $p->qty, 2), '0'), '.') . ' + ' . rtrim(rtrim(number_format($freeQty, 2), '0'), '.') . ' Free)';
                }
                $suppInvNo = ! empty($p->supplier_inv_no) ? trim((string) $p->supplier_inv_no) : '';
                $docDisplay = $p->doc_no . ($suppInvNo !== '' ? (' - ' . $suppInvNo . '(Supplier Inv No)') : '');
                $records[] = [
                    'date' => Carbon::parse($p->trans_date)->format('d M Y'),
                    'raw_date' => $p->trans_date,
                    'doc_no' => $docDisplay,
                    'doc_id' => $p->doc_id ?? null,
                    'doc_kind' => $p->doc_kind ?? 'purchase',
                    'trans_type' => $transType,
                    'qty' => $totalQty,
                    'qty_formatted' => '+' . number_format($totalQty),
                    'party' => $p->party_name,
                    'branch' => $p->branch_name,
                    'class' => 'text-success font-weight-bold',
                ];
            }

            // Sales Returns (Inward)
            $srs = DB::table('sales_return_items')
                ->join('sales_returns', 'sales_return_items.sales_return_id', '=', 'sales_returns.id')
                ->leftJoin('customers', 'sales_returns.customer_id', '=', 'customers.id')
                ->leftJoin('branches', 'sales_returns.branch_id', '=', 'branches.id')
                ->where('sales_return_items.item_id', $itemId)
                ->whereDate('sales_returns.return_date', '>=', $from)
                ->whereDate('sales_returns.return_date', '<=', $to)
                ->where('sales_returns.status', '!=', 'Cancelled')
                ->when($branchId, fn ($q) => $q->where('sales_returns.branch_id', $branchId))
                ->selectRaw('sales_returns.return_date as trans_date, sales_returns.return_number as doc_no, "Sales Return (Inward)" as trans_type, sales_return_items.qty as qty, COALESCE(customers.name, "Walk-in") as party_name, COALESCE(branches.name, "-") as branch_name')
                ->get();
            foreach ($srs as $sr) {
                $records[] = [
                    'date' => Carbon::parse($sr->trans_date)->format('d M Y'),
                    'raw_date' => $sr->trans_date,
                    'doc_no' => $sr->doc_no,
                    'trans_type' => $sr->trans_type,
                    'qty' => (float) $sr->qty,
                    'qty_formatted' => '+' . number_format((float) $sr->qty),
                    'party' => $sr->party_name,
                    'branch' => $sr->branch_name,
                    'class' => 'text-success font-weight-bold',
                ];
            }

            // Transfers In
            $tis = DB::table('stock_transfer_items')
                ->join('stock_transfers', 'stock_transfer_items.stock_transfer_id', '=', 'stock_transfers.id')
                ->leftJoin('branches as from_b', 'stock_transfers.from_branch_id', '=', 'from_b.id')
                ->leftJoin('branches as to_b', 'stock_transfers.to_branch_id', '=', 'to_b.id')
                ->where('stock_transfer_items.item_id', $itemId)
                ->whereDate('stock_transfers.transfer_date', '>=', $from)
                ->whereDate('stock_transfers.transfer_date', '<=', $to)
                ->where('stock_transfers.status', '!=', 'Cancelled')
                ->when($branchId, fn ($q) => $q->where('stock_transfers.to_branch_id', $branchId))
                ->selectRaw('stock_transfers.transfer_date as trans_date, stock_transfers.transfer_number as doc_no, "Transfer In" as trans_type, COALESCE(stock_transfer_items.received_qty, stock_transfer_items.qty) as qty, from_b.name as from_branch_name, COALESCE(to_b.name, "-") as branch_name')
                ->get();
            foreach ($tis as $ti) {
                $partyName = 'From ' . ($ti->from_branch_name ?: 'Branch');
                $records[] = [
                    'date' => Carbon::parse($ti->trans_date)->format('d M Y'),
                    'raw_date' => $ti->trans_date,
                    'doc_no' => $ti->doc_no,
                    'trans_type' => $ti->trans_type,
                    'qty' => (float) $ti->qty,
                    'qty_formatted' => '+' . number_format((float) $ti->qty),
                    'party' => $partyName,
                    'branch' => $ti->branch_name,
                    'class' => 'text-success font-weight-bold',
                ];
            }

            // Positive Adjustments
            $pas = DB::table('stock_update_items')
                ->join('stock_updates', 'stock_update_items.stock_update_id', '=', 'stock_updates.id')
                ->leftJoin('branches', 'stock_updates.branch_id', '=', 'branches.id')
                ->where('stock_update_items.item_id', $itemId)
                ->where('stock_update_items.delta_qty', '>', 0)
                ->whereDate('stock_updates.entry_date', '>=', $from)
                ->whereDate('stock_updates.entry_date', '<=', $to)
                ->where('stock_updates.status', '!=', 'Rejected')
                ->when($branchId, fn ($q) => $q->where('stock_updates.branch_id', $branchId))
                ->selectRaw('stock_updates.entry_date as trans_date, stock_updates.update_number as doc_no, "Positive Stock Adjustment" as trans_type, stock_update_items.delta_qty as qty, COALESCE(stock_updates.remarks, "Stock Audit") as party_name, COALESCE(branches.name, "-") as branch_name')
                ->get();
            foreach ($pas as $pa) {
                $records[] = [
                    'date' => Carbon::parse($pa->trans_date)->format('d M Y'),
                    'raw_date' => $pa->trans_date,
                    'doc_no' => $pa->doc_no,
                    'trans_type' => $pa->trans_type,
                    'qty' => (float) $pa->qty,
                    'qty_formatted' => '+' . number_format((float) $pa->qty),
                    'party' => $pa->party_name,
                    'branch' => $pa->branch_name,
                    'class' => 'text-success font-weight-bold',
                ];
            }

            // Opening Stocks (within period)
            $ops = DB::table('opening_stock_items')
                ->join('opening_stocks', 'opening_stock_items.opening_stock_id', '=', 'opening_stocks.id')
                ->leftJoin('branches', 'opening_stocks.branch_id', '=', 'branches.id')
                ->where('opening_stock_items.item_id', $itemId)
                ->whereDate('opening_stocks.entry_date', '>=', $from)
                ->whereDate('opening_stocks.entry_date', '<=', $to)
                ->when($branchId, fn ($q) => $q->where('opening_stocks.branch_id', $branchId))
                ->selectRaw('opening_stocks.entry_date as trans_date, opening_stocks.entry_number as doc_no, "Opening Stock Initial" as trans_type, opening_stock_items.qty as qty, "Opening Balance Setup" as party_name, COALESCE(branches.name, "-") as branch_name')
                ->get();
            foreach ($ops as $op) {
                $records[] = [
                    'date' => Carbon::parse($op->trans_date)->format('d M Y'),
                    'raw_date' => $op->trans_date,
                    'doc_no' => $op->doc_no,
                    'trans_type' => $op->trans_type,
                    'qty' => (float) $op->qty,
                    'qty_formatted' => '+' . number_format((float) $op->qty),
                    'party' => $op->party_name,
                    'branch' => $op->branch_name,
                    'class' => 'text-success font-weight-bold',
                ];
            }
        }

        // 2. Outward: Sales, Purchase Returns, Transfers Out, Negative Adjustments, Damages
        if ($flow === 'outward' || $flow === 'all' || $flow === 'closing') {
            // Sales
            $sbs = DB::table('sales_bill_items')
                ->join('sales_bills', 'sales_bill_items.sales_bill_id', '=', 'sales_bills.id')
                ->leftJoin('customers', 'sales_bills.customer_id', '=', 'customers.id')
                ->leftJoin('branches', 'sales_bills.branch_id', '=', 'branches.id')
                ->where('sales_bill_items.item_id', $itemId)
                ->whereDate('sales_bills.bill_date', '>=', $from)
                ->whereDate('sales_bills.bill_date', '<=', $to)
                ->where('sales_bills.status', '!=', 'Cancelled')
                ->when($branchId, fn ($q) => $q->where('sales_bills.branch_id', $branchId))
                ->selectRaw('sales_bills.bill_date as trans_date, sales_bills.bill_number as doc_no, "Sale" as trans_type, sales_bill_items.qty as qty, COALESCE(customers.name, "Walk-in Customer") as party_name, COALESCE(branches.name, "-") as branch_name')
                ->get();
            foreach ($sbs as $sb) {
                $records[] = [
                    'date' => Carbon::parse($sb->trans_date)->format('d M Y'),
                    'raw_date' => $sb->trans_date,
                    'doc_no' => $sb->doc_no,
                    'trans_type' => $sb->trans_type,
                    'qty' => -1 * (float) $sb->qty,
                    'qty_formatted' => '-' . number_format((float) $sb->qty),
                    'party' => $sb->party_name,
                    'branch' => $sb->branch_name,
                    'class' => 'text-danger font-weight-bold',
                ];
            }

            // Purchase Returns
            $prs = DB::table('purchase_return_items')
                ->join('purchase_returns', 'purchase_return_items.purchase_return_id', '=', 'purchase_returns.id')
                ->leftJoin('suppliers', 'purchase_returns.supplier_id', '=', 'suppliers.id')
                ->leftJoin('branches', 'purchase_returns.branch_id', '=', 'branches.id')
                ->where('purchase_return_items.item_id', $itemId)
                ->whereDate('purchase_returns.return_date', '>=', $from)
                ->whereDate('purchase_returns.return_date', '<=', $to)
                ->where('purchase_returns.status', '!=', 'Cancelled')
                ->when($branchId, fn ($q) => $q->where('purchase_returns.branch_id', $branchId))
                ->selectRaw('purchase_returns.return_date as trans_date, purchase_returns.return_number as doc_no, "Purchase Return" as trans_type, purchase_return_items.qty as qty, COALESCE(suppliers.name, "Vendor") as party_name, COALESCE(branches.name, "-") as branch_name')
                ->get();
            foreach ($prs as $pr) {
                $records[] = [
                    'date' => Carbon::parse($pr->trans_date)->format('d M Y'),
                    'raw_date' => $pr->trans_date,
                    'doc_no' => $pr->doc_no,
                    'trans_type' => $pr->trans_type,
                    'qty' => -1 * (float) $pr->qty,
                    'qty_formatted' => '-' . number_format((float) $pr->qty),
                    'party' => $pr->party_name,
                    'branch' => $pr->branch_name,
                    'class' => 'text-danger font-weight-bold',
                ];
            }

            // Transfers Out
            $tos = DB::table('stock_transfer_items')
                ->join('stock_transfers', 'stock_transfer_items.stock_transfer_id', '=', 'stock_transfers.id')
                ->leftJoin('branches as from_b', 'stock_transfers.from_branch_id', '=', 'from_b.id')
                ->leftJoin('branches as to_b', 'stock_transfers.to_branch_id', '=', 'to_b.id')
                ->where('stock_transfer_items.item_id', $itemId)
                ->whereDate('stock_transfers.transfer_date', '>=', $from)
                ->whereDate('stock_transfers.transfer_date', '<=', $to)
                ->where('stock_transfers.status', '!=', 'Cancelled')
                ->when($branchId, fn ($q) => $q->where('stock_transfers.from_branch_id', $branchId))
                ->selectRaw('stock_transfers.transfer_date as trans_date, stock_transfers.transfer_number as doc_no, "Transfer Out" as trans_type, stock_transfer_items.qty as qty, to_b.name as to_branch_name, COALESCE(from_b.name, "-") as branch_name')
                ->get();
            foreach ($tos as $toRecord) {
                $partyName = 'To ' . ($toRecord->to_branch_name ?: 'Branch');
                $records[] = [
                    'date' => Carbon::parse($toRecord->trans_date)->format('d M Y'),
                    'raw_date' => $toRecord->trans_date,
                    'doc_no' => $toRecord->doc_no,
                    'trans_type' => $toRecord->trans_type,
                    'qty' => -1 * (float) $toRecord->qty,
                    'qty_formatted' => '-' . number_format((float) $toRecord->qty),
                    'party' => $partyName,
                    'branch' => $toRecord->branch_name,
                    'class' => 'text-danger font-weight-bold',
                ];
            }

            // Negative Adjustments
            $nas = DB::table('stock_update_items')
                ->join('stock_updates', 'stock_update_items.stock_update_id', '=', 'stock_updates.id')
                ->leftJoin('branches', 'stock_updates.branch_id', '=', 'branches.id')
                ->where('stock_update_items.item_id', $itemId)
                ->where('stock_update_items.delta_qty', '<', 0)
                ->whereDate('stock_updates.entry_date', '>=', $from)
                ->whereDate('stock_updates.entry_date', '<=', $to)
                ->where('stock_updates.status', '!=', 'Rejected')
                ->when($branchId, fn ($q) => $q->where('stock_updates.branch_id', $branchId))
                ->selectRaw('stock_updates.entry_date as trans_date, stock_updates.update_number as doc_no, "Negative Stock Adjustment" as trans_type, ABS(stock_update_items.delta_qty) as qty, COALESCE(stock_updates.remarks, "Stock Discrepancy") as party_name, COALESCE(branches.name, "-") as branch_name')
                ->get();
            foreach ($nas as $na) {
                $records[] = [
                    'date' => Carbon::parse($na->trans_date)->format('d M Y'),
                    'raw_date' => $na->trans_date,
                    'doc_no' => $na->doc_no,
                    'trans_type' => $na->trans_type,
                    'qty' => -1 * (float) $na->qty,
                    'qty_formatted' => '-' . number_format((float) $na->qty),
                    'party' => $na->party_name,
                    'branch' => $na->branch_name,
                    'class' => 'text-danger font-weight-bold',
                ];
            }

            // Damage / Expiry Write-offs
            $dms = DB::table('damage_stock_items')
                ->join('damage_stocks', 'damage_stock_items.damage_stock_id', '=', 'damage_stocks.id')
                ->leftJoin('branches', 'damage_stocks.branch_id', '=', 'branches.id')
                ->where('damage_stock_items.item_id', $itemId)
                ->whereDate('damage_stocks.entry_date', '>=', $from)
                ->whereDate('damage_stocks.entry_date', '<=', $to)
                ->where('damage_stocks.status', '!=', 'Cancelled')
                ->when($branchId, fn ($q) => $q->where('damage_stocks.branch_id', $branchId))
                ->selectRaw('damage_stocks.entry_date as trans_date, damage_stocks.damage_number as doc_no, CONCAT(COALESCE(damage_stocks.wastage_type, "Damage"), " Write-off") as trans_type, damage_stock_items.qty as qty, COALESCE(damage_stocks.remarks, "Damaged stock") as party_name, COALESCE(branches.name, "-") as branch_name')
                ->get();
            foreach ($dms as $dm) {
                $records[] = [
                    'date' => Carbon::parse($dm->trans_date)->format('d M Y'),
                    'raw_date' => $dm->trans_date,
                    'doc_no' => $dm->doc_no,
                    'trans_type' => $dm->trans_type,
                    'qty' => -1 * (float) $dm->qty,
                    'qty_formatted' => '-' . number_format((float) $dm->qty),
                    'party' => $dm->party_name,
                    'branch' => $dm->branch_name,
                    'class' => 'text-danger font-weight-bold',
                ];
            }
        }

        // Sort descending by raw_date
        usort($records, fn ($a, $b) => strcmp($b['raw_date'], $a['raw_date']));

        $netQty = array_sum(array_column($records, 'qty'));

        return response()->json([
            'success' => true,
            'item_id' => $itemId,
            'item_name' => $item->name,
            'item_code' => $item->item_code,
            'brand' => $item->brand?->name ?? '-',
            'flow' => $flow,
            'flow_title' => match ($flow) {
                'inward' => 'Inward Transactions (+)',
                'outward' => 'Outward Transactions (-)',
                'opening' => 'Opening Count & Setup',
                default => 'Complete Stock Ledger Movement',
            },
            'period' => Carbon::parse($from)->format('d M Y') . ' to ' . Carbon::parse($to)->format('d M Y'),
            'net_qty' => $netQty,
            'records' => $records,
            'count' => count($records),
        ]);
    }

    public function renderGenericReport(Request $request, string $module, DynamicReportService $reportService)
    {
        $branches = $this->getBranchesForUser();
        [$from, $to, $branchId] = $this->dateAndBranchFilter($request);
        $request->merge(['branch_id' => $branchId ?: 'all']);
        $search = $request->input('search');

        $isExport = in_array(strtolower((string) $request->input('export', $request->query('export', ''))), ['excel', 'xlsx', 'csv']);
        $this->checkReportAccess($module, $isExport ? 'export' : 'view');
        if ($isExport) {
            @ini_set('memory_limit', '512M');
            @ini_set('max_execution_time', '300');
            $request->merge(['per_page' => 100000, 'page' => 1]);
        }

        $reportData = $reportService->generate($request, $module);

        if ($isExport) {
            $title = $reportData['title'] ?? ucfirst(str_replace('-', ' ', $module));
            $filename = Str::slug($title).'_'.($from ?: now()->format('Y-m-d')).'.xlsx';
            $columns = $reportData['columns'] ?? [];
            $hasHash = ($columns[0] ?? null) === '#';
            $exportColumns = array_values(array_filter($columns, fn ($c) => $c !== '#' && $c !== 'Action' && ! empty($c)));
            $rows = $reportData['rows'] ?? [];

            $exportRows = [];
            $numericColIndexes = [];
            if ($module === 'closing-stock') {
                foreach ($exportColumns as $idx => $cName) {
                    if (in_array($cName, ['Closing Stock', 'Net Cost', 'Valuation Amount (Excl. GST)', 'MRP'], true)) {
                        $numericColIndexes[$idx] = $cName;
                    }
                }
            }

            foreach ($rows as $r) {
                $cells = is_array($r) ? ($r['cells'] ?? []) : (is_object($r) ? ($r->cells ?? []) : []);
                $rowClean = [];
                $colPos = 0;
                foreach ($columns as $cIdx => $colName) {
                    if ($colName === '#' || $colName === 'Action') {
                        continue;
                    }
                    $cellIdx = $hasHash ? ($cIdx - 1) : $cIdx;
                    $val = $cells[$cellIdx] ?? '';
                    $valClean = trim(html_entity_decode(strip_tags((string) $val), ENT_QUOTES, 'UTF-8'));
                    if (isset($numericColIndexes[$colPos])) {
                        $numStr = str_replace([',', '₹', ' '], '', $valClean);
                        $valClean = is_numeric($numStr) ? (float) $numStr : $valClean;
                    }
                    $rowClean[] = $valClean;
                    $colPos++;
                }
                $exportRows[] = $rowClean;
            }

            if ($module === 'closing-stock' && isset($reportData['closing_stock_totals']['grand'])) {
                $grand = $reportData['closing_stock_totals']['grand'];
                $totalRow = array_fill(0, count($exportColumns), '');
                $totalRow[0] = 'Total';
                foreach ($exportColumns as $idx => $cName) {
                    if ($cName === 'Closing Stock') {
                        $totalRow[$idx] = round((float) $grand['qty'], 3);
                    } elseif ($cName === 'Valuation Amount (Excl. GST)') {
                        $totalRow[$idx] = round((float) $grand['valuation'], 2);
                    }
                }
                $exportRows[] = $totalRow;
            }

            return $this->exportQueryOrData(
                $exportRows,
                array_combine($exportColumns, array_keys($exportColumns)),
                $filename,
                null,
                $request->query('export') === 'csv' ? 'csv' : 'excel'
            );
        }

        return view('reports.generic-report', array_merge($reportData, [
            'module' => $module,
            'branches' => $branches,
            'from' => $from,
            'to' => $to,
            'branchId' => $branchId,
            'search' => $search,
        ]));
    }

    /**
     * GST Sales Taxwise — real .xlsx export, one POSTED sales bill per row,
     * 0%/5%/18% taxable + IGST/CGST/SGST breakup as columns. See
     * docs/GST-SALES-TAXWISE-EXPORT.md for the full spec/decisions.
     * Respects the same from/to/branch_id/search filters as the on-screen
     * report (built via the shared dateAndBranchFilter()/resolveBranchId()).
     */
    public function exportGstSalesTaxwise(Request $request)
    {
        [$from, $to, $branchId] = $this->dateAndBranchFilter($request);
        $search = $request->input('search');

        $filename = 'gst-sales-taxwise_'.$from.'_to_'.$to.'.xlsx';

        return Excel::download(
            new GstSalesTaxwiseExport($from, $to, $branchId, $search ?: null),
            $filename
        );
    }

    /**
     * GST Purchase Summary — invoice-wise real .xlsx export, one POSTED
     * purchase invoice per row. Separate from gstPurchaseSummary() above,
     * which remains the existing HSN-wise summary view. See
     * docs/GST-PURCHASE-SUMMARY-EXPORT.md for the full spec/decisions.
     * Respects the same from/to/branch_id filters as the on-screen report.
     */
    public function exportGstPurchaseSummary(Request $request)
    {
        [$from, $to, $branchId] = $this->dateAndBranchFilter($request);

        $filename = 'gst-purchase-summary_'.$from.'_to_'.$to.'.xlsx';

        return Excel::download(
            new GstPurchaseSummaryInvoiceWiseExport($from, $to, $branchId),
            $filename
        );
    }

    private function isGlobalAdmin(): bool
    {
        $user = auth()->user();
        if (! $user) {
            return true;
        }

        if ($user->email === 'admin@urbanpos.com'
            || $user->branch_id === null
            || $user->hasRole(['Owner', 'Admin', 'Super Admin', 'Administrator', 'Manager'])
            || $user->can('reports.view')
            || $user->can('reports-sales.view')) {
            return true;
        }

        return false;
    }

    private function getBranchesForUser(): Collection
    {
        $user = auth()->user();
        if (! $this->isGlobalAdmin() && $user && $user->branch_id) {
            return Branch::where('id', $user->branch_id)->pluck('name', 'id');
        }

        return Branch::orderBy('name')->pluck('name', 'id');
    }

    private function resolveBranchId(Request $request): ?int
    {
        $user = auth()->user();
        if (! $this->isGlobalAdmin() && $user && $user->branch_id) {
            return (int) $user->branch_id;
        }

        if ($request->has('branch_id')) {
            $val = $request->input('branch_id');
            if ($val === 'all' || empty($val) || $val === '0') {
                return null;
            }

            return (int) $val;
        }

        $sessionBranch = session('active_branch_id');
        if ($sessionBranch && $sessionBranch !== 'all' && is_numeric($sessionBranch)) {
            return (int) $sessionBranch;
        }

        return null;
    }

    private function dateAndBranchFilter(Request $request): array
    {
        $rawFrom = $request->input('from');
        $rawTo = $request->input('to');
        try {
            $from = $rawFrom ? Carbon::parse($rawFrom)->format('Y-m-d') : now()->startOfMonth()->format('Y-m-d');
        } catch (\Exception $e) {
            $from = now()->startOfMonth()->format('Y-m-d');
        }
        try {
            $to = $rawTo ? Carbon::parse($rawTo)->format('Y-m-d') : now()->format('Y-m-d');
        } catch (\Exception $e) {
            $to = now()->format('Y-m-d');
        }
        $branchId = $this->resolveBranchId($request);

        return [$from, $to, $branchId];
    }

    /**
     * Stream query results directly to CSV download for full dataset export.
     */
    protected function exportQueryToCsv($query, array $columns, string $filename, ?callable $rowMapper = null): StreamedResponse
    {
        $headers = [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
            'Pragma' => 'no-cache',
            'Cache-Control' => 'must-revalidate, post-check=0, pre-check=0',
            'Expires' => '0',
        ];

        return response()->stream(function () use ($query, $columns, $rowMapper) {
            $handle = fopen('php://output', 'w');
            // Write UTF-8 BOM for Excel compatibility
            fwrite($handle, "\xEF\xBB\xBF");

            // Header row
            $headerLabels = array_map(function ($val, $key) {
                return is_string($key) ? $key : $val;
            }, array_values($columns), array_keys($columns));
            fputcsv($handle, $headerLabels);

            // Stream rows in chunks of 500
            $query->chunk(500, function ($rows) use ($handle, $columns, $rowMapper) {
                foreach ($rows as $item) {
                    if ($rowMapper !== null) {
                        $mapped = $rowMapper($item);
                        if (is_array($mapped) && isset($mapped[0]) && is_array($mapped[0])) {
                            foreach ($mapped as $subRow) {
                                fputcsv($handle, $subRow);
                            }
                        } elseif (is_array($mapped)) {
                            fputcsv($handle, $mapped);
                        }
                    } else {
                        $line = [];
                        foreach ($columns as $header => $extractor) {
                            if (is_callable($extractor)) {
                                $line[] = $extractor($item);
                            } else {
                                $line[] = data_get($item, $extractor, '');
                            }
                        }
                        fputcsv($handle, $line);
                    }
                }
            });

            fclose($handle);
        }, 200, $headers);
    }

    /**
     * Export query results to Excel (.xlsx) or CSV based on format requested.
     */
    protected function exportQueryOrData($source, array $columns, string $filename, ?callable $rowMapper = null, string $format = 'excel')
    {
        $headerLabels = array_map(function ($val, $key) {
            return is_string($key) ? $key : $val;
        }, array_values($columns), array_keys($columns));

        if ($format === 'csv') {
            $csvFilename = str_ends_with($filename, '.csv') ? $filename : (preg_replace('/\.(xlsx|xls)$/i', '', $filename).'.csv');
            if (is_array($source) || $source instanceof Collection) {
                return response()->stream(function () use ($source, $columns, $headerLabels, $rowMapper) {
                    $handle = fopen('php://output', 'w');
                    fwrite($handle, "\xEF\xBB\xBF");
                    fputcsv($handle, $headerLabels);
                    foreach ($source as $item) {
                        if ($rowMapper !== null) {
                            $mapped = $rowMapper($item);
                            if (is_array($mapped) && isset($mapped[0]) && is_array($mapped[0])) {
                                foreach ($mapped as $subRow) {
                                    fputcsv($handle, $subRow);
                                }
                            } elseif (is_array($mapped)) {
                                fputcsv($handle, $mapped);
                            }
                        } else {
                            $line = [];
                            foreach ($columns as $header => $extractor) {
                                $line[] = is_callable($extractor) ? $extractor($item) : data_get($item, $extractor, '');
                            }
                            fputcsv($handle, $line);
                        }
                    }
                    fclose($handle);
                }, 200, [
                    'Content-Type' => 'text/csv; charset=UTF-8',
                    'Content-Disposition' => "attachment; filename=\"{$csvFilename}\"",
                    'Pragma' => 'no-cache',
                    'Cache-Control' => 'must-revalidate, post-check=0, pre-check=0',
                    'Expires' => '0',
                ]);
            }

            return $this->exportQueryToCsv($source, $columns, $csvFilename, $rowMapper);
        }

        // Export as real Excel (.xlsx)
        $xlsxFilename = str_ends_with($filename, '.xlsx') ? $filename : (preg_replace('/\.(csv|xls)$/i', '', $filename).'.xlsx');
        $rows = [];

        if (is_array($source) || $source instanceof Collection) {
            foreach ($source as $item) {
                if ($rowMapper !== null) {
                    $mapped = $rowMapper($item);
                    if (is_array($mapped) && isset($mapped[0]) && is_array($mapped[0])) {
                        foreach ($mapped as $subRow) {
                            $rows[] = $subRow;
                        }
                    } elseif (is_array($mapped)) {
                        $rows[] = $mapped;
                    }
                } else {
                    $line = [];
                    foreach ($columns as $header => $extractor) {
                        $line[] = is_callable($extractor) ? $extractor($item) : data_get($item, $extractor, '');
                    }
                    $rows[] = $line;
                }
            }
        } else {
            // Eloquent / Query Builder: chunk for memory efficiency
            $source->chunk(500, function ($chunk) use (&$rows, $columns, $rowMapper) {
                foreach ($chunk as $item) {
                    if ($rowMapper !== null) {
                        $mapped = $rowMapper($item);
                        if (is_array($mapped) && isset($mapped[0]) && is_array($mapped[0])) {
                            foreach ($mapped as $subRow) {
                                $rows[] = $subRow;
                            }
                        } elseif (is_array($mapped)) {
                            $rows[] = $mapped;
                        }
                    } else {
                        $line = [];
                        foreach ($columns as $header => $extractor) {
                            $line[] = is_callable($extractor) ? $extractor($item) : data_get($item, $extractor, '');
                        }
                        $rows[] = $line;
                    }
                }
            });
        }

        return Excel::download(
            new GenericReportExport($rows, $headerLabels),
            $xlsxFilename
        );
    }
}
