<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('proformas', function (Blueprint $table): void {
            $table->string('payment_terms')->default('Payment due on delivery');
            $table->decimal('vat_rate', 5, 2)->default(15);
        });
        Schema::table('sales_order_items', function (Blueprint $table): void {
            $table->foreignId('proforma_item_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->decimal('unit_price', 18, 6)->change();
        });
        DB::table('proformas')->whereIn('status', ['approved', 'job_order_created'])->update(['status' => 'accepted']);
        DB::table('proformas')->where('status', 'cancelled')->update(['status' => 'rejected']);
    }

    public function down(): void
    {
        DB::table('proformas')->where('status', 'accepted')->update(['status' => 'approved']);
        DB::table('proformas')->where('status', 'rejected')->update(['status' => 'cancelled']);
        Schema::table('sales_order_items', function (Blueprint $table): void {
            $table->dropForeign(['proforma_item_id']);
            $table->dropUnique(['proforma_item_id']);
            $table->dropColumn('proforma_item_id');
            $table->decimal('unit_price', 12, 2)->change();
        });
        Schema::table('proformas', fn (Blueprint $table) => $table->dropColumn(['payment_terms', 'vat_rate']));
    }
};
