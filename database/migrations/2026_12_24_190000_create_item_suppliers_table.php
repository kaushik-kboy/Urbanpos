<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('item_suppliers')) {
            Schema::create('item_suppliers', function (Blueprint $table) {
                $table->id();
                $table->foreignId('item_id')->constrained('items')->cascadeOnDelete();
                $table->foreignId('supplier_id')->constrained('suppliers')->cascadeOnDelete();
                $table->boolean('is_primary')->default(false);
                $table->decimal('last_cost_price', 12, 2)->nullable();
                $table->timestamps();

                $table->unique(['item_id', 'supplier_id']);
                $table->index(['supplier_id', 'item_id']);
            });
        }

        // Backfill existing primary supplier_id from items into item_suppliers
        $now = now();
        DB::table('items')
            ->whereNotNull('supplier_id')
            ->orderBy('id')
            ->select(['id', 'supplier_id', 'cost_price'])
            ->chunkById(500, function ($items) use ($now) {
                $rows = [];
                foreach ($items as $it) {
                    $rows[] = [
                        'item_id' => $it->id,
                        'supplier_id' => $it->supplier_id,
                        'is_primary' => true,
                        'last_cost_price' => $it->cost_price ?: null,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
                if ($rows) {
                    DB::table('item_suppliers')->insertOrIgnore($rows);
                }
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('item_suppliers');
    }
};
