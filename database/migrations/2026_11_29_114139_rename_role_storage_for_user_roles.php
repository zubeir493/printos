<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::rename('role_blueprints', 'user_roles');

        Schema::table('users', function (Blueprint $table): void {
            $table->renameColumn('role_blueprint_id', 'user_role_id');
        });

        Schema::table('user_roles', function (Blueprint $table): void {
            $table->string('operational_role')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('user_roles', function (Blueprint $table): void {
            $table->dropColumn('operational_role');
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->renameColumn('user_role_id', 'role_blueprint_id');
        });

        Schema::rename('user_roles', 'role_blueprints');
    }
};
