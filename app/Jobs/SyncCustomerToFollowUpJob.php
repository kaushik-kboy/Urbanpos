<?php

namespace App\Jobs;

use App\Models\Customer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class SyncCustomerToFollowUpJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public array $backoff = [10, 30, 60];

    public function __construct(
        public int $customerId,
        public string $action = 'update'
    ) {}

    public function handle(): void
    {
        if (! config('services.followup_sync.enabled', false)) {
            return;
        }

        $token = config('services.followup_sync.token');
        $url = config('services.followup_sync.customer_url')
            ?: preg_replace('#/bill/?$#', '/customer', (string) config('services.followup_sync.url', ''));

        if (blank($url) || blank($token)) {
            Log::warning('SyncCustomerToFollowUpJob: FOLLOWUP_CUSTOMER_API_URL or FOLLOWUP_SYNC_TOKEN is missing.');
            return;
        }

        $customer = Customer::with([
            'pets.petType',
            'pets.breed',
            'area',
            'addresses.area',
            'branch',
        ])->find($this->customerId);

        if (! $customer) {
            return;
        }

        $phone = $this->sanitizePhone($customer->mobile ?: $customer->phone);
        if (blank($phone)) {
            Log::info("SyncCustomerToFollowUpJob: Customer #{$customer->id} has no valid 10-digit phone, skipping.");
            return;
        }

        $primaryAddress = $customer->addresses->firstWhere('is_primary', true)
            ?: $customer->addresses->first();

        $streetAddress = trim((string) ($primaryAddress?->address_line ?: $customer->address1 ?: ''));
        $city = trim((string) ($customer->city ?? ''));
        $state = trim((string) ($customer->state ?? ''));
        $postalCode = trim((string) ($primaryAddress?->postal_code ?: $customer->postal_code ?: ''));
        $areaName = trim((string) ($primaryAddress?->area?->name ?: $primaryAddress?->area_name ?: $customer->area?->name ?: ''));
        $googleMapLink = trim((string) ($primaryAddress?->google_map_link ?: $customer->google_map_link ?: ''));

        $addresses = $customer->addresses->map(fn ($addr) => [
            'id' => $addr->id,
            'address_type' => $addr->address_type ?: 'Home',
            'address_line' => $addr->address_line,
            'area' => $addr->area_name ?: $addr->area?->name,
            'postal_code' => $addr->postal_code,
            'google_map_link' => $addr->google_map_link,
            'is_primary' => (bool) $addr->is_primary,
        ])->values()->all();

        $pets = $customer->pets
            ->filter(fn ($p) => filled($p->name))
            ->map(fn ($pet) => [
                'name' => (string) $pet->name,
                'pet_type' => $pet->petType?->name ?: null,
                'breed' => $pet->breed?->name ?: null,
                'gender' => $pet->gender ?: null,
                'birth_date' => $pet->birth_date ? (method_exists($pet->birth_date, 'toDateString') ? $pet->birth_date->toDateString() : (string) $pet->birth_date) : null,
            ])->values()->all();

        $instagramId = null;
        try {
            foreach (($customer->custom_fields_map ?? []) as $k => $v) {
                if (stripos((string) $k, 'instagram') !== false && filled($v)) {
                    $instagramId = (string) $v;
                    break;
                }
            }
        } catch (\Throwable) {
            $instagramId = null;
        }

        $payload = [
            'action' => $this->action,
            'customer_id' => $customer->id,
            'customer_code' => $customer->customer_code ?: null,
            'customer_name' => trim((string) ($customer->name ?? 'Customer')) ?: 'Customer',
            'customer_phone' => $phone,
            'customer_email' => $customer->email ?: null,
            'status' => (bool) $customer->status,
            'branch_name' => $customer->branch?->name ?: null,
            'branch_code' => $customer->branch?->erp_code ?: null,
            'street_address' => $streetAddress ?: null,
            'city' => $city ?: null,
            'state' => $state ?: null,
            'postal_code' => $postalCode ?: null,
            'area' => $areaName ?: null,
            'google_map_link' => $googleMapLink ?: null,
            'gst_no' => $customer->gst_no ?: null,
            'instagram_id' => $instagramId,
            'payment_mode' => $customer->payment_mode ?: 'Cash Only',
            'is_credit_allowed' => $customer->isCreditAllowed(),
            'credit_limit' => (float) $customer->credit_limit,
            'credit_balance' => (float) $customer->credit_balance,
            'credit_days' => (int) $customer->credit_days,
            'addresses' => $addresses,
            'pets' => $pets,
        ];

        try {
            $response = Http::withToken($token)->timeout(8)->post($url, $payload);

            if ($response->successful()) {
                Log::info("SyncCustomerToFollowUpJob: Synced customer #{$customer->id} ({$this->action}) to Follow-up CRM.");
            } else {
                Log::warning("SyncCustomerToFollowUpJob: HTTP {$response->status()} for customer #{$customer->id}: " . $response->body());
                if ($response->serverError()) {
                    throw new \RuntimeException("Server error from Follow-up CRM (HTTP {$response->status()})");
                }
            }
        } catch (\Throwable $e) {
            Log::error("SyncCustomerToFollowUpJob: Failed for customer #{$customer->id}: " . $e->getMessage());
            throw $e;
        }
    }

    private function sanitizePhone(?string $rawPhone): ?string
    {
        if (blank($rawPhone)) {
            return null;
        }
        $digits = preg_replace('/\D+/', '', (string) $rawPhone);
        if (strlen($digits) >= 10) {
            return substr($digits, -10);
        }
        return null;
    }
}
