<?php

namespace App\Http\Controllers\Master;

use App\Http\Controllers\Concerns\HasPerPage;
use App\Http\Controllers\Concerns\HasSorting;
use App\Http\Controllers\Concerns\Importable;
use App\Http\Controllers\Controller;
use App\Models\Brand;
use App\Models\GstTax;
use App\Models\Item;
use App\Models\ItemCategory;
use App\Models\ItemCategoryValue;
use App\Models\Supplier;
use Illuminate\Http\Request;

class ItemController extends Controller
{
    use HasPerPage, HasSorting, Importable;


    public function index(Request $request)
    {
        $query = Item::with(['brand', 'supplier']);

        if ($request->filled('name')) {
            $rawTerm = trim($request->input('name'));

            // 1. Exact Item Code Match Priority: If the query matches an exact item_code, show that item exclusively!
            if (Item::where('item_code', $rawTerm)->exists()) {
                $query->where('item_code', $rawTerm);
            } elseif (Item::where('ean_upc_code', $rawTerm)->exists()) {
                // 2. Exact Barcode Match Priority
                $query->where('ean_upc_code', $rawTerm);
            } elseif (Item::where('part_number', $rawTerm)->exists()) {
                // 3. Exact Part Number Match Priority
                $query->where('part_number', $rawTerm);
            } else {
                $tokens = preg_split('/\s+/', $rawTerm, -1, PREG_SPLIT_NO_EMPTY);

                $query->where(function ($q) use ($rawTerm, $tokens) {
                    // Phrase match on name/alias/part_number/car_compatibility, prefix match on item_code/barcode (never middle-of-barcode substring)
                    $q->where('name', 'like', "%{$rawTerm}%")
                      ->orWhere('alias', 'like', "%{$rawTerm}%")
                      ->orWhere('part_number', 'like', "%{$rawTerm}%")
                      ->orWhere('car_compatibility', 'like', "%{$rawTerm}%")
                      ->orWhere('item_code', 'like', "{$rawTerm}%")
                      ->orWhere('ean_upc_code', 'like', "{$rawTerm}%");

                    // Multi-token match across name, alias, part_number, car_compatibility, item_code, barcode
                    if (count($tokens) > 1) {
                        $q->orWhere(function ($subQ) use ($tokens) {
                            foreach ($tokens as $token) {
                                $subQ->where(function ($tokenQ) use ($token) {
                                    $tokenQ->where('name', 'like', "%{$token}%")
                                           ->orWhere('alias', 'like', "%{$token}%")
                                           ->orWhere('part_number', 'like', "%{$token}%")
                                           ->orWhere('car_compatibility', 'like', "%{$token}%")
                                           ->orWhere('item_code', 'like', "{$token}%")
                                           ->orWhere('ean_upc_code', 'like', "{$token}%");

                                    // Support unit variations like 3kg <-> 3 kg
                                    if (preg_match('/^(\d+)(kg|g|gm|ml|l|ltr)$/i', $token, $m)) {
                                        $alt = $m[1] . ' ' . $m[2];
                                        $tokenQ->orWhere('name', 'like', "%{$alt}%");
                                    } elseif (is_numeric($token)) {
                                        $tokenQ->orWhere('name', 'like', "%{$token}kg%")
                                               ->orWhere('name', 'like', "%{$token} kg%");
                                    }
                                });
                            }
                        });
                    }
                });
            }
        }

        $supplierId = $request->input('supplier_id', $request->input('supplier'));
        if ($supplierId !== null && $supplierId !== '' && strtolower((string) $supplierId) !== 'all') {
            $suppIdInt = (int) $supplierId;
            $query->where(function ($q) use ($suppIdInt) {
                $q->where('supplier_id', $suppIdInt)
                    ->orWhereHas('alternateSuppliers', fn ($sq) => $sq->where('suppliers.id', $suppIdInt));
            });
        }

        $brandId = $request->input('brand_id', $request->input('brand'));
        if ($brandId !== null && $brandId !== '' && strtolower((string) $brandId) !== 'all') {
            $query->where('brand_id', $brandId);
        }

        $categoryId = $request->input('category_value_id', $request->input('category_id'));
        if ($categoryId !== null && $categoryId !== '' && strtolower((string) $categoryId) !== 'all') {
            $query->where('category_value_id', $categoryId);
        }

        // Status filter: If blank or 'all', do not filter so BOTH active and inactive items are shown
        $statusInput = $request->input('status');
        if ($statusInput !== null && $statusInput !== '' && strtolower((string) $statusInput) !== 'all') {
            if ($statusInput === '1' || $statusInput === 'active' || (int) $statusInput === 1) {
                $query->where('status', 1);
            } elseif ($statusInput === '0' || $statusInput === 'inactive' || (int) $statusInput === 0) {
                $query->where('status', 0);
            }
        }

        $allowedSorts = [
            'id' => 'id',
            'item_code' => 'item_code',
            'name' => 'name',
            'alias' => 'alias',
            'sell_price' => 'sell_price',
            'cost_price' => 'cost_price',
            'mrp' => 'mrp',
            'supplier' => fn ($q, $dir) => $q->orderBy(Supplier::select('name')->whereColumn('suppliers.id', 'items.supplier_id'), $dir),
            'brand' => fn ($q, $dir) => $q->orderBy(Brand::select('name')->whereColumn('brands.id', 'items.brand_id'), $dir),
            'updated_at' => 'updated_at',
            'created_at' => 'created_at',
            'status' => 'status',
        ];
        $this->applySorting($query, $allowedSorts, ['name' => 'asc']);

        $items = $query->paginate($this->perPage())->withQueryString();
        $suppliers = Supplier::orderBy('name')->pluck('name', 'id');
        $brands = Brand::orderBy('name')->pluck('name', 'id');
        $categories = $this->categoryValues(['CATEGORY', 'Category', 'category', 'Categories', 'CAT'], 'CATEGORY')['values'];

        return view('master.items.index', compact('items', 'suppliers', 'brands', 'categories'));
    }

    public function create(Request $request)
    {
        $item = null;
        if ($request->filled('copy_from')) {
            $source = Item::find($request->input('copy_from'));
            if ($source) {
                $item = $source->replicate();

                // Smart unique copy name generation to avoid duplicate name validation errors
                $baseName = trim(preg_replace('/\s*\(Copy(\s+\d+)?\)$/i', '', $source->name));
                $copyName = $baseName . ' (Copy)';
                $counter = 2;
                while (Item::where('name', $copyName)->exists()) {
                    $copyName = $baseName . ' (Copy ' . $counter . ')';
                    $counter++;
                }
                $item->name = $copyName;
                $item->ean_upc_code = Item::generateUniqueEanUpc();
                $item->item_code = Item::generateUniqueItemCode();

                // Ensure referenced foreign keys are still valid
                if ($item->brand_id && !Brand::where('id', $item->brand_id)->exists()) {
                    $item->brand_id = null;
                }
                if ($item->supplier_id && !Supplier::where('id', $item->supplier_id)->exists()) {
                    $item->supplier_id = null;
                }
                if ($item->department_value_id && !ItemCategoryValue::where('id', $item->department_value_id)->exists()) {
                    $item->department_value_id = null;
                }
                if ($item->category_value_id && !ItemCategoryValue::where('id', $item->category_value_id)->exists()) {
                    $item->category_value_id = null;
                }
                if ($item->brand_value_id && !ItemCategoryValue::where('id', $item->brand_value_id)->exists()) {
                    $item->brand_value_id = null;
                }
                if ($item->gst_tax_id && !GstTax::where('id', $item->gst_tax_id)->exists()) {
                    $item->gst_tax_id = null;
                }

                // Clean HSN code if it doesn't match numeric 4-8 digits
                if ($item->hsn_code) {
                    $cleanedHsn = preg_replace('/\D/', '', (string)$item->hsn_code);
                    $item->hsn_code = (strlen($cleanedHsn) >= 4 && strlen($cleanedHsn) <= 8) ? $cleanedHsn : null;
                }

                // Ensure product type is valid
                if ($item->product_type && !\App\Models\ProductType::where('name', $item->product_type)->exists() && !in_array($item->product_type, ['Standard', 'Serialized', 'Service Component', 'Gift Voucher'])) {
                    $item->product_type = 'Standard';
                }
                if (!in_array($item->batch_expiry_details, ['Not Required', 'Optional', 'Mandatory', 'Days', 'Month'])) {
                    $item->batch_expiry_details = 'Not Required';
                }
            }
        }

        $suggestedItemCode = $item?->item_code ?: Item::generateUniqueItemCode();

        return view('master.items.create', array_merge(['item' => $item, 'suggestedItemCode' => $suggestedItemCode], $this->formOptions()));
    }

    public function generateItemCode()
    {
        return response()->json([
            'success' => true,
            'item_code' => Item::generateUniqueItemCode(),
        ]);
    }

    public function generateBarcode()
    {
        return response()->json([
            'success' => true,
            'barcode' => Item::generateUniqueEanUpc(),
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->sanitizeItemData($this->validateData($request));
        $alternateSupplierIds = $data['alternate_supplier_ids'] ?? [];
        unset($data['alternate_supplier_ids']);

        $item = Item::create($data);
        $this->syncItemSuppliers($item, $alternateSupplierIds);
        if ($request->has('custom_fields')) {
            $item->syncCustomFields($request->input('custom_fields', []));
        }

        return redirect()->route('master.items.index')->with('status', 'Item created successfully.');
    }

    public function edit(Item $item)
    {
        $item->load('alternateSuppliers:id,name');

        return view('master.items.edit', array_merge(['item' => $item], $this->formOptions()));
    }

    public function update(Request $request, Item $item)
    {
        $data = $this->sanitizeItemData($this->validateData($request, $item));
        $alternateSupplierIds = $data['alternate_supplier_ids'] ?? [];
        unset($data['item_code'], $data['alternate_supplier_ids']);

        $item->update($data);
        $this->syncItemSuppliers($item, $alternateSupplierIds);
        if ($request->has('custom_fields')) {
            $item->syncCustomFields($request->input('custom_fields', []));
        }

        return redirect()->route('master.items.index')->with('status', 'Item updated successfully.');
    }

    private function syncItemSuppliers(Item $item, array $alternateSupplierIds): void
    {
        $syncData = [];
        if ($item->supplier_id) {
            $syncData[(int) $item->supplier_id] = [
                'is_primary' => true,
                'last_cost_price' => $item->cost_price ?: null,
            ];
        }
        foreach ($alternateSupplierIds as $altId) {
            $altId = (int) $altId;
            if ($altId > 0 && $altId !== (int) $item->supplier_id) {
                $syncData[$altId] = [
                    'is_primary' => false,
                ];
            }
        }
        $item->alternateSuppliers()->sync($syncData);
    }

    private function sanitizeItemData(array $data): array
    {
        $cost = $data['cost_price'] ?? null;
        $landing = $data['landing_cost'] ?? null;
        $sell = $data['sell_price'] ?? null;
        $mrp = $data['mrp'] ?? null;

        $data['cost_price'] = ($cost !== null && $cost !== '') ? $cost : (($landing !== null && $landing !== '') ? $landing : 0);
        $data['landing_cost'] = ($landing !== null && $landing !== '') ? $landing : (($cost !== null && $cost !== '') ? $cost : 0);
        $data['sell_price'] = ($sell !== null && $sell !== '') ? $sell : (($mrp !== null && $mrp !== '') ? $mrp : 0);
        $data['mrp'] = ($mrp !== null && $mrp !== '') ? $mrp : (($sell !== null && $sell !== '') ? $sell : 0);

        if (!isset($data['product_type']) || empty($data['product_type'])) {
            $data['product_type'] = 'Standard';
        }
        if (!isset($data['status'])) {
            $data['status'] = true;
        }
        if (!isset($data['store_pickup'])) {
            $data['store_pickup'] = false;
        }
        if (!isset($data['tax_inclusive'])) {
            $data['tax_inclusive'] = true;
        }
        if (!isset($data['batch_expiry_details']) || empty($data['batch_expiry_details'])) {
            $data['batch_expiry_details'] = 'Not Required';
        }
        if (!isset($data['allow_negative_stock'])) {
            $data['allow_negative_stock'] = false;
        }
        if (!isset($data['allow_coupon'])) {
            $data['allow_coupon'] = true;
        }
        if (!isset($data['multiply_cycle_by_qty'])) {
            $data['multiply_cycle_by_qty'] = (($data['consumption_category'] ?? null) !== 'acute_medicine');
        }

        // Nullable foreign key, integer, and string fields: convert empty strings to null
        $nullableFields = [
            'brand_id', 'supplier_id', 'department_value_id', 'category_value_id',
            'brand_value_id', 'gst_tax_id', 'shelf_life_days', 'minimum_shelf_life_days',
            'hsn_code', 'alias', 'ean_upc_code', 'item_code',
            'part_number', 'car_compatibility', 'warranty_months',
            'consumption_category', 'pet_species', 'pack_weight_grams', 'default_cycle_days',
        ];
        foreach ($nullableFields as $field) {
            if (array_key_exists($field, $data) && ($data[$field] === '' || (is_string($data[$field]) && trim($data[$field]) === ''))) {
                $data[$field] = null;
            }
        }

        return $data;
    }

    public function destroy(Item $item)
    {
        return redirect()->route('master.items.index')->with('error', 'Master records cannot be deleted. You can set status to Inactive instead.');
    }

    private function formOptions(): array
    {
        $dept = $this->categoryValues(['DEPARTMENT', 'Department', 'department', 'Departments', 'Dept', 'DEPT'], 'DEPARTMENT');
        $cat = $this->categoryValues(['CATEGORY', 'Category', 'category', 'Categories', 'CAT'], 'CATEGORY');
        $brandVal = $this->categoryValues(['Brands', 'Brand', 'brands', 'brand', 'BRANDS'], 'Brands');

        return [
            'brands' => Brand::where('status', true)->orderBy('name')->pluck('name', 'id'),
            'suppliers' => Supplier::where('status', true)->orderBy('name')->pluck('name', 'id'),
            'gstTaxes' => GstTax::where('status', true)->orderBy('description')->pluck('description', 'id'),
            'productTypes' => \App\Models\ProductType::where('status', true)->orderBy('name')->pluck('name', 'name'),
            'departmentValues' => $dept['values'],
            'categoryValues' => $cat['values'],
            'brandValues' => $brandVal['values'],
            'deptHeadId' => $dept['head_id'],
            'catHeadId' => $cat['head_id'],
            'brandHeadId' => $brandVal['head_id'],
        ];
    }

    private function categoryValues(array $aliases, string $defaultName): array
    {
        $heads = ItemCategory::where(function ($query) use ($aliases) {
            foreach ($aliases as $alias) {
                $query->orWhere('name', 'like', $alias);
            }
        })->get();

        if ($heads->isEmpty()) {
            $head = ItemCategory::firstOrCreate(
                ['name' => $defaultName],
                ['is_mandatory' => false, 'status' => true]
            );
            $heads = collect([$head]);
        }

        $headIds = $heads->pluck('id');
        $values = ItemCategoryValue::whereIn('item_category_id', $headIds)
            ->where(function ($q) {
                $q->where('status', true)->orWhere('status', 1);
            })
            ->orderBy('name')
            ->pluck('name', 'id');

        return [
            'values' => $values,
            'head_id' => $heads->first()->id,
        ];
    }

    private function validateData(Request $request, ?Item $item = null): array
    {
        $eanRule = $item
            ? ['nullable', 'string', 'max:100', 'unique:items,ean_upc_code,'.$item->id]
            : ['nullable', 'string', 'max:100', 'unique:items,ean_upc_code'];

        $landingRules = ['required', 'numeric', 'min:0'];
        if ($request->filled('cost_price')) {
            $landingRules[] = 'gte:cost_price';
        }

        $sellRules = ['required', 'numeric', 'min:0'];
        if ($request->filled('landing_cost')) {
            $sellRules[] = 'gte:landing_cost';
        }
        if ($request->filled('cost_price')) {
            $sellRules[] = 'gte:cost_price';
        }
        if ($request->filled('mrp')) {
            $sellRules[] = 'lte:mrp';
        }

        $mrpRules = ['required', 'numeric', 'min:0'];
        if ($request->filled('sell_price')) {
            $mrpRules[] = 'gte:sell_price';
        }
        if ($request->filled('landing_cost')) {
            $mrpRules[] = 'gte:landing_cost';
        }
        if ($request->filled('cost_price')) {
            $mrpRules[] = 'gte:cost_price';
        }

        $rules = [
            // General
            'item_code' => ['nullable', 'string', 'max:50', \Illuminate\Validation\Rule::unique('items', 'item_code')->ignore($item?->id)],
            'ean_upc_code' => $eanRule,
            'name' => ['required', 'string', 'max:255', \Illuminate\Validation\Rule::unique('items', 'name')->ignore($item?->id)],
            'alias' => ['nullable', 'string', 'max:255'],
            'brand_id' => ['nullable', 'exists:brands,id'],
            'supplier_id' => ['nullable', 'exists:suppliers,id'],
            'alternate_supplier_ids' => ['nullable', 'array'],
            'alternate_supplier_ids.*' => ['integer', 'exists:suppliers,id'],
            'product_type' => ['required', 'string', 'max:100'],
            'cost_price' => ['required', 'numeric', 'min:0'],
            'landing_cost' => $landingRules,
            'sell_price' => $sellRules,
            'mrp' => $mrpRules,
            'status' => ['required', 'boolean'],
            'store_pickup' => ['required', 'boolean'],

            // Taxes
            'tax_inclusive' => ['required', 'boolean'],

            // Sales
            'batch_expiry_details' => ['required', 'in:Not Required,Optional,Mandatory,Days,Month'],
            'shelf_life_days' => ['nullable', 'integer', 'min:0'],
            'minimum_shelf_life_days' => ['nullable', 'integer', 'min:0'],
            'allow_negative_stock' => ['required', 'boolean'],
            'allow_coupon' => ['nullable', 'boolean'],
            'consumption_category' => ['nullable', 'in:food,acute_medicine,preventive_care,supplement'],
            'pet_species' => ['nullable', 'in:Dog,Cat,All'],
            'pack_weight_grams' => ['nullable', 'integer', 'min:1', 'max:500000'],
            'default_cycle_days' => ['nullable', 'integer', 'min:1', 'max:365'],
            'multiply_cycle_by_qty' => ['nullable', 'boolean'],

            // Category
            'department_value_id' => ['nullable', 'exists:item_category_values,id'],
            'category_value_id' => ['nullable', 'exists:item_category_values,id'],
            'brand_value_id' => ['nullable', 'exists:item_category_values,id'],

            // GST
            'gst_tax_id' => ['nullable', 'exists:gst_taxes,id'],
            'hsn_code' => ['nullable', 'regex:/^\d{4,8}$/'],

            // Automobile Specific Fields (Nullable)
            'part_number' => ['nullable', 'string', 'max:100'],
            'car_compatibility' => ['nullable', 'string', 'max:255'],
            'warranty_months' => ['nullable', 'integer', 'min:0', 'max:120'],
        ];

        $messages = [
            'landing_cost.gte' => 'Landing Cost must be greater than or equal to Cost Price.',
            'sell_price.gte' => 'Sell Price must be greater than or equal to Landing Cost and Cost Price.',
            'sell_price.lte' => 'Sell Price cannot exceed MRP. MRP must be greater than or equal to Sell Price.',
            'mrp.gte' => 'MRP must be greater than or equal to Sell Price, Landing Cost and Cost Price.',
            'hsn_code.regex' => 'HSN Code must be 4, 6, or 8 digits (and SAC starting with 99 must be 6 digits).',
        ];

        app(\App\Services\DynamicValidationService::class)->applyTo('items', $rules, $messages, $item?->id);

        return $request->validate($rules, $messages);
    }

    protected function importModel(): string
    {
        return Item::class;
    }

    protected function importColumns(): array
    {
        return [
            'EAN/UPC Code' => ['column' => 'ean_upc_code'],
            'Name' => ['column' => 'name', 'required' => true],
            'Alias' => ['column' => 'alias'],
            'Product Type' => ['column' => 'product_type'],
            'Cost Price' => ['column' => 'cost_price', 'cast' => fn ($v) => $this->importDecimal($v)],
            'Landing Cost' => ['column' => 'landing_cost', 'cast' => fn ($v) => $this->importDecimal($v)],
            'Sell Price' => ['column' => 'sell_price', 'cast' => fn ($v) => $this->importDecimal($v)],
            'MRP' => ['column' => 'mrp', 'cast' => fn ($v) => $this->importDecimal($v)],
            'Status' => ['column' => 'status', 'cast' => fn ($v) => $this->importBool($v)],
            'Store Pickup' => ['column' => 'store_pickup', 'cast' => fn ($v) => $this->importBool($v)],
            'Tax Inclusive' => ['column' => 'tax_inclusive', 'cast' => fn ($v) => $this->importBool($v)],
            'Batch Expiry Details' => ['column' => 'batch_expiry_details'],
            'Shelf Life Days' => ['column' => 'shelf_life_days', 'cast' => fn ($v) => (int) $v],
            'Minimum Shelf Life Days' => ['column' => 'minimum_shelf_life_days', 'cast' => fn ($v) => (int) $v],
            'Allow Negative Stock' => ['column' => 'allow_negative_stock', 'cast' => fn ($v) => $this->importBool($v)],
            'HSN Code' => ['column' => 'hsn_code'],
            'OEM Part Number' => ['column' => 'part_number'],
            'Car Compatibility' => ['column' => 'car_compatibility'],
            'Warranty Months' => ['column' => 'warranty_months', 'cast' => fn ($v) => (int) $v],
        ];
    }

    protected function importUniqueBy(): array
    {
        return ['name'];
    }

    protected function importRelations(): array
    {
        return [
            'Brand' => fn (string $v) => $v === '' ? ['brand_id' => null]
                : ['brand_id' => Brand::firstOrCreate(['name' => $v], ['status' => true])->id],

            'Supplier' => fn (string $v) => $v === '' ? ['supplier_id' => null]
                : ['supplier_id' => Supplier::firstOrCreate(['name' => $v], [
                    'currency' => 'INR', 'purchase_type' => 'Local', 'purchase_mode' => 'Credit',
                    'credit_limit' => 0, 'credit_balance' => 0, 'credit_days' => 0, 'status' => true,
                    'gst_type' => 'Un Register', 'mail_type' => 'None',
                ])->id],

            'GST Tax' => fn (string $v) => $v === '' ? ['gst_tax_id' => null]
                : ['gst_tax_id' => GstTax::firstOrCreate(['description' => $v], ['percentage' => 0, 'status' => true])->id],

            'Department' => fn (string $v) => $v === '' ? ['department_value_id' => null]
                : ['department_value_id' => $this->resolveCategoryValue($v)],

            'Category' => fn (string $v) => $v === '' ? ['category_value_id' => null]
                : ['category_value_id' => $this->resolveCategoryValue($v)],

            'Brand Value' => fn (string $v) => $v === '' ? ['brand_value_id' => null]
                : ['brand_value_id' => $this->resolveCategoryValue($v)],
        ];
    }

    private function resolveCategoryValue(string $name): int
    {
        return ItemCategoryValue::firstOrCreate(
            ['name' => $name],
            ['item_category_id' => ItemCategory::firstOrCreate(['name' => 'Uncategorized'], ['is_mandatory' => false, 'status' => true])->id, 'status' => true]
        )->id;
    }
}
