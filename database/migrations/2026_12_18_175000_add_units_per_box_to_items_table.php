<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('items', 'units_per_box')) {
            Schema::table('items', function (Blueprint $table) {
                $table->unsignedInteger('units_per_box')->default(1)->after('warranty_months');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('items', 'units_per_box')) {
            Schema::table('items', function (Blueprint $table) {
                $table->dropColumn('units_per_box');
            });
        }
    }
};
