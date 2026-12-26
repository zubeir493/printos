<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_orders', function (Blueprint $table): void {
            $table->unsignedBigInteger('warehouse_id')->nullable()->change();
            $table->foreignId('proforma_id')->nullable()->constrained()->restrictOnDelete();
            $table->date('promised_delivery_date')->nullable();
            $table->decimal('discount_amount', 15, 2)->default(0);
            $table->decimal('vat_rate', 5, 2)->default(15);
            $table->decimal('advance_required', 15, 2)->default(0);
            $table->enum('payment_status', ['unpaid', 'partial', 'paid'])->default('unpaid');
            $table->string('fiscal_receipt_number')->nullable();
            $table->string('mor_irn')->nullable();
            $table->text('remarks')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->softDeletes();
            $table->enum('status', ['draft', 'deposit_received', 'submitted', 'void', 'confirmed', 'in_production', 'ready', 'partially_delivered', 'completed', 'cancelled'])->default('draft')->change();
        });
    }

    public function down(): void
    {
        if (DB::table('sales_orders')->whereNull('warehouse_id')->exists()) {
            throw new RuntimeException('Assign warehouses to custom orders before rolling back.');
        }
        DB::table('sales_orders')->whereIn('status', ['confirmed', 'in_production', 'ready', 'partially_delivered'])->update(['status' => 'submitted']);
        DB::table('sales_orders')->where('status', 'cancelled')->update(['status' => 'void']);
        Schema::table('sales_orders', function (Blueprint $table): void {
            $table->unsignedBigInteger('warehouse_id')->change();
            $table->dropConstrainedForeignId('proforma_id');
            $table->dropConstrainedForeignId('created_by');
            $table->dropColumn(['promised_delivery_date', 'discount_amount', 'vat_rate', 'advance_required', 'payment_status', 'fiscal_receipt_number', 'mor_irn', 'remarks', 'deleted_at']);
            $table->enum('status', ['draft', 'deposit_received', 'submitted', 'completed', 'void'])->default('draft')->change();
        });
    }
};
