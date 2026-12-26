<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('job_orders', function (Blueprint $table): void {
            $table->foreignId('sales_order_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('sales_order_item_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->foreignId('parent_job_order_id')->nullable()->constrained('job_orders')->nullOnDelete();
            $table->boolean('is_repeat')->default(false);
            $table->boolean('reuse_tooling')->default(false);
            $table->enum('priority', ['low', 'normal', 'high', 'urgent'])->default('normal');
            $table->json('finishing_summary')->nullable();
            $table->json('spec_snapshot')->nullable();
            $table->foreignId('artwork_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('dieline_id')->nullable()->constrained()->nullOnDelete();
            $table->enum('proof_status', ['not_required', 'pending', 'sent', 'approved'])->default('not_required');
            $table->decimal('advance_amount', 12, 2)->default(0)->change();
        });
    }

    public function down(): void
    {

        Schema::table('job_orders', function (Blueprint $table): void {
            foreach (['sales_order_id', 'sales_order_item_id', 'parent_job_order_id', 'artwork_id', 'dieline_id'] as $foreignKey) {
                $table->dropForeign([$foreignKey]);
                if ($foreignKey === 'sales_order_item_id') {
                    $table->dropUnique([$foreignKey]);
                }
                $table->dropColumn($foreignKey);
            }
            $table->dropColumn(['is_repeat', 'reuse_tooling', 'priority', 'finishing_summary', 'spec_snapshot', 'proof_status']);
        });
    }
};
