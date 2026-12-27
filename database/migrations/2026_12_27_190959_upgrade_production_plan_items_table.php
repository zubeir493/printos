<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('production_plan_items', function (Blueprint $table): void {
            $table->foreignId('job_order_component_id')->nullable()->after('job_order_id')->constrained('job_order_components')->nullOnDelete();
            $table->string('operation_type', 40)->nullable()->after('job_order_component_id');
            $table->date('scheduled_date')->nullable()->after('operation_type');
            $table->decimal('planned_waste_sheets', 15, 2)->default(0)->after('planned_quantity');
            $table->unsignedInteger('planned_setup_minutes')->default(0)->after('planned_rounds');
            $table->unsignedInteger('planned_run_minutes')->default(0)->after('planned_setup_minutes');
            $table->unsignedInteger('planned_minutes')->default(0)->after('planned_run_minutes');
            $table->decimal('planned_machine_cost', 15, 2)->default(0)->after('planned_minutes');
        });
    }

    public function down(): void
    {
        Schema::table('production_plan_items', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('job_order_component_id');
            $table->dropColumn([
                'operation_type',
                'scheduled_date',
                'planned_waste_sheets',
                'planned_setup_minutes',
                'planned_run_minutes',
                'planned_minutes',
                'planned_machine_cost',
            ]);
        });
    }
};
