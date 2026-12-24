<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            if (! Schema::hasColumn('branches', 'gst_billing_enabled')) {
                $table->boolean('gst_billing_enabled')->default(true)->after('gst_filing');
            }
        });

        // Default RAMDEV CAR ACCESSORIES (Branch #1) to Without-GST (Estimate) mode
        DB::table('branches')
            ->where('id', 1)
            ->where('name', 'like', '%RAMDEV%')
            ->update(['gst_billing_enabled' => false]);
    }

    public function down(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            if (Schema::hasColumn('branches', 'gst_billing_enabled')) {
                $table->dropColumn('gst_billing_enabled');
            }
        });
    }
};
