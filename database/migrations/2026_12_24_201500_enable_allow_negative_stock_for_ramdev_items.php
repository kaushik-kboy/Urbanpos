<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('items') && Schema::hasColumn('items', 'allow_negative_stock')) {
            DB::table('items')->update(['allow_negative_stock' => true]);
        }
    }

    public function down(): void
    {
        // Intentionally left as no-op to avoid breaking existing negative-stock billing items.
    }
};
