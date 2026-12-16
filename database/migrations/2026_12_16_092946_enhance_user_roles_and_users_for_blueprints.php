<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_roles', function (Blueprint $table): void {
            $table->string('description', 500)->nullable()->after('operational_role');
            $table->foreignId('source_role_id')->nullable()->after('description')->constrained('user_roles')->nullOnDelete();
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->boolean('is_active')->default(true)->after('permission_overrides');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('is_active');
        });

        Schema::table('user_roles', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('source_role_id');
            $table->dropColumn('description');
        });
    }
};
