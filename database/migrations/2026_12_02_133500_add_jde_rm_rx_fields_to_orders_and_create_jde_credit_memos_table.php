<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('sales.orders', function (Blueprint $table) {
            if (!Schema::hasColumn('sales.orders', 'jde_so_number')) {
                $table->string('jde_so_number', 50)->nullable()->index();
            }
            if (!Schema::hasColumn('sales.orders', 'jde_invoice_number')) {
                $table->string('jde_invoice_number', 50)->nullable()->index();
            }
            if (!Schema::hasColumn('sales.orders', 'jde_rm_number')) {
                $table->string('jde_rm_number', 50)->nullable()->index();
            }
            if (!Schema::hasColumn('sales.orders', 'jde_rm_status')) {
                $table->smallInteger('jde_rm_status')->default(0)->index();
            }
            if (!Schema::hasColumn('sales.orders', 'jde_rm_pushed_at')) {
                $table->timestamp('jde_rm_pushed_at')->nullable();
            }
        });

        if (!Schema::hasTable('sales.jde_credit_memos')) {
            Schema::create('sales.jde_credit_memos', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->uuid('order_id')->index();
                $table->string('order_number', 100)->index();
                $table->uuid('voucher_id')->nullable()->index();
                $table->string('voucher_code', 100)->nullable();
                $table->string('doc_type', 10)->default('RM');
                $table->string('doc_company', 10)->default('11000');
                $table->string('business_unit', 30)->nullable();
                $table->string('customer_number', 30)->nullable();
                $table->string('jde_so_number', 50)->nullable()->index();
                $table->string('jde_invoice_number', 50)->nullable()->index();
                $table->string('jde_rm_number', 50)->nullable()->index();
                $table->string('remark_sku', 100)->nullable();
                $table->decimal('gross_amount', 15, 2)->default(0);
                $table->decimal('taxable_amount', 15, 2)->default(0);
                $table->decimal('tax_amount', 15, 2)->default(0);
                $table->string('reference', 100)->default('VOUCHER IMG');
                $table->string('channel_code', 20)->default('13');
                $table->string('channel_desc', 50)->default('ONLINE');
                $table->date('invoice_date')->nullable();
                $table->date('due_date')->nullable();
                $table->smallInteger('status')->default(0)->index();
                $table->text('error_message')->nullable();
                $table->timestamp('pushed_at')->nullable();
                $table->jsonb('meta')->nullable();
                $table->timestamps();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('sales.jde_credit_memos');

        Schema::table('sales.orders', function (Blueprint $table) {
            $cols = ['jde_so_number', 'jde_invoice_number', 'jde_rm_number', 'jde_rm_status', 'jde_rm_pushed_at'];
            foreach ($cols as $col) {
                if (Schema::hasColumn('sales.orders', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
