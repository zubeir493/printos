<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('production_report_items', function (Blueprint $table): void {
            $table->decimal('actual_waste_sheets', 15, 2)->default(0)->after('actual_quantity');
            $table->unsignedInteger('actual_minutes')->default(0)->after('rounds');
            $table->unsignedInteger('downtime_minutes')->default(0)->after('actual_minutes');
            $table->string('downtime_reason', 40)->nullable()->after('downtime_minutes');
            $table->boolean('is_completed')->default(false)->after('downtime_reason');
        });
    }

    public function down(): void
    {
        Schema::table('production_report_items', function (Blueprint $table): void {
            $table->dropColumn([
                'actual_waste_sheets',
                'actual_minutes',
                'downtime_minutes',
                'downtime_reason',
                'is_completed',
            ]);
        });
    }
};
