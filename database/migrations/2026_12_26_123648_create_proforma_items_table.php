<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('proforma_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('proforma_id')->constrained()->cascadeOnDelete();
            $table->foreignId('cost_estimate_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->string('description');
            $table->unsignedInteger('quantity');
            $table->decimal('unit_price', 18, 6);
            $table->decimal('total', 15, 2);
            $table->string('size')->nullable();
            $table->json('paper')->nullable();
            $table->json('deliverables')->nullable();
            $table->text('instructions')->nullable();
            $table->timestamps();
        });

        DB::table('proforma_tasks as t')->join('proformas as p', 'p.id', '=', 't.proforma_id')
            ->select('t.id', 't.proforma_id', 't.name', 't.quantity', 't.unit_price', 't.task_cost', 't.size', 't.paper', 't.deliverables', 't.instructions', 'p.cost_estimate_id')
            ->chunkById(200, function ($rows): void {
                foreach ($rows as $row) {
                    $estimateId = $row->cost_estimate_id;
                    if ($estimateId && DB::table('proforma_items')->where('cost_estimate_id', $estimateId)->exists()) {
                        $estimateId = null;
                    }
                    DB::table('proforma_items')->insert([
                        'id' => $row->id, 'proforma_id' => $row->proforma_id, 'cost_estimate_id' => $estimateId,
                        'description' => $row->name, 'quantity' => $row->quantity, 'unit_price' => $row->unit_price, 'total' => $row->task_cost,
                        'size' => $row->size, 'paper' => $row->paper, 'deliverables' => $row->deliverables, 'instructions' => $row->instructions,
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
            }, 't.id', 'id');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('proforma_items');
    }
};
