<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('role_blueprints', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->unique();
            $table->string('base_role')->nullable()->unique();
            $table->json('permissions');
            $table->timestamps();
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->foreignId('role_blueprint_id')->nullable()->constrained()->restrictOnDelete();
            $table->json('permission_overrides')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('role_blueprint_id');
            $table->dropColumn('permission_overrides');
        });

        Schema::dropIfExists('role_blueprints');
    }
};
