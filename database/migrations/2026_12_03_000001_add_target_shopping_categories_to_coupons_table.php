<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('coupons', function (Blueprint $table) {
            if (! Schema::hasColumn('coupons', 'target_shopping_categories')) {
                $table->json('target_shopping_categories')->nullable()->after('target_followup_days');
            }
        });
    }

    public function down(): void
    {
        Schema::table('coupons', function (Blueprint $table) {
            if (Schema::hasColumn('coupons', 'target_shopping_categories')) {
                $table->dropColumn('target_shopping_categories');
            }
        });
    }
};
