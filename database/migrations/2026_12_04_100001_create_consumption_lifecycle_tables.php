<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('items', function (Blueprint $table): void {
            if (! Schema::hasColumn('items', 'consumption_category')) {
                $table->string('consumption_category', 40)->nullable()->index()->after('allow_coupon');
            }
            if (! Schema::hasColumn('items', 'pet_species')) {
                $table->string('pet_species', 30)->nullable()->after('consumption_category');
            }
            if (! Schema::hasColumn('items', 'pack_weight_grams')) {
                $table->unsignedInteger('pack_weight_grams')->nullable()->after('pet_species');
            }
            if (! Schema::hasColumn('items', 'default_cycle_days')) {
                $table->unsignedSmallInteger('default_cycle_days')->nullable()->after('pack_weight_grams');
            }
            if (! Schema::hasColumn('items', 'multiply_cycle_by_qty')) {
                $table->boolean('multiply_cycle_by_qty')->default(true)->after('default_cycle_days');
            }
        });

        Schema::table('sales_bill_items', function (Blueprint $table): void {
            if (! Schema::hasColumn('sales_bill_items', 'cycle_days')) {
                $table->unsignedSmallInteger('cycle_days')->nullable()->after('net_amount');
            }
            if (! Schema::hasColumn('sales_bill_items', 'consumption_due_date')) {
                $table->date('consumption_due_date')->nullable()->index()->after('cycle_days');
            }
            if (! Schema::hasColumn('sales_bill_items', 'cycle_source')) {
                $table->string('cycle_source', 30)->nullable()->after('consumption_due_date');
            }
        });

        if (! Schema::hasTable('consumption_reminders')) {
            Schema::create('consumption_reminders', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('customer_id')->constrained('customers')->cascadeOnDelete();
                $table->foreignId('customer_pet_id')->nullable()->constrained('customer_pets')->nullOnDelete();
                $table->foreignId('sales_bill_id')->constrained('sales_bills')->cascadeOnDelete();
                $table->foreignId('sales_bill_item_id')->nullable()->constrained('sales_bill_items')->nullOnDelete();
                $table->foreignId('item_id')->constrained('items')->cascadeOnDelete();
                $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
                $table->string('consumption_category', 40)->index();
                $table->string('pet_species', 30)->nullable();
                $table->string('reminder_stage', 40);
                $table->unsignedSmallInteger('cycle_days');
                $table->string('cycle_source', 30)->default('master');
                $table->date('due_date');
                $table->date('scheduled_for')->index();
                $table->date('escalation_date')->nullable()->index();
                $table->string('status', 40)->default('pending')->index();
                $table->timestamp('sent_at')->nullable();
                $table->string('whatsapp_status', 40)->nullable();
                $table->text('whatsapp_message')->nullable();
                $table->foreignId('called_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('called_at')->nullable();
                $table->string('call_outcome', 120)->nullable();
                $table->text('call_notes')->nullable();
                $table->unsignedBigInteger('cancelled_by_bill_id')->nullable();
                $table->string('cancelled_reason', 120)->nullable();
                $table->unsignedBigInteger('converted_sales_bill_id')->nullable();
                $table->decimal('converted_amount', 12, 2)->default(0);
                $table->timestamp('converted_at')->nullable();
                $table->timestamps();

                $table->index(['customer_id', 'status', 'consumption_category'], 'idx_cr_cust_stat_cat');
                $table->index(['scheduled_for', 'status'], 'idx_cr_sched_stat');
            });
        }

        if (! Schema::hasTable('consumption_reminder_logs')) {
            Schema::create('consumption_reminder_logs', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('customer_id')->constrained('customers')->cascadeOnDelete();
                $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
                $table->foreignId('consumption_reminder_id')->nullable()->constrained('consumption_reminders')->nullOnDelete();
                $table->string('channel', 30); // whatsapp | dry_run | call
                $table->string('template_name', 120)->nullable();
                $table->string('pet_name', 120)->nullable();
                $table->text('message_preview');
                $table->string('status', 30)->index(); // sent | dry_run | failed | skipped
                $table->text('error_message')->nullable();
                $table->date('sent_date')->index();
                $table->timestamp('dispatched_at')->nullable();
                $table->timestamps();

                $table->index(['customer_id', 'sent_date', 'channel'], 'idx_crl_cust_date_chan');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('consumption_reminder_logs');
        Schema::dropIfExists('consumption_reminders');

        Schema::table('sales_bill_items', function (Blueprint $table): void {
            foreach (['cycle_source', 'consumption_due_date', 'cycle_days'] as $col) {
                if (Schema::hasColumn('sales_bill_items', $col)) {
                    $table->dropColumn($col);
                }
            }
        });

        Schema::table('items', function (Blueprint $table): void {
            foreach (['multiply_cycle_by_qty', 'default_cycle_days', 'pack_weight_grams', 'pet_species', 'consumption_category'] as $col) {
                if (Schema::hasColumn('items', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
