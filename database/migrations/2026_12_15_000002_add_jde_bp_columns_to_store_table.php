<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function () {
            Schema::table('store.store', function (Blueprint $table) {
                if (!Schema::hasColumn('store.store', 'header_business_unit')) {
                    $table->string('header_business_unit', 50)->nullable()->after('code');
                }
                if (!Schema::hasColumn('store.store', 'item_business_unit')) {
                    $table->string('item_business_unit', 50)->nullable()->after('header_business_unit');
                }
            });
        });
    }

    public function down(): void
    {
        DB::transaction(function () {
            Schema::table('store.store', function (Blueprint $table) {
                if (Schema::hasColumn('store.store', 'item_business_unit')) {
                    $table->dropColumn('item_business_unit');
                }
                if (Schema::hasColumn('store.store', 'header_business_unit')) {
                    $table->dropColumn('header_business_unit');
                }
            });
        });
    }
};
