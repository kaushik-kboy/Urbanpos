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
use App\Services\Coupons\ShoppingCategoryService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class CouponController extends Controller
{
    public const TRIGGER_OPTIONS = [
        'manual' => 'Manual / Admin Issue Only',
        'first_visit' => '1st Visit (After 1st Bill → Welcome / Next Visit)',
        'second_visit' => '2nd Visit (After 2nd Bill → Comeback Offer)',
        'third_visit' => '3rd Visit (After 3rd Bill → Loyalty / VIP Offer)',
        'pet_birthday' => 'Pet Birthday Wish + Offer',
        'spa_cross_sell' => 'Retail ↔ Pet Spa Cross-Sell',
        'shopping_category' => 'Shopping Category (Follow-Up Band: Green/Yellow/Orange/Red/Black)',
        'followup_cycle' => '30 / 45 Day Refill Cycle',
        'inactive_winback' => '60+ Days Inactive Win-Back',
    ];

    public function __construct(
        private CouponService $couponService,
        private ShoppingCategoryService $shoppingCategoryService
    ) {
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
        $triggerOptions = self::TRIGGER_OPTIONS;
        $shoppingCategoryBands = $this->shoppingCategoryService->getBands();

        return view('master.coupons.index', compact('coupons', 'search', 'branches', 'branchId', 'triggerOptions', 'shoppingCategoryBands'));
    }

    public function create()
    {
        return view('master.coupons.create', $this->formData());
    }

    public function store(Request $request)
    {
        $data = $this->validateCoupon($request);

        $coupon = DB::transaction(function () use ($data, $request) {
            $coupon = Coupon::create($data + ['created_by' => auth()->id()]);
            $this->syncTargets($coupon, $request);

            return $coupon;
        });

        $msg = 'Coupon campaign created successfully.';
        $issueSummary = $this->handleInlineIssue($coupon, $request);
        if ($issueSummary) {
            $msg .= ' '.$issueSummary;
        }

        return redirect()->route('master.coupons.index')->with('status', $msg);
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

        $msg = 'Coupon campaign updated successfully.';
        $issueSummary = $this->handleInlineIssue($coupon->fresh(), $request);
        if ($issueSummary) {
            $msg .= ' '.$issueSummary;
        }

        return redirect()->route('master.coupons.index')->with('status', $msg);
    }

    public function destroy(Coupon $coupon)
    {
        $coupon->update(['is_active' => false]);

        return redirect()->route('master.coupons.index')->with('status', 'Coupon campaign deactivated.');
    }

    public function issueForm(Coupon $coupon)
    {
        $categories = CustomerCategory::orderBy('name')->get(['id', 'name']);
        $shoppingCategoryBands = $this->shoppingCategoryService->getBands();
        $recentIssued = CustomerCoupon::with('customer')
            ->where('coupon_id', $coupon->id)
            ->latest('id')
            ->limit(30)
            ->get();

        return view('master.coupons.issue', compact('coupon', 'categories', 'shoppingCategoryBands', 'recentIssued'));
    }

    public function issue(Request $request, Coupon $coupon)
    {
        $validated = $request->validate([
            'customer_ids' => ['nullable', 'array'],
            'customer_ids.*' => ['integer', 'exists:customers,id'],
            'customer_category_id' => ['nullable', 'integer', 'exists:customer_categories,id'],
            'shopping_categories' => ['nullable', 'array'],
            'shopping_categories.*' => ['string', 'max:50'],
            'send_whatsapp' => ['nullable', 'boolean'],
        ]);

        $customers = $this->resolveCustomersForIssue(
            (array) ($validated['customer_ids'] ?? []),
            ! empty($validated['customer_category_id']) ? (int) $validated['customer_category_id'] : null,
            (array) ($validated['shopping_categories'] ?? []),
            $coupon->branch_id ? (int) $coupon->branch_id : null
        );

        if ($customers->isEmpty()) {
            return back()->withErrors(['customer_ids' => 'Please select at least one eligible customer (not excluded from rewards).']);
        }

        $sendWa = $request->boolean('send_whatsapp', true);
        [$issued, $waSent] = $this->dispatchBatchIssue($coupon, $customers, $sendWa);

        $msg = "Issued {$issued} coupon(s) successfully.";
        if ($sendWa) {
            $msg .= " WhatsApp sent to {$waSent} customer(s).";
        }

        return redirect()->route('master.coupons.issue-form', $coupon)->with('status', $msg);
    }

    /**
     * AJAX customer filter supporting Name/Mobile search, Customer Category, and Follow-Up Shopping Category bands.
     */
    public function searchCustomers(Request $request)
    {
        $q = trim((string) $request->input('q', ''));
        $branchId = $request->filled('branch_id') ? (int) $request->input('branch_id') : null;
        $customerCategoryId = $request->filled('customer_category_id') ? (int) $request->input('customer_category_id') : null;
        $shoppingCategories = $request->input('shopping_categories', []);
        if (is_string($shoppingCategories)) {
            $shoppingCategories = array_filter(array_map('trim', explode(',', $shoppingCategories)));
        }

        if ($request->boolean('refresh')) {
            $this->shoppingCategoryService->getBands(true);
        }

        $states = $this->shoppingCategoryService->getCustomerPurchaseStates(
            branchId: $branchId,
            onlyCategories: (array) $shoppingCategories,
            customerCategoryId: $customerCategoryId,
            search: $q
        );

        $bands = $this->shoppingCategoryService->getBands();
        $total = $states->count();
        $rows = $states->take(200)->map(function (array $entry) use ($bands) {
            /** @var Customer $c */
            $c = $entry['customer'];
            $catKey = $entry['shopping_category'];
            $range = ($catKey && isset($bands[$catKey]['range_label'])) ? $bands[$catKey]['range_label'] : null;

            return [
                'id' => $c->id,
                'name' => $c->name,
                'phone' => $c->phone ?: ($c->mobile ?: '—'),
                'customer_category' => $c->category?->name ?: '—',
                'last_purchase_date' => $entry['last_purchase_date'] ? date('d-m-Y', strtotime($entry['last_purchase_date'])) : 'No bills',
                'days_since' => $entry['days_since'],
                'shopping_category' => $catKey ?: 'New / None',
                'shopping_range' => $range,
                'color' => $entry['color'],
            ];
        })->values();

        return response()->json([
            'total' => $total,
            'showing' => $rows->count(),
            'bands' => array_values($bands),
            'customers' => $rows,
        ]);
    }

    private function handleInlineIssue(Coupon $coupon, Request $request): ?string
    {
        $mode = (string) $request->input('issue_mode', 'none');
        if ($mode === '' || $mode === 'none') {
            return null;
        }

        $customers = match ($mode) {
            'selected' => $this->resolveCustomersForIssue(
                (array) $request->input('issue_customer_ids', []),
                null,
                [],
                $coupon->branch_id ? (int) $coupon->branch_id : null
            ),
            'shopping_category' => $this->resolveCustomersForIssue(
                [],
                null,
                (array) $request->input('issue_shopping_categories', []),
                $coupon->branch_id ? (int) $coupon->branch_id : null
            ),
            'customer_category' => $this->resolveCustomersForIssue(
                [],
                $request->filled('issue_customer_category_id') ? (int) $request->input('issue_customer_category_id') : null,
                [],
                $coupon->branch_id ? (int) $coupon->branch_id : null
            ),
            default => collect(),
        };

        if ($customers->isEmpty()) {
            return 'No eligible customers matched for immediate issue.';
        }

        $sendWa = $request->boolean('issue_send_whatsapp', true);
        [$issued, $waSent] = $this->dispatchBatchIssue($coupon, $customers, $sendWa);

        return $sendWa
            ? "Issued to {$issued} customer(s) & WhatsApp sent to {$waSent}."
            : "Issued to {$issued} customer(s).";
    }

    private function resolveCustomersForIssue(array $customerIds, ?int $customerCategoryId, array $shoppingCategories, ?int $branchId)
    {
        if (! empty($customerIds)) {
            return Customer::whereIn('id', $customerIds)
                ->where('exclude_from_rewards', false)
                ->get();
        }

        $shoppingCategories = array_values(array_filter(array_map('strval', $shoppingCategories)));
        if (! empty($shoppingCategories)) {
            return $this->shoppingCategoryService
                ->getCustomerPurchaseStates(
                    branchId: $branchId,
                    onlyCategories: $shoppingCategories,
                    customerCategoryId: $customerCategoryId
                )
                ->take(500)
                ->map(fn (array $entry) => $entry['customer'])
                ->values();
        }

        if ($customerCategoryId) {
            return Customer::where('customer_category_id', $customerCategoryId)
                ->where('status', true)
                ->where('exclude_from_rewards', false)
                ->when($branchId, fn ($q) => $q->where(fn ($sub) => $sub->whereNull('branch_id')->orWhere('branch_id', $branchId)))
                ->limit(500)
                ->get();
        }

        return collect();
    }

    private function dispatchBatchIssue(Coupon $coupon, $customers, bool $sendWa): array
    {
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

        return [$issued, $waSent];
    }

    private function validateCoupon(Request $request): array
    {
        if ($request->filled('starts_at')) {
            $request->merge(['starts_at' => $this->normalizeDate($request->input('starts_at'))]);
        }
        if ($request->filled('ends_at')) {
            $request->merge(['ends_at' => $this->normalizeDate($request->input('ends_at'))]);
        }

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
            'trigger_type' => ['required', Rule::in(array_keys(self::TRIGGER_OPTIONS))],
            'trigger_min_bill' => ['nullable', 'numeric', 'min:0'],
            'target_followup_days' => ['nullable', 'integer', 'min:1', 'max:365'],
            'target_shopping_categories' => ['nullable', 'array'],
            'target_shopping_categories.*' => ['string', 'max:50'],
            'valid_days' => ['required', 'integer', 'min:1', 'max:365'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after_or_equal:starts_at'],
            'whatsapp_template' => ['nullable', 'string', 'max:1000'],
            'whatsapp_template_name' => ['nullable', 'string', 'max:120'],
        ]);

        $customTemplateName = trim((string) $request->input('whatsapp_template_name_custom', ''));
        if (($validated['whatsapp_template_name'] ?? '') === '__custom__') {
            $validated['whatsapp_template_name'] = $customTemplateName !== '' ? $customTemplateName : null;
        } else {
            $validated['whatsapp_template_name'] = ! empty($validated['whatsapp_template_name'])
                ? trim((string) $validated['whatsapp_template_name'])
                : null;
        }

        if (($validated['discount_type'] ?? 'flat') !== 'percent') {
            $validated['max_discount_cap'] = null;
        }
        if (($validated['trigger_type'] ?? 'manual') === 'shopping_category') {
            $validated['target_shopping_categories'] = array_values(array_filter(array_map('strval', (array) ($validated['target_shopping_categories'] ?? []))));
        } else {
            $validated['target_shopping_categories'] = null;
        }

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

    /**
     * AJAX search endpoint for POS/SalesBill-style Coupon target pickers (items, brands, categories).
     */
    public function searchTargets(Request $request)
    {
        $type = (string) $request->input('type', 'item');
        $q = trim((string) $request->input('q', ''));

        if ($type === 'brand') {
            $matchedItemsByBrand = collect();
            if ($q !== '') {
                $matchedItems = Item::where('status', true)
                    ->whereNotNull('brand_id')
                    ->where(function ($sub) use ($q) {
                        $sub->where('name', 'like', "%{$q}%")
                            ->orWhere('item_code', 'like', "%{$q}%")
                            ->orWhere('ean_upc_code', 'like', "%{$q}%")
                            ->orWhere('alias', 'like', "%{$q}%");
                    })
                    ->orderBy('name')
                    ->limit(60)
                    ->get(['id', 'brand_id', 'name', 'item_code', 'ean_upc_code']);
                $matchedItemsByBrand = $matchedItems->groupBy('brand_id');
            }

            $matchedBrandIds = $matchedItemsByBrand->keys()->all();

            $brands = Brand::query()
                ->when($q !== '', function ($qry) use ($q, $matchedBrandIds) {
                    $qry->where(function ($sub) use ($q, $matchedBrandIds) {
                        $sub->where('name', 'like', "%{$q}%");
                        if (! empty($matchedBrandIds)) {
                            $sub->orWhereIn('id', $matchedBrandIds);
                        }
                    });
                })
                ->orderBy('name')
                ->limit(40)
                ->get(['id', 'name']);

            return response()->json([
                'results' => $brands->map(function ($b) use ($matchedItemsByBrand) {
                    $sample = $matchedItemsByBrand->get($b->id)?->first();
                    $matchedLabel = null;
                    if ($sample) {
                        $code = $sample->item_code ?: ($sample->ean_upc_code ?: (string) $sample->id);
                        $matchedLabel = "[{$code}] {$sample->name}";
                    }

                    return [
                        'id' => $b->id,
                        'text' => $b->name,
                        'name' => $b->name,
                        'matched_item' => $matchedLabel,
                    ];
                })->values(),
            ]);
        }

        if ($type === 'category') {
            $cats = ItemCategoryValue::query()
                ->whereHas('category', fn ($cq) => $cq->where('name', 'CATEGORY'))
                ->when($q !== '', fn ($qry) => $qry->where('name', 'like', "%{$q}%"))
                ->orderBy('name')
                ->limit(40)
                ->get(['id', 'name']);

            return response()->json([
                'results' => $cats->map(fn ($c) => [
                    'id' => $c->id,
                    'text' => $c->name,
                    'name' => $c->name,
                ])->values(),
            ]);
        }

        $items = Item::with(['brand:id,name', 'categoryValue:id,name'])
            ->where('status', true)
            ->when($q !== '', function ($qry) use ($q) {
                $qry->where(function ($sub) use ($q) {
                    $sub->where('name', 'like', "%{$q}%")
                        ->orWhere('item_code', 'like', "%{$q}%")
                        ->orWhere('ean_upc_code', 'like', "%{$q}%")
                        ->orWhere('alias', 'like', "%{$q}%");
                });
            })
            ->orderBy('name')
            ->limit(30)
            ->get(['id', 'name', 'item_code', 'ean_upc_code', 'mrp', 'sell_price', 'brand_id', 'category_value_id']);

        return response()->json([
            'results' => $items->map(fn ($it) => $this->formatItemTarget($it))->values(),
        ]);
    }

    private function formatItemTarget(Item $it): array
    {
        $code = $it->item_code ?: ($it->ean_upc_code ?: (string) $it->id);
        $brandName = $it->brand?->name ?: '—';
        $catName = $it->categoryValue?->name ?: '—';
        $mrp = number_format((float) ($it->mrp ?? 0), 2, '.', '');
        $sell = number_format((float) ($it->sell_price ?? $it->mrp ?? 0), 2, '.', '');

        return [
            'id' => $it->id,
            'item_code' => $code,
            'barcode' => $it->ean_upc_code ?: '',
            'name' => $it->name,
            'brand' => $brandName,
            'category' => $catName,
            'mrp' => $mrp,
            'sell_price' => $sell,
            'text' => "[{$code}] {$it->name} | {$brandName} | MRP ₹{$mrp}",
        ];
    }

    private function formData(?Coupon $coupon = null): array
    {
        $incItemIds = old('included_item_ids', $coupon ? $coupon->targets->where('is_excluded', false)->where('target_type', 'item')->pluck('target_id')->all() : []);
        $excItemIds = old('excluded_item_ids', $coupon ? $coupon->targets->where('is_excluded', true)->where('target_type', 'item')->pluck('target_id')->all() : []);
        $incBrandIds = array_map('intval', (array) old('included_brand_ids', $coupon ? $coupon->targets->where('is_excluded', false)->where('target_type', 'brand')->pluck('target_id')->all() : []));
        $excBrandIds = array_map('intval', (array) old('excluded_brand_ids', $coupon ? $coupon->targets->where('is_excluded', true)->where('target_type', 'brand')->pluck('target_id')->all() : []));
        $incCatIds = array_map('intval', (array) old('included_category_ids', $coupon ? $coupon->targets->where('is_excluded', false)->where('target_type', 'category')->pluck('target_id')->all() : []));

        $selectedIds = array_values(array_unique(array_merge((array) $incItemIds, (array) $excItemIds)));
        $selectedItemsMap = ! empty($selectedIds)
            ? Item::with(['brand:id,name', 'categoryValue:id,name'])
                ->whereIn('id', $selectedIds)
                ->get(['id', 'name', 'item_code', 'ean_upc_code', 'mrp', 'sell_price', 'brand_id', 'category_value_id'])
                ->keyBy('id')
            : collect();

        $mapSelected = fn (array $ids) => collect($ids)
            ->map(fn ($id) => $selectedItemsMap->get((int) $id))
            ->filter()
            ->map(fn ($it) => $this->formatItemTarget($it))
            ->values()
            ->all();

        $brands = Brand::orderBy('name')->pluck('name', 'id');
        $categories = ItemCategoryValue::whereHas('category', fn ($q) => $q->where('name', 'CATEGORY'))->orderBy('name')->pluck('name', 'id');

        $mapBrands = fn (array $ids) => collect($ids)
            ->unique()
            ->filter(fn ($id) => $brands->has($id))
            ->map(fn ($id) => ['id' => (int) $id, 'name' => (string) $brands->get($id)])
            ->values()
            ->all();

        $mapCats = fn (array $ids) => collect($ids)
            ->unique()
            ->filter(fn ($id) => $categories->has($id))
            ->map(fn ($id) => ['id' => (int) $id, 'name' => (string) $categories->get($id)])
            ->values()
            ->all();

        return [
            'branches' => Branch::where('status', true)->orderBy('name')->pluck('name', 'id'),
            'brands' => $brands,
            'categories' => $categories,
            'customerCategories' => CustomerCategory::orderBy('name')->pluck('name', 'id'),
            'shoppingCategoryBands' => $this->shoppingCategoryService->getBands(),
            'triggerOptions' => self::TRIGGER_OPTIONS,
            'metaTemplates' => CouponService::PREDEFINED_META_TEMPLATES,
            'selectedShoppingCategories' => (array) old('target_shopping_categories', $coupon?->target_shopping_categories ?? []),
            'items' => $selectedItemsMap->mapWithKeys(fn ($it) => [$it->id => "[{$it->item_code}] {$it->name}"]),
            'selectedIncludedItems' => (array) $incItemIds,
            'selectedIncludedItemsData' => $mapSelected((array) $incItemIds),
            'selectedIncludedBrands' => $incBrandIds,
            'selectedIncludedBrandsData' => $mapBrands($incBrandIds),
            'selectedIncludedCategories' => $incCatIds,
            'selectedIncludedCategoriesData' => $mapCats($incCatIds),
            'selectedExcludedItems' => (array) $excItemIds,
            'selectedExcludedItemsData' => $mapSelected((array) $excItemIds),
            'selectedExcludedBrands' => $excBrandIds,
            'selectedExcludedBrandsData' => $mapBrands($excBrandIds),
        ];
    }
}
