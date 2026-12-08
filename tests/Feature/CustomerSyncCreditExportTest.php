<?php

namespace Tests\Feature;

use App\Jobs\SyncCustomerToFollowUpJob;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\CustomerType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CustomerSyncCreditExportTest extends TestCase
{
    use RefreshDatabase;

    public function test_internal_customer_search_and_sync_job_include_credit_master_fields(): void
    {
        config([
            'services.followup_sync.enabled'      => true,
            'services.followup_sync.token'        => 'sync-secret-token',
            'services.followup_sync.customer_url' => 'https://crm.example.test/api/v1/internal/pos-sync/customer',
            'services.followup_sync.allowed_ips'  => ['*'],
        ]);

        $branch = Branch::create(['name' => 'Motera Branch', 'code' => 'MOT', 'status' => true]);
        CustomerType::firstOrCreate(['name' => 'Regular'], ['status' => true]);

        $cashCustomer = Customer::create([
            'name'           => 'Neha Cash',
            'mobile'         => '9876599901',
            'branch_id'      => $branch->id,
            'status'         => true,
            'payment_mode'   => 'Cash Only',
            'credit_limit'   => 0,
            'credit_balance' => 0,
            'credit_days'    => 0,
        ]);

        $creditCustomer = Customer::create([
            'name'           => 'Vikram Credit',
            'mobile'         => '9876599902',
            'branch_id'      => $branch->id,
            'status'         => true,
            'payment_mode'   => 'Both Cash and Credit',
            'credit_limit'   => 18000,
            'credit_balance' => 1500,
            'credit_days'    => 30,
        ]);

        // 1. Internal search API exports accurate credit flags & limits
        $respCash = $this->withHeaders([
            'Authorization' => 'Bearer sync-secret-token',
        ])->getJson('/api/v1/internal/pos-sync/customers?q=9876599901');

        $respCash->assertOk()
            ->assertJsonPath('customers.0.payment_mode', 'Cash Only')
            ->assertJsonPath('customers.0.is_credit_allowed', false);

        $respCredit = $this->withHeaders([
            'Authorization' => 'Bearer sync-secret-token',
        ])->getJson('/api/v1/internal/pos-sync/customers?q=9876599902');

        $respCredit->assertOk()
            ->assertJsonPath('customers.0.payment_mode', 'Both Cash and Credit')
            ->assertJsonPath('customers.0.is_credit_allowed', true)
            ->assertJsonPath('customers.0.credit_limit', 18000);

        // 2. SyncCustomerToFollowUpJob sends credit metadata to CRM
        Http::fake([
            'https://crm.example.test/api/v1/internal/pos-sync/customer' => Http::response(['success' => true], 200),
        ]);

        (new SyncCustomerToFollowUpJob($creditCustomer->id, 'update'))->handle();

        Http::assertSent(function ($request) use ($cashCustomer, $creditCustomer) {
            $data = $request->data();

            return $data['customer_id'] === $creditCustomer->id
                && $data['payment_mode'] === 'Both Cash and Credit'
                && $data['is_credit_allowed'] === true
                && (float) $data['credit_limit'] === 18000.0
                && (float) $data['credit_balance'] === 1500.0
                && (int) $data['credit_days'] === 30;
        });
    }
}
