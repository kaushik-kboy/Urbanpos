<?php

namespace App\Http\Controllers\Master;

use App\Http\Controllers\Concerns\HasPerPage;
use App\Http\Controllers\Concerns\HasSorting;
use App\Http\Controllers\Concerns\Importable;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use Illuminate\Http\Request;

class BranchController extends Controller
{
    use HasPerPage, HasSorting, Importable;


    public function index(Request $request)
    {
        $query = Branch::query();

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('city', 'like', "%{$search}%")
                    ->orWhere('mobile', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%");
            });
        }

        $bType = $request->input('business_type');
        if ($bType !== null && $bType !== '' && strtolower((string) $bType) !== 'all') {
            $query->where('business_type', $bType);
        }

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
            'name' => 'name',
            'code' => 'code',
            'city' => 'city',
            'business_type' => 'business_type',
            'status' => 'status',
            'created_at' => 'created_at',
        ];
        $this->applySorting($query, $allowedSorts, ['name' => 'asc']);

        $branches = $query->paginate($this->perPage())->withQueryString();
        $businessTypes = Branch::select('business_type')->distinct()->whereNotNull('business_type')->pluck('business_type');

        return view('master.branches.index', compact('branches', 'businessTypes'));
    }

    public function create()
    {
        return view('master.branches.create');
    }

    public function store(Request $request)
    {
        $data = $this->validateData($request);
        Branch::create($data);

        return redirect()->route('master.branches.index')->with('status', 'Branch created successfully.');
    }

    public function edit(Branch $branch)
    {
        return view('master.branches.edit', compact('branch'));
    }

    public function update(Request $request, Branch $branch)
    {
        $data = $this->validateData($request, $branch);
        $branch->update($data);

        return redirect()->route('master.branches.index')->with('status', 'Branch updated successfully.');
    }

    public function destroy(Branch $branch)
    {
        return redirect()->route('master.branches.index')->with('error', 'Master records cannot be deleted. You can set status to Inactive instead.');
    }

    private function validateData(Request $request, ?Branch $branch = null): array
    {
        $rules = [
            'name' => ['required', 'string', 'max:255', \Illuminate\Validation\Rule::unique('branches', 'name')->ignore($branch?->id)],
            'address_line1' => ['nullable', 'string', 'max:255'],
            'address_line2' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:255'],
            'postal_code' => ['nullable', 'string', 'max:20'],
            'state' => ['nullable', 'string', 'max:255'],
            'country' => ['nullable', 'string', 'max:255'],
            'contact_person' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'email' => ['nullable', 'email', 'max:255'],
            'mobile' => ['nullable', 'string', 'digits:10'],
            'language' => ['required', 'string', 'max:50'],
            'area_code' => ['nullable', 'string', 'max:50'],
            'circle_code' => ['nullable', 'string', 'max:50'],
            'business_type' => ['required', 'in:COCO,FRANCHISE,BRANCH,DISTRIBUTION CENTER,SERVICE UNIT,FOFO,ASP'],
            'webstore' => ['required', 'boolean'],
            'erp_code' => ['nullable', 'string', 'max:50'],
            'country_code' => ['required', 'string', 'max:10'],
            'license_id' => ['nullable', 'string', 'max:100'],
            'cst' => ['nullable', 'string', 'max:100'],
            'website_link' => ['nullable', 'string', 'max:255'],
            'social_media_link' => ['nullable', 'string', 'max:255'],
            'enable_thirdparty_loyalty' => ['required', 'boolean'],
            'gst_no' => ['nullable', 'string', 'size:15', 'regex:/^\d{2}[A-Z]{5}\d{4}[A-Z]{1}[A-Z\d]{1}Z[A-Z\d]{1}$/'],
            'pan_no' => ['nullable', 'string', 'max:20'],
            'gst_type' => ['required', 'string', 'max:100'],
            'gst_filing' => ['nullable', 'string', 'max:50'],
            'gst_billing_enabled' => ['nullable', 'boolean'],
            'gst_filing' => ['required', 'in:Monthly,Quarterly'],
            'status' => ['required', 'boolean'],
        ];

        // Columns that are NOT NULL in the schema must stay required even if an admin-configured
        // dynamic rule marks them optional (otherwise a blank value hits a 1048 SQL error / HTTP 500).
        $mandatory = array_keys(array_filter($rules, fn ($r) => in_array('required', $r, true)));

        $messages = [];
        app(\App\Services\DynamicValidationService::class)->applyTo('branches', $rules, $messages, $branch?->id);

        foreach ($mandatory as $field) {
            $ruleList = array_values(array_filter((array) $rules[$field], fn ($r) => $r !== 'nullable'));
            if (! in_array('required', $ruleList, true)) {
                array_unshift($ruleList, 'required');
            }
            $rules[$field] = $ruleList;
        }

        return $request->validate($rules, $messages);
    }

    protected function importModel(): string
    {
        return Branch::class;
    }

    protected function importColumns(): array
    {
        return [
            'Name' => ['column' => 'name', 'required' => true],
            'Address Line1' => ['column' => 'address_line1'],
            'Address Line2' => ['column' => 'address_line2'],
            'City' => ['column' => 'city'],
            'Postal Code' => ['column' => 'postal_code'],
            'State' => ['column' => 'state'],
            'Country' => ['column' => 'country'],
            'Contact Person' => ['column' => 'contact_person'],
            'Phone' => ['column' => 'phone'],
            'Email' => ['column' => 'email'],
            'Mobile' => ['column' => 'mobile'],
            'Language' => ['column' => 'language'],
            'Area Code' => ['column' => 'area_code'],
            'Circle Code' => ['column' => 'circle_code'],
            'Business Type' => ['column' => 'business_type'],
            'Webstore' => ['column' => 'webstore', 'cast' => fn ($v) => $this->importBool($v)],
            'ERP Code' => ['column' => 'erp_code'],
            'Country Code' => ['column' => 'country_code'],
            'License Id' => ['column' => 'license_id'],
            'CST' => ['column' => 'cst'],
            'Website Link' => ['column' => 'website_link'],
            'Social Media Link' => ['column' => 'social_media_link'],
            'Enable Thirdparty Loyalty' => ['column' => 'enable_thirdparty_loyalty', 'cast' => fn ($v) => $this->importBool($v)],
            'GST No' => ['column' => 'gst_no'],
            'PAN No' => ['column' => 'pan_no'],
            'GST Type' => ['column' => 'gst_type'],
            'GST Filing' => ['column' => 'gst_filing'],
            'Status' => ['column' => 'status', 'cast' => fn ($v) => $this->importBool($v)],
        ];
    }

    protected function importUniqueBy(): array
    {
        return ['name'];
    }
}
