<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('coupons', function (Blueprint $table) {
            if (! Schema::hasColumn('coupons', 'branch_id')) {
                $table->unsignedBigInteger('branch_id')->nullable()->after('id')->index();
            }
        });

        Schema::table('customer_coupons', function (Blueprint $table) {
            if (! Schema::hasColumn('customer_coupons', 'branch_id')) {
                $table->unsignedBigInteger('branch_id')->nullable()->after('customer_id')->index();
            }
        });
    }

    public function down(): void
    {
        Schema::table('customer_coupons', function (Blueprint $table) {
            $table->dropColumn('branch_id');
        });
        Schema::table('coupons', function (Blueprint $table) {
            $table->dropColumn('branch_id');
        });
    }
};
