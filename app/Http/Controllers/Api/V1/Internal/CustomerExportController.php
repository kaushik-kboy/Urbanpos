<?php

namespace App\Http\Controllers\Api\V1\Internal;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Breed;
use App\Models\Customer;
use App\Models\CustomerPet;
use App\Models\PetType;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class CustomerExportController extends Controller
{
    /**
     * Search active POS customers by name, mobile, phone, or pet name for CRM integration.
     */
    public function search(Request $request): JsonResponse
    {
        if ($authError = $this->authorizeInternalSync($request)) {
            return $authError;
        }

        // Parse search query
        $term = trim((string) $request->query('q', $request->query('phone', '')));
        $digits = preg_replace('/\D+/', '', $term);
        $limit = max(1, min((int) $request->query('limit', 15), 30));

        if (mb_strlen($term) < 2 && strlen($digits) < 4) {
            return response()->json([
                'success' => true,
                'customers' => [],
            ]);
        }

        // Index-only fast candidate ID resolution
        $candidateIds = [];
        if (mb_strlen($term) >= 2) {
            $candidateIds = Customer::pickerMatchIds($term, $limit);
        }

        if (strlen($digits) >= 4) {
            $searchDigits = strlen($digits) > 10 ? substr($digits, -10) : $digits;
            if ($searchDigits !== '' && $searchDigits !== $term) {
                $digitIds = Customer::pickerMatchIds($searchDigits, $limit);
                $candidateIds = array_values(array_unique(array_merge($candidateIds, $digitIds)));
            }
        }

        if ($candidateIds === []) {
            return response()->json([
                'success' => true,
                'customers' => [],
            ]);
        }

        $customers = Customer::with(['branch', 'pets.petType', 'pets.breed', 'primaryAddress'])
            ->where('status', true)
            ->whereIn('id', $candidateIds)
            ->orderBy('name')
            ->limit($limit)
            ->get();

        $results = $customers->map(function (Customer $customer) {
            $rawName = trim((string) $customer->name);
            $cleanName = preg_replace('/^(Mr\.|Mr|Mrs\.|Mrs|Ms\.|Ms|Dr\.|Dr|Miss)\s+/i', '', $rawName) ?: $rawName;

            $mobile = $this->normalizePhone($customer->mobile ?: $customer->phone);
            $addressParts = array_filter([
                trim((string) ($customer->address1 ?: ($customer->primaryAddress?->address_line ?? ''))),
                trim((string) ($customer->city ?: ($customer->primaryAddress?->city ?? ''))),
            ]);

            $pets = $customer->pets->map(function ($pet) {
                $formattedBirth = $pet->birth_date ? $pet->birth_date->format('Y-m-d') : null;
                $birthDate = null;
                $unknownDay = false;

                if ($formattedBirth && preg_match('/^\d{4}-\d{2}-\d{2}$/', $formattedBirth)) {
                    $birthDate = $formattedBirth;
                } elseif ($formattedBirth && preg_match('/^(\d{2})-(\d{4})$/', $formattedBirth, $m)) {
                    $birthDate = "{$m[2]}-{$m[1]}-01";
                    $unknownDay = true;
                }

                return [
                    'name' => trim((string) $pet->name),
                    'pet_type' => $pet->petType?->name ?? 'Dog',
                    'breed' => $pet->breed?->name ?? '',
                    'gender' => $pet->gender ?? '',
                    'birth_date' => $birthDate,
                    'birth_date_unknown_day' => $unknownDay,
                ];
            })->filter(fn (array $p) => $p['name'] !== '')->values()->all();

            return [
                'pos_customer_id' => $customer->id,
                'customer_code' => $customer->customer_code,
                'full_name' => $cleanName,
                'mobile_number' => $mobile ?? '',
                'raw_phone' => trim((string) ($customer->mobile ?: $customer->phone ?? '')),
                'email' => $customer->email,
                'street_address' => implode(', ', $addressParts),
                'postal_code' => $customer->postal_code ?: ($customer->primaryAddress?->postal_code ?? null),
                'branch_name' => $customer->branch?->name ?? '',
                'payment_mode' => $customer->payment_mode ?: 'Cash Only',
                'is_credit_allowed' => $customer->isCreditAllowed(),
                'credit_limit' => (float) $customer->credit_limit,
                'credit_balance' => (float) $customer->credit_balance,
                'credit_days' => (int) $customer->credit_days,
                'pets' => $pets,
            ];
        })->values()->all();

        return response()->json([
            'success' => true,
            'count' => count($results),
            'customers' => $results,
        ]);
    }

    /**
     * Create or update a POS customer and their pets/addresses when saved from CRM.
     * Intentionally does not trigger SyncCustomerToFollowUpJob back to CRM to prevent sync loops.
     */
    public function upsert(Request $request): JsonResponse
    {
        if ($authError = $this->authorizeInternalSync($request)) {
            return $authError;
        }

        $mobile = $this->normalizePhone((string) $request->input('mobile_number', ''));
        $previousMobile = $this->normalizePhone((string) $request->input('previous_mobile', ''));
        $fullName = trim((string) $request->input('full_name', ''));

        if (blank($mobile) || $fullName === '') {
            return response()->json([
                'success' => false,
                'message' => 'Valid mobile_number and full_name are required.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $branchName = trim((string) $request->input('branch_name', ''));
        $branchId = $this->resolveBranchId($branchName);

        $email = trim((string) $request->input('email', ''));
        $city = trim((string) $request->input('city', '')) ?: 'Ahmedabad';
        $notes = trim((string) $request->input('notes', ''));
        $addresses = is_array($request->input('addresses')) ? $request->input('addresses') : [];

        $primaryStreet = trim((string) ($addresses[0]['street_address'] ?? $request->input('street_address', '')));
        $primaryPostcode = trim((string) ($addresses[0]['postcode'] ?? $request->input('postal_code', '')));
        $primaryMapLink = trim((string) ($addresses[0]['google_map_link'] ?? $request->input('google_map_link', '')));

        [$customer, $created, $petsSynced] = DB::transaction(function () use (
            $request,
            $mobile,
            $previousMobile,
            $fullName,
            $branchId,
            $email,
            $city,
            $notes,
            $addresses,
            $primaryStreet,
            $primaryPostcode,
            $primaryMapLink
        ) {
            $posCustomerId = $request->integer('pos_customer_id');
            $customer = $posCustomerId ? Customer::find($posCustomerId) : null;

            if (! $customer) {
                $customer = $this->findByPhone($mobile);
            }
            if (! $customer && filled($previousMobile) && $previousMobile !== $mobile) {
                $customer = $this->findByPhone($previousMobile);
            }

            $created = false;
            if (! $customer) {
                $customer = Customer::create([
                    'name' => $fullName,
                    'mobile' => $mobile,
                    'branch_id' => $branchId,
                    'status' => true,
                    'sales_type' => 'Local',
                    'payment_mode' => 'Cash Only',
                    'gst_type' => 'Un Register',
                    'customer_type' => 'RETAIL INVOICE',
                    'email' => $email !== '' ? $email : null,
                    'address1' => $primaryStreet !== '' ? $primaryStreet : null,
                    'city' => $city,
                    'state' => 'Gujarat',
                    'country' => 'India',
                    'postal_code' => $primaryPostcode !== '' ? $primaryPostcode : null,
                    'google_map_link' => $primaryMapLink !== '' ? $primaryMapLink : null,
                    'remarks' => $notes !== '' ? $notes : null,
                ]);
                $created = true;
            } else {
                $updates = [
                    'name' => $fullName,
                    'mobile' => $mobile,
                    'status' => $request->has('is_active') ? $request->boolean('is_active') : ($customer->status ?? true),
                ];

                if ($branchId && ! $customer->branch_id) {
                    $updates['branch_id'] = $branchId;
                }
                if ($email !== '') {
                    $updates['email'] = $email;
                }
                if ($primaryStreet !== '') {
                    $updates['address1'] = $primaryStreet;
                }
                if ($city !== '') {
                    $updates['city'] = $city;
                }
                if ($primaryPostcode !== '') {
                    $updates['postal_code'] = $primaryPostcode;
                }
                if ($primaryMapLink !== '') {
                    $updates['google_map_link'] = $primaryMapLink;
                }
                if ($notes !== '') {
                    $updates['remarks'] = $notes;
                }

                $customer->update($updates);
            }

            $this->syncPrimaryAddress($customer, $addresses, $primaryStreet, $city, $primaryPostcode, $primaryMapLink);
            $petsSynced = $this->syncPets($customer, is_array($request->input('pets')) ? $request->input('pets') : []);

            return [$customer, $created, $petsSynced];
        });

        return response()->json([
            'success' => true,
            'created' => $created,
            'pos_customer_id' => $customer->id,
            'pets_synced' => $petsSynced,
        ]);
    }

    protected function authorizeInternalSync(Request $request): ?JsonResponse
    {
        $expectedToken = config('services.followup_sync.token');
        $bearerToken = $request->bearerToken() ?? $request->header('X-Internal-Token');

        if (blank($expectedToken) || ! hash_equals((string) $expectedToken, (string) $bearerToken)) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid or missing internal sync token.',
            ], Response::HTTP_UNAUTHORIZED);
        }

        $allowedIps = config('services.followup_sync.allowed_ips', ['127.0.0.1', '::1', '*']);
        $clientIp = $request->ip();
        if (! in_array($clientIp, $allowedIps, true) && ! in_array('*', $allowedIps, true)) {
            return response()->json([
                'success' => false,
                'message' => "Access denied from IP address [{$clientIp}].",
            ], Response::HTTP_FORBIDDEN);
        }

        return null;
    }

    protected function findByPhone(string $mobile10): ?Customer
    {
        return Customer::query()
            ->where('mobile', $mobile10)
            ->orWhere('phone', $mobile10)
            ->orWhere('mobile', 'like', "%{$mobile10}")
            ->orderByDesc('status')
            ->first();
    }

    protected function resolveBranchId(string $branchName): ?int
    {
        if ($branchName !== '') {
            $matched = Branch::where('name', 'like', "%{$branchName}%")->value('id');
            if ($matched) {
                return $matched;
            }
        }

        return Branch::where('name', 'like', '%Motera%')->value('id')
            ?? Branch::where('status', true)->orderBy('id')->value('id');
    }

    protected function syncPrimaryAddress(
        Customer $customer,
        array $addresses,
        string $primaryStreet,
        string $city,
        string $primaryPostcode,
        string $primaryMapLink
    ): void {
        if ($primaryStreet === '' && $addresses === []) {
            return;
        }

        if ($primaryStreet !== '') {
            $primary = $customer->addresses()->where('is_primary', true)->first();
            $attrs = [
                'address_type' => 'Home',
                'address_line' => $primaryStreet,
                'city' => $city,
                'state' => $customer->state ?: 'Gujarat',
                'country' => $customer->country ?: 'India',
                'postal_code' => $primaryPostcode !== '' ? $primaryPostcode : null,
                'google_map_link' => $primaryMapLink !== '' ? $primaryMapLink : null,
                'is_primary' => true,
            ];

            if ($primary) {
                $primary->update($attrs);
            } else {
                $customer->addresses()->create($attrs);
            }
        }
    }

    protected function syncPets(Customer $customer, array $pets): int
    {
        $synced = 0;

        foreach ($pets as $petData) {
            if (! is_array($petData)) {
                continue;
            }

            $petName = trim((string) ($petData['name'] ?? ''));
            if ($petName === '') {
                continue;
            }

            $petTypeName = trim((string) ($petData['pet_type'] ?? ''));
            $petTypeId = null;
            if ($petTypeName !== '') {
                $petTypeId = PetType::whereRaw('LOWER(name) = ?', [mb_strtolower($petTypeName)])->value('id');
                if (! $petTypeId) {
                    $petTypeId = PetType::create(['name' => $petTypeName, 'status' => true])->id;
                }
            }

            $breedName = trim((string) ($petData['breed'] ?? ''));
            $breedId = null;
            if ($breedName !== '') {
                $breedId = Breed::whereRaw('LOWER(name) = ?', [mb_strtolower($breedName)])->value('id');
                if (! $breedId && $petTypeId) {
                    $breedId = Breed::create([
                        'pet_type_id' => $petTypeId,
                        'name' => $breedName,
                        'status' => true,
                    ])->id;
                }
            }

            $rawGender = ucfirst(strtolower(trim((string) ($petData['gender'] ?? ''))));
            $gender = in_array($rawGender, ['Male', 'Female'], true) ? $rawGender : null;

            $birthDate = null;
            if (! empty($petData['birth_date'])) {
                try {
                    $parsed = Carbon::parse((string) $petData['birth_date']);
                    $unknownDay = filter_var($petData['birth_date_unknown_day'] ?? false, FILTER_VALIDATE_BOOLEAN);
                    $birthDate = $unknownDay ? $parsed->format('m-Y') : $parsed->format('d-m-Y');
                } catch (\Throwable) {
                    $birthDate = null;
                }
            }

            /** @var CustomerPet|null $existing */
            $existing = $customer->pets()
                ->whereRaw('LOWER(name) = ?', [mb_strtolower($petName)])
                ->first();

            $attrs = array_filter([
                'name' => $petName,
                'pet_type_id' => $petTypeId,
                'breed_id' => $breedId,
                'gender' => $gender,
                'birth_date' => $birthDate,
            ], fn ($v) => $v !== null);

            if ($existing) {
                $existing->update($attrs);
            } else {
                $customer->pets()->create($attrs);
            }

            $synced++;
        }

        return $synced;
    }

    protected function normalizePhone(?string $raw): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $raw);
        if ($digits === '') {
            return null;
        }

        if (strlen($digits) === 12 && str_starts_with($digits, '91')) {
            $digits = substr($digits, 2);
        } elseif (strlen($digits) === 11 && str_starts_with($digits, '0')) {
            $digits = substr($digits, 1);
        }

        return strlen($digits) >= 10 ? substr($digits, -10) : $digits;
    }
}
