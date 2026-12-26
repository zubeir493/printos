<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('job_order_components', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('job_order_id')->constrained()->cascadeOnDelete();
            $table->string('name')->default('Main');
            $table->unsignedTinyInteger('sort')->default(1);
            $table->foreignId('inventory_item_id')->nullable()->constrained()->restrictOnDelete();
            $table->decimal('flat_width', 10, 2)->nullable();
            $table->decimal('flat_height', 10, 2)->nullable();
            $table->unsignedSmallInteger('pages')->nullable();
            $table->unsignedSmallInteger('ups')->default(1);
            $table->unsignedInteger('net_sheets')->default(0);
            $table->unsignedInteger('waste_sheets')->default(0);
            $table->unsignedTinyInteger('colors_front')->default(0);
            $table->unsignedTinyInteger('colors_back')->default(0);
            $table->json('finishing_steps')->nullable();
            $table->string('plate_reference')->nullable();
            $table->foreignId('dieline_id')->nullable()->constrained()->nullOnDelete();
            $table->text('remarks')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('job_order_components');
    }
};
