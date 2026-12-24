<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            DB::statement("ALTER TABLE `customers` MODIFY COLUMN `customer_type` VARCHAR(100) NULL DEFAULT 'RETAIL INVOICE'");
        }
    }

    public function down(): void
    {
        // Keep VARCHAR(100) to avoid truncating existing customer_type values.
    }
};
