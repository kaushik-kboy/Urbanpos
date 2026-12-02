<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_transfers', function (Blueprint $table) {
            if (! Schema::hasColumn('stock_transfers', 'dispatched_by')) {
                $table->foreignId('dispatched_by')->nullable()->after('created_by')->constrained('users')->nullOnDelete();
            }
        });

        // Allow 'Requested' status in addition to 'Dispatched', 'Received', 'Cancelled'
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE stock_transfers MODIFY COLUMN status ENUM('Requested', 'Dispatched', 'Received', 'Cancelled') NOT NULL DEFAULT 'Dispatched'");
        } else {
            Schema::table('stock_transfers', function (Blueprint $table) {
                $table->string('status', 30)->default('Dispatched')->change();
            });
        }

        // Backfill dispatched_by for existing Dispatched/Received transfers
        try {
            DB::table('stock_transfers')
                ->whereIn('status', ['Dispatched', 'Received'])
                ->whereNull('dispatched_by')
                ->whereNotNull('created_by')
                ->update(['dispatched_by' => DB::raw('created_by')]);
        } catch (\Throwable $e) {
            // Ignore if table empty or not ready
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement("UPDATE stock_transfers SET status = 'Cancelled' WHERE status = 'Requested'");
            DB::statement("ALTER TABLE stock_transfers MODIFY COLUMN status ENUM('Dispatched', 'Received', 'Cancelled') NOT NULL DEFAULT 'Dispatched'");
        }

        Schema::table('stock_transfers', function (Blueprint $table) {
            if (Schema::hasColumn('stock_transfers', 'dispatched_by')) {
                $table->dropConstrainedForeignId('dispatched_by');
            }
        });
    }
};
