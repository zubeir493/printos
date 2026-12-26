<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table): void {
            if (Schema::getConnection()->getDriverName() === 'sqlite') {
                DB::statement('ALTER TABLE payments ADD COLUMN sales_order_id INTEGER REFERENCES sales_orders(id) ON DELETE RESTRICT');
            } else {
                $table->foreignId('sales_order_id')->nullable()->constrained()->restrictOnDelete();
            }
            $table->text('notes')->nullable();
        });
    }

    public function down(): void
    {

        Schema::table('payments', function (Blueprint $table): void {
            if (Schema::getConnection()->getDriverName() === 'sqlite') {
                DB::statement('ALTER TABLE payments DROP COLUMN sales_order_id');
            } else {
                $table->dropConstrainedForeignId('sales_order_id');
            }
            $table->dropColumn('notes');
        });
    }
};
