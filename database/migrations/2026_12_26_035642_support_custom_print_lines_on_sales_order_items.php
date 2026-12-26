<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_order_items', function (Blueprint $table): void {
            $table->unsignedBigInteger('inventory_item_id')->nullable()->change();
            $table->foreignId('cost_estimate_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('description')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('sales_order_items')->whereNull('inventory_item_id')->exists()) {
            throw new RuntimeException('Archive custom print lines before restoring the stock-only schema.');
        }
        Schema::table('sales_order_items', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('cost_estimate_id');
            $table->dropColumn('description');
            $table->unsignedBigInteger('inventory_item_id')->change();
        });
    }
};
