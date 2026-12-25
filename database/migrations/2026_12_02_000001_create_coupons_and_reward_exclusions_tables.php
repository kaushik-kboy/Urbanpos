<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('coupons', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('code_prefix', 32)->nullable();
            $table->string('scope', 20)->default('bill'); // bill, item, brand, category
            $table->string('discount_type', 20)->default('flat'); // flat, percent
            $table->decimal('discount_value', 10, 2);
            $table->decimal('max_discount_cap', 10, 2)->nullable();
            $table->decimal('min_bill_amount', 10, 2)->default(0);
            $table->string('channel', 20)->default('both'); // retail, spa, both
            $table->string('trigger_type', 30)->default('manual'); // manual, first_visit, second_visit, spa_cross_sell, followup_cycle
            $table->decimal('trigger_min_bill', 10, 2)->nullable();
            $table->unsignedInteger('target_followup_days')->nullable(); // 30 or 45
            $table->unsignedInteger('valid_days')->default(30);
            $table->date('starts_at')->nullable();
            $table->date('ends_at')->nullable();
            $table->boolean('allow_with_loyalty')->default(false);
            $table->text('whatsapp_template')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });

        Schema::create('coupon_targets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('coupon_id')->constrained('coupons')->cascadeOnDelete();
            $table->string('target_type', 20); // item, brand, category
            $table->unsignedBigInteger('target_id');
            $table->boolean('is_excluded')->default(false);
            $table->timestamps();
            $table->index(['coupon_id', 'target_type', 'is_excluded']);
        });

        Schema::create('customer_coupons', function (Blueprint $table) {
            $table->id();
            $table->foreignId('coupon_id')->constrained('coupons')->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained('customers')->cascadeOnDelete();
            $table->string('unique_code', 64)->unique();
            $table->string('status', 20)->default('active'); // active, used, expired, cancelled
            $table->dateTime('issued_at');
            $table->date('expires_at')->nullable();
            $table->dateTime('used_at')->nullable();
            $table->unsignedBigInteger('used_sales_bill_id')->nullable();
            $table->unsignedBigInteger('issued_for_bill_id')->nullable();
            $table->dateTime('whatsapp_sent_at')->nullable();
            $table->string('whatsapp_error')->nullable();
            $table->timestamps();
            $table->index(['customer_id', 'status', 'expires_at']);
        });

        Schema::table('items', function (Blueprint $table) {
            if (! Schema::hasColumn('items', 'allow_coupon')) {
                $table->boolean('allow_coupon')->default(true)->after('status');
            }
        });

        Schema::table('customers', function (Blueprint $table) {
            if (! Schema::hasColumn('customers', 'exclude_from_rewards')) {
                $table->boolean('exclude_from_rewards')->default(false)->after('status');
            }
        });

        Schema::table('sales_bills', function (Blueprint $table) {
            if (! Schema::hasColumn('sales_bills', 'customer_coupon_id')) {
                $table->unsignedBigInteger('customer_coupon_id')->nullable()->after('bill_discount');
                $table->string('coupon_code', 64)->nullable()->after('customer_coupon_id');
                $table->decimal('coupon_discount', 12, 2)->default(0)->after('coupon_code');
            }
        });
    }

    public function down(): void
    {
        Schema::table('sales_bills', function (Blueprint $table) {
            $table->dropColumn(['customer_coupon_id', 'coupon_code', 'coupon_discount']);
        });
        Schema::table('customers', function (Blueprint $table) {
            $table->dropColumn('exclude_from_rewards');
        });
        Schema::table('items', function (Blueprint $table) {
            $table->dropColumn('allow_coupon');
        });
        Schema::dropIfExists('customer_coupons');
        Schema::dropIfExists('coupon_targets');
        Schema::dropIfExists('coupons');
    }
};
