<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('coupons', function (Blueprint $table) {
            if (! Schema::hasColumn('coupons', 'whatsapp_template_name')) {
                $table->string('whatsapp_template_name', 120)->nullable()->after('whatsapp_template');
            }
        });
    }

    public function down(): void
    {
        Schema::table('coupons', function (Blueprint $table) {
            if (Schema::hasColumn('coupons', 'whatsapp_template_name')) {
                $table->dropColumn('whatsapp_template_name');
            }
        });
    }
};
