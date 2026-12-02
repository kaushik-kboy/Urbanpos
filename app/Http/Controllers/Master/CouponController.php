<?php

namespace App\Http\Controllers\Master;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Brand;
use App\Models\Coupon;
use App\Models\CouponTarget;
use App\Models\Customer;
use App\Models\CustomerCategory;
use App\Models\CustomerCoupon;
use App\Models\Item;
use App\Models\ItemCategoryValue;
use App\Services\Coupons\CouponService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class CouponController extends Controller
{
    public function __construct(private CouponService $couponService)
    {
    }

    public function index(Request $request)
    {
        $search = trim((string) $request->input('search'));
        $branchId = $request->input('branch_id');

        $coupons = Coupon::query()
            ->with('branch')
            ->withCount([
                'customerCoupons as issued_count',
                'customerCoupons as used_count' => fn ($q) => $q->where('status', 'used'),
            ])
            ->when($search !== '', fn ($q) => $q->where('name', 'like', "%{$search}%")->orWhere('code_prefix', 'like', "%{$search}%"))
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->latest('id')
            ->paginate(20)
            ->withQueryString();

        $branches = Branch::where('status', true)->orderBy('name')->pluck('name', 'id');

        return view('master.coupons.index', compact('coupons', 'search', 'branches', 'branchId'));
    }

    public function create()
    {
        return view('master.coupons.create', $this->formData());
    }

    public function store(Request $request)
    {
        $data = $this->validateCoupon($request);

        DB::transaction(function () use ($data, $request) {
            $coupon = Coupon::create($data + ['created_by' => auth()->id()]);
            $this->syncTargets($coupon, $request);
        });

        return redirect()->route('master.coupons.index')->with('status', 'Coupon campaign created successfully.');
    }

    public function edit(Coupon $coupon)
    {
        $coupon->load('targets');

        return view('master.coupons.edit', array_merge(['coupon' => $coupon], $this->formData($coupon)));
    }

    public function update(Request $request, Coupon $coupon)
    {
        $data = $this->validateCoupon($request);

        DB::transaction(function () use ($coupon, $data, $request) {
            $coupon->update($data);
            $this->syncTargets($coupon, $request);
        });

        return redirect()->route('master.coupons.index')->with('status', 'Coupon campaign updated successfully.');
    }

    public function destroy(Coupon $coupon)
    {
        $coupon->update(['is_active' => false]);

        return redirect()->route('master.coupons.index')->with('status', 'Coupon campaign deactivated.');
    }

    public function issueForm(Coupon $coupon)
    {
        $categories = CustomerCategory::orderBy('name')->get(['id', 'name']);
        $recentIssued = CustomerCoupon::with('customer')
            ->where('coupon_id', $coupon->id)
            ->latest('id')
            ->limit(30)
            ->get();

        return view('master.coupons.issue', compact('coupon', 'categories', 'recentIssued'));
    }

    public function issue(Request $request, Coupon $coupon)
    {
        $validated = $request->validate([
            'customer_ids' => ['nullable', 'array'],
            'customer_ids.*' => ['integer', 'exists:customers,id'],
            'customer_category_id' => ['nullable', 'integer', 'exists:customer_categories,id'],
            'send_whatsapp' => ['nullable', 'boolean'],
        ]);

        $customers = collect();
        if (! empty($validated['customer_ids'])) {
            $customers = Customer::whereIn('id', $validated['customer_ids'])
                ->where('exclude_from_rewards', false)
                ->get();
        } elseif (! empty($validated['customer_category_id'])) {
            $customers = Customer::where('customer_category_id', $validated['customer_category_id'])
                ->where('status', true)
                ->where('exclude_from_rewards', false)
                ->limit(500)
                ->get();
        }

        if ($customers->isEmpty()) {
            return back()->withErrors(['customer_ids' => 'Please select at least one eligible customer (not excluded from rewards).']);
        }

        $sendWa = $request->boolean('send_whatsapp', true);
        $issued = 0;
        $waSent = 0;

        foreach ($customers as $cust) {
            $cc = $this->couponService->issueToCustomer($coupon, $cust);
            $issued++;
            if ($sendWa) {
                $res = $this->couponService->sendCouponWhatsApp($cc);
                if ($res['success'] ?? false) {
                    $waSent++;
                }
            }
        }

        $msg = "Issued {$issued} coupon(s) successfully.";
        if ($sendWa) {
            $msg .= " WhatsApp sent to {$waSent} customer(s).";
        }

        return redirect()->route('master.coupons.issue-form', $coupon)->with('status', $msg);
    }

    private function validateCoupon(Request $request): array
    {
        $validated = $request->validate([
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'name' => ['required', 'string', 'max:255'],
            'code_prefix' => ['required', 'string', 'max:32'],
            'scope' => ['required', Rule::in(['bill', 'item', 'brand', 'category'])],
            'discount_type' => ['required', Rule::in(['flat', 'percent'])],
            'discount_value' => ['required', 'numeric', 'min:0.01'],
            'max_discount_cap' => ['nullable', 'numeric', 'min:0'],
            'min_bill_amount' => ['nullable', 'numeric', 'min:0'],
            'channel' => ['required', Rule::in(['retail', 'spa', 'both'])],
            'trigger_type' => ['required', Rule::in(['manual', 'first_visit', 'second_visit', 'spa_cross_sell', 'followup_cycle', 'inactive_winback', 'pet_birthday'])],
            'trigger_min_bill' => ['nullable', 'numeric', 'min:0'],
            'target_followup_days' => ['nullable', 'integer', 'min:1', 'max:365'],
            'valid_days' => ['required', 'integer', 'min:1', 'max:365'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after_or_equal:starts_at'],
            'whatsapp_template' => ['nullable', 'string', 'max:1000'],
        ]);

        $validated['min_bill_amount'] = (float) ($validated['min_bill_amount'] ?? 0);
        $validated['allow_with_loyalty'] = $request->boolean('allow_with_loyalty');
        $validated['is_active'] = $request->boolean('is_active', true);

        return $validated;
    }

    private function syncTargets(Coupon $coupon, Request $request): void
    {
        $coupon->targets()->delete();

        $scope = $coupon->scope;
        if ($scope === 'item') {
            foreach ((array) $request->input('included_item_ids', []) as $id) {
                CouponTarget::create(['coupon_id' => $coupon->id, 'target_type' => 'item', 'target_id' => (int) $id, 'is_excluded' => false]);
            }
        } elseif ($scope === 'brand') {
            foreach ((array) $request->input('included_brand_ids', []) as $id) {
                CouponTarget::create(['coupon_id' => $coupon->id, 'target_type' => 'brand', 'target_id' => (int) $id, 'is_excluded' => false]);
            }
        } elseif ($scope === 'category') {
            foreach ((array) $request->input('included_category_ids', []) as $id) {
                CouponTarget::create(['coupon_id' => $coupon->id, 'target_type' => 'category', 'target_id' => (int) $id, 'is_excluded' => false]);
            }
        }

        foreach ((array) $request->input('excluded_item_ids', []) as $id) {
            CouponTarget::create(['coupon_id' => $coupon->id, 'target_type' => 'item', 'target_id' => (int) $id, 'is_excluded' => true]);
        }
        foreach ((array) $request->input('excluded_brand_ids', []) as $id) {
            CouponTarget::create(['coupon_id' => $coupon->id, 'target_type' => 'brand', 'target_id' => (int) $id, 'is_excluded' => true]);
        }
    }

    private function formData(?Coupon $coupon = null): array
    {
        return [
            'branches' => Branch::where('status', true)->orderBy('name')->pluck('name', 'id'),
            'brands' => Brand::orderBy('name')->pluck('name', 'id'),
            'categories' => ItemCategoryValue::whereHas('category', fn ($q) => $q->where('name', 'CATEGORY'))->orderBy('name')->pluck('name', 'id'),
            'items' => Item::where('status', true)->orderBy('name')->limit(500)->pluck('name', 'id'),
            'selectedIncludedItems' => $coupon ? $coupon->targets->where('is_excluded', false)->where('target_type', 'item')->pluck('target_id')->all() : [],
            'selectedIncludedBrands' => $coupon ? $coupon->targets->where('is_excluded', false)->where('target_type', 'brand')->pluck('target_id')->all() : [],
            'selectedIncludedCategories' => $coupon ? $coupon->targets->where('is_excluded', false)->where('target_type', 'category')->pluck('target_id')->all() : [],
            'selectedExcludedItems' => $coupon ? $coupon->targets->where('is_excluded', true)->where('target_type', 'item')->pluck('target_id')->all() : [],
            'selectedExcludedBrands' => $coupon ? $coupon->targets->where('is_excluded', true)->where('target_type', 'brand')->pluck('target_id')->all() : [],
        ];
    }
}
