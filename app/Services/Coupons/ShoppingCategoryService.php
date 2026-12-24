<?php

namespace App\Services\Coupons;

use App\Models\Customer;
use App\Models\SalesBill;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class ShoppingCategoryService
{
    public const CACHE_KEY_BANDS = 'coupons.shopping_category_bands.v1';

    /**
     * Exact fallback bands aligned with urban.indianpetcompany.com Follow-Ups.
     */
    public function defaultBands(): array
    {
        return [
            'Green' => [
                'key' => 'Green',
                'label' => 'Green',
                'min_days' => 0,
                'max_days' => 30,
                'range_label' => '0 - 30 Days',
                'color' => 'badge-success',
            ],
            'Yellow' => [
                'key' => 'Yellow',
                'label' => 'Yellow',
                'min_days' => 31,
                'max_days' => 45,
                'range_label' => '31 - 45 Days',
                'color' => 'badge-warning',
            ],
            'Orange' => [
                'key' => 'Orange',
                'label' => 'Orange',
                'min_days' => 46,
                'max_days' => 60,
                'range_label' => '46 - 60 Days',
                'color' => 'badge-orange',
            ],
            'Red' => [
                'key' => 'Red',
                'label' => 'Red',
                'min_days' => 61,
                'max_days' => 75,
                'range_label' => '61 - 75 Days',
                'color' => 'badge-danger',
            ],
            'Black' => [
                'key' => 'Black',
                'label' => 'Black',
                'min_days' => 76,
                'max_days' => null,
                'range_label' => '> 75 Days',
                'color' => 'badge-dark',
            ],
        ];
    }

    /**
     * Fetch published Shopping Category bands from urban.indianpetcompany.com (cached),
     * falling back cleanly to exact default bands if unreachable or running offline/tests.
     */
    public function getBands(bool $forceRefresh = false): array
    {
        if ($forceRefresh) {
            Cache::forget(self::CACHE_KEY_BANDS);
        }

        if (! $this->canCallRemote()) {
            return $this->defaultBands();
        }

        return Cache::remember(self::CACHE_KEY_BANDS, now()->addMinutes(15), function () {
            $remote = $this->fetchRemotePayload(false);
            if (! empty($remote['categories']) && is_array($remote['categories'])) {
                $mapped = [];
                foreach ($remote['categories'] as $row) {
                    $key = (string) ($row['key'] ?? $row['label'] ?? '');
                    if ($key === '') {
                        continue;
                    }
                    $min = (int) ($row['min_days'] ?? 0);
                    $max = isset($row['max_days']) && $row['max_days'] !== '' ? (int) $row['max_days'] : null;
                    $color = (string) ($row['color'] ?? 'badge-secondary');
                    if ($color === 'si-badge-orange') {
                        $color = 'badge-orange';
                    }

                    $mapped[$key] = [
                        'key' => $key,
                        'label' => (string) ($row['label'] ?? $key),
                        'min_days' => $min,
                        'max_days' => $max,
                        'range_label' => (string) ($row['range_label'] ?? ($max !== null ? "{$min} - {$max} Days" : '> '.max(0, $min - 1).' Days')),
                        'color' => $color,
                    ];
                }

                if (! empty($mapped)) {
                    return $mapped;
                }
            }

            return $this->defaultBands();
        });
    }

    public function categoryForDays(?int $days, ?array $bands = null): ?string
    {
        if ($days === null) {
            return null;
        }

        $bands = $bands ?? $this->getBands();
        foreach ($bands as $key => $band) {
            $min = (int) ($band['min_days'] ?? 0);
            $max = $band['max_days'] ?? null;
            if ($days >= $min && ($max === null || $days <= (int) $max)) {
                return (string) $key;
            }
        }

        $keys = array_keys($bands);

        return ! empty($keys) ? (string) end($keys) : 'Black';
    }

    /**
     * Compute each active customer's latest purchase date, gap days, and Shopping Category
     * using local non-cancelled SalesBills merged with urban.indianpetcompany.com Follow-Up data.
     *
     * @return Collection<int, array{customer: Customer, last_purchase_date: ?string, days_since: ?int, shopping_category: ?string, color: string}>
     */
    public function getCustomerPurchaseStates(
        ?int $branchId = null,
        ?array $onlyCategories = null,
        ?int $customerCategoryId = null,
        string $search = '',
        bool $includeRemote = true
    ): Collection {
        $bands = $this->getBands();
        $today = now()->startOfDay();

        $localLastDates = SalesBill::query()
            ->where('status', '!=', 'Cancelled')
            ->whereNotNull('customer_id')
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->selectRaw('customer_id, MAX(DATE(bill_date)) as last_bill_date')
            ->groupBy('customer_id')
            ->pluck('last_bill_date', 'customer_id');

        $remoteByPhone = [];
        if ($includeRemote && $this->canCallRemote()) {
            $remote = $this->fetchRemotePayload(true);
            foreach ((array) ($remote['customers'] ?? []) as $rc) {
                $p = (string) ($rc['phone'] ?? '');
                if ($p !== '' && ! empty($rc['last_purchase_date'])) {
                    $remoteByPhone[$p] = (string) $rc['last_purchase_date'];
                }
            }
        }

        $customers = Customer::query()
            ->with('category:id,name')
            ->where('status', true)
            ->where('exclude_from_rewards', false)
            ->when($branchId, fn ($q) => $q->where(fn ($sub) => $sub->whereNull('branch_id')->orWhere('branch_id', $branchId)))
            ->when($customerCategoryId, fn ($q) => $q->where('customer_category_id', $customerCategoryId))
            ->when($search !== '', function ($q) use ($search) {
                $q->where(function ($sub) use ($search) {
                    $sub->where('name', 'like', "%{$search}%")
                        ->orWhere('phone', 'like', "%{$search}%")
                        ->orWhere('mobile', 'like', "%{$search}%");
                });
            })
            ->orderBy('name')
            ->get(['id', 'name', 'phone', 'mobile', 'branch_id', 'customer_category_id']);

        $filterCats = ! empty($onlyCategories) ? array_values(array_filter(array_map('strval', $onlyCategories))) : [];

        return $customers->map(function (Customer $customer) use ($localLastDates, $remoteByPhone, $bands, $today) {
            $localDate = $localLastDates->get($customer->id);
            $localStr = $localDate ? Carbon::parse($localDate)->toDateString() : null;

            $phone10 = $this->sanitizePhone($customer->phone ?: $customer->mobile);
            $remoteStr = ($phone10 && isset($remoteByPhone[$phone10])) ? $remoteByPhone[$phone10] : null;

            $bestDate = match (true) {
                $localStr && $remoteStr => $localStr >= $remoteStr ? $localStr : $remoteStr,
                default => $localStr ?: $remoteStr,
            };

            $daysSince = $bestDate ? (int) Carbon::parse($bestDate)->startOfDay()->diffInDays($today) : null;
            $catKey = $this->categoryForDays($daysSince, $bands);
            $color = ($catKey && isset($bands[$catKey]['color'])) ? $bands[$catKey]['color'] : 'badge-secondary';

            return [
                'customer' => $customer,
                'last_purchase_date' => $bestDate,
                'days_since' => $daysSince,
                'shopping_category' => $catKey,
                'color' => $color,
            ];
        })->filter(function (array $entry) use ($filterCats) {
            if (empty($filterCats)) {
                return true;
            }

            return $entry['shopping_category'] !== null && in_array($entry['shopping_category'], $filterCats, true);
        })->values();
    }

    public function getCachedRemoteCustomerDates(): array
    {
        if (! $this->canCallRemote()) {
            return [];
        }

        return Cache::remember('coupons.shopping_category_remote_customers.v1', now()->addMinutes(10), function () {
            $remote = $this->fetchRemotePayload(true);
            $map = [];
            foreach ((array) ($remote['customers'] ?? []) as $rc) {
                $p = (string) ($rc['phone'] ?? '');
                if ($p !== '' && ! empty($rc['last_purchase_date'])) {
                    $map[$p] = (string) $rc['last_purchase_date'];
                }
            }

            return $map;
        });
    }

    /**
     * Batch-compute Shopping Category badges for a collection of customers (used by POS customer picker).
     *
     * @param  Collection<int, Customer>  $customers
     * @return array<int, array{shopping_category: ?string, shopping_category_color: string, days_since: ?int}>
     */
    public function getCustomerShoppingBadges(Collection $customers): array
    {
        if ($customers->isEmpty()) {
            return [];
        }

        $bands = $this->getBands();
        $today = now()->startOfDay();
        $ids = $customers->pluck('id')->all();

        $localLastDates = SalesBill::query()
            ->where('status', '!=', 'Cancelled')
            ->whereIn('customer_id', $ids)
            ->selectRaw('customer_id, MAX(DATE(bill_date)) as last_bill_date')
            ->groupBy('customer_id')
            ->pluck('last_bill_date', 'customer_id');

        $remoteByPhone = $this->getCachedRemoteCustomerDates();
        $result = [];

        foreach ($customers as $customer) {
            $localDate = $localLastDates->get($customer->id);
            $localStr = $localDate ? Carbon::parse($localDate)->toDateString() : null;

            $phone10 = $this->sanitizePhone($customer->phone ?: $customer->mobile);
            $remoteStr = ($phone10 && isset($remoteByPhone[$phone10])) ? $remoteByPhone[$phone10] : null;

            $bestDate = match (true) {
                $localStr && $remoteStr => $localStr >= $remoteStr ? $localStr : $remoteStr,
                default => $localStr ?: $remoteStr,
            };

            $daysSince = $bestDate ? (int) Carbon::parse($bestDate)->startOfDay()->diffInDays($today) : null;
            $catKey = $this->categoryForDays($daysSince, $bands);
            $color = ($catKey && isset($bands[$catKey]['color'])) ? $bands[$catKey]['color'] : 'badge-secondary';

            $result[$customer->id] = [
                'shopping_category' => $catKey,
                'shopping_category_color' => $color,
                'days_since' => $daysSince,
            ];
        }

        return $result;
    }

    private function canCallRemote(): bool
    {
        if (app()->runningUnitTests()) {
            return false;
        }

        if (! config('services.followup_sync.enabled', true)) {
            return false;
        }

        return filled(config('services.followup_sync.url')) && filled(config('services.followup_sync.token'));
    }

    private function fetchRemotePayload(bool $withCustomers): ?array
    {
        $endpoint = $this->resolveEndpoint();
        $token = (string) config('services.followup_sync.token', '');
        if (! $endpoint || $token === '') {
            return null;
        }

        try {
            $response = Http::withHeaders([
                'X-Internal-Token' => $token,
                'Accept' => 'application/json',
            ])->timeout(4)->get($endpoint, [
                'with_customers' => $withCustomers ? 1 : 0,
            ]);

            if ($response->successful()) {
                $json = $response->json();

                return is_array($json) ? $json : null;
            }
        } catch (\Throwable $e) {
            Log::debug('ShoppingCategoryService remote fetch skipped: '.$e->getMessage());
        }

        return null;
    }

    private function resolveEndpoint(): ?string
    {
        $configured = config('services.followup_sync.shopping_categories_url');
        if (filled($configured)) {
            return (string) $configured;
        }

        $billUrl = (string) config('services.followup_sync.url', '');
        if ($billUrl === '') {
            return null;
        }

        if (str_contains($billUrl, '/pos-sync/bill')) {
            return str_replace('/pos-sync/bill', '/pos-sync/shopping-categories', $billUrl);
        }

        return rtrim($billUrl, '/').'/shopping-categories';
    }

    private function sanitizePhone(?string $raw): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $raw);
        if ($digits === '') {
            return null;
        }

        return strlen($digits) >= 10 ? substr($digits, -10) : null;
    }
}
