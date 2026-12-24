<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('items', 'branch_id')) {
            Schema::table('items', function (Blueprint $table) {
                $table->unsignedBigInteger('branch_id')->nullable()->after('id')->index();
            });
        }

        // Replace global unique indexes on ean_upc_code and item_code with branch-scoped unique indexes
        Schema::table('items', function (Blueprint $table) {
            try {
                $table->dropUnique(['ean_upc_code']);
            } catch (\Throwable) {
            }
            try {
                $table->dropUnique(['item_code']);
            } catch (\Throwable) {
            }
        });

        Schema::table('items', function (Blueprint $table) {
            try {
                $table->unique(['branch_id', 'ean_upc_code'], 'items_branch_ean_unique');
            } catch (\Throwable) {
            }
            try {
                $table->unique(['branch_id', 'item_code'], 'items_branch_item_code_unique');
            } catch (\Throwable) {
            }
        });

        $firstBranch = DB::table('branches')->orderBy('id')->first();
        if ($firstBranch) {
            $firstBranchId = (int) $firstBranch->id;

            DB::table('items')->whereNull('branch_id')->update(['branch_id' => $firstBranchId]);
            DB::table('customers')->whereNull('branch_id')->update(['branch_id' => $firstBranchId]);

            if (Schema::hasColumn('suppliers', 'branch_id')) {
                DB::table('suppliers')->whereNull('branch_id')->update(['branch_id' => $firstBranchId]);
            }
            if (Schema::hasColumn('ledgers', 'branch_id')) {
                DB::table('ledgers')->whereNull('branch_id')->update(['branch_id' => $firstBranchId]);
            }

            // In a live DB that only has Branch 1 so far, provision Branch 2: Shri Ramdev Car Accessory
            if (DB::table('branches')->count() === 1) {
                $shriExists = DB::table('branches')
                    ->whereRaw('LOWER(name) LIKE ?', ['%shri ramdev%'])
                    ->exists();

                if (! $shriExists) {
                    $now = now();
                    $branch2Id = DB::table('branches')->insertGetId([
                        'name' => 'Shri Ramdev Car Accessory',
                        'state' => $firstBranch->state ?? 'Gujarat',
                        'country' => $firstBranch->country ?? 'India',
                        'language' => $firstBranch->language ?? 'ENGLISH',
                        'business_type' => 'BRANCH',
                        'country_code' => $firstBranch->country_code ?? '1',
                        'gst_type' => $firstBranch->gst_type ?? 'Regular',
                        'gst_filing' => $firstBranch->gst_filing ?? 'Monthly',
                        'gst_billing_enabled' => $firstBranch->gst_billing_enabled ?? true,
                        'status' => true,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);

                    // Copy active sales_types from Branch 1 so POS Sales Bill Type works out of the box
                    if (Schema::hasTable('sales_types')) {
                        $branch1Types = DB::table('sales_types')
                            ->where('branch_id', $firstBranchId)
                            ->where('status', true)
                            ->get();

                        if ($branch1Types->isNotEmpty()) {
                            foreach ($branch1Types as $st) {
                                DB::table('sales_types')->insert([
                                    'branch_id' => $branch2Id,
                                    'name' => $st->name,
                                    'code' => $st->code ?? null,
                                    'status' => true,
                                    'created_at' => $now,
                                    'updated_at' => $now,
                                ]);
                            }
                        } else {
                            foreach (['Retail', 'Wholesale'] as $defaultType) {
                                DB::table('sales_types')->insert([
                                    'branch_id' => $branch2Id,
                                    'name' => $defaultType,
                                    'status' => true,
                                    'created_at' => $now,
                                    'updated_at' => $now,
                                ]);
                            }
                        }
                    }

                    // Ensure Branch 2 has a default Cash Account customer
                    $hasCashCust = DB::table('customers')
                        ->where('branch_id', $branch2Id)
                        ->exists();
                    if (! $hasCashCust) {
                        $custId = DB::table('customers')->insertGetId([
                            'branch_id' => $branch2Id,
                            'name' => 'Cash Account',
                            'customer_type' => 'Retail Invoice',
                            'sales_type' => 'Local',
                            'payment_mode' => 'Cash Only',
                            'status' => true,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);

                        $ledgerData = [
                            'name' => 'Cash Account',
                            'ledger_group' => 'Sundry Debtors',
                            'customer_id' => $custId,
                            'status' => true,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ];
                        if (Schema::hasColumn('ledgers', 'branch_id')) {
                            $ledgerData['branch_id'] = $branch2Id;
                        }
                        DB::table('ledgers')->insert($ledgerData);
                    }
                }
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('items', 'branch_id')) {
            Schema::table('items', function (Blueprint $table) {
                try {
                    $table->dropUnique('items_branch_ean_unique');
                } catch (\Throwable) {
                }
                try {
                    $table->dropUnique('items_branch_item_code_unique');
                } catch (\Throwable) {
                }
                $table->dropColumn('branch_id');
            });
        }
    }
};
