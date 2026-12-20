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
        Schema::table('job_orders', function (Blueprint $table) {
            $table->unsignedBigInteger('source_estimate_id')->nullable()->after('cost_estimate_id')->index();
            $table->json('machine_plan')->nullable()->after('estimated_production_costs');
            $table->json('calculation_snapshot')->nullable()->after('machine_plan');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('job_orders', function (Blueprint $table) {
            $table->dropIndex(['source_estimate_id']);
            $table->dropColumn(['source_estimate_id', 'machine_plan', 'calculation_snapshot']);
        });
    }
};
