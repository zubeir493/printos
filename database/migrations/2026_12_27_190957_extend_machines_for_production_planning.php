<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('machines', function (Blueprint $table): void {
            if (! Schema::hasColumn('machines', 'electricity_cost')) {
                $table->decimal('electricity_cost', 12, 2)->default(0)->after('hourly_cost');
            }
            if (! Schema::hasColumn('machines', 'supported_materials')) {
                $table->json('supported_materials')->nullable()->after('electricity_cost');
            }
            if (! Schema::hasColumn('machines', 'weekly_capacity_minutes')) {
                $table->unsignedInteger('weekly_capacity_minutes')->default(2640)->after('baseline_rounds_per_week');
            }
            if (! Schema::hasColumn('machines', 'daily_capacity_minutes')) {
                $table->unsignedInteger('daily_capacity_minutes')->default(480)->after('weekly_capacity_minutes');
            }
        });
    }

    public function down(): void
    {
        Schema::table('machines', function (Blueprint $table): void {
            $columns = array_values(array_filter([
                Schema::hasColumn('machines', 'electricity_cost') ? 'electricity_cost' : null,
                Schema::hasColumn('machines', 'supported_materials') ? 'supported_materials' : null,
                Schema::hasColumn('machines', 'weekly_capacity_minutes') ? 'weekly_capacity_minutes' : null,
                Schema::hasColumn('machines', 'daily_capacity_minutes') ? 'daily_capacity_minutes' : null,
            ]));

            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });
    }
};
