<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('suppliers', 'branch_id')) {
            Schema::table('suppliers', function (Blueprint $table) {
                $table->unsignedBigInteger('branch_id')->nullable()->after('id')->index();
            });
            if (DB::table('branches')->where('id', 1)->exists()) {
                DB::table('suppliers')->whereNull('branch_id')->update(['branch_id' => 1]);
            }
        }

        if (! Schema::hasColumn('ledgers', 'branch_id')) {
            Schema::table('ledgers', function (Blueprint $table) {
                $table->unsignedBigInteger('branch_id')->nullable()->after('id')->index();
            });
            if (DB::table('branches')->where('id', 1)->exists()) {
                DB::table('ledgers')->whereNull('branch_id')->update(['branch_id' => 1]);
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('suppliers', 'branch_id')) {
            Schema::table('suppliers', function (Blueprint $table) {
                $table->dropColumn('branch_id');
            });
        }
        if (Schema::hasColumn('ledgers', 'branch_id')) {
            Schema::table('ledgers', function (Blueprint $table) {
                $table->dropColumn('branch_id');
            });
        }
    }
};
