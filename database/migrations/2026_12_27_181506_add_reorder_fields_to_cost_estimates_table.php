<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cost_estimates', function (Blueprint $table): void {
            $table->foreignId('parent_job_order_id')->nullable()->after('partner_id')->constrained('job_orders')->nullOnDelete();
            $table->boolean('reuse_tooling')->default(false)->after('parent_job_order_id');
            $table->foreignId('artwork_id')->nullable()->after('reuse_tooling')->constrained()->nullOnDelete();
            $table->foreignId('dieline_id')->nullable()->after('artwork_id')->constrained()->nullOnDelete();
            $table->json('price_comparison')->nullable()->after('calculation_snapshot');
        });
    }

    public function down(): void
    {
        Schema::table('cost_estimates', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('dieline_id');
            $table->dropConstrainedForeignId('artwork_id');
            $table->dropConstrainedForeignId('parent_job_order_id');
            $table->dropColumn(['reuse_tooling', 'price_comparison']);
        });
    }
};
