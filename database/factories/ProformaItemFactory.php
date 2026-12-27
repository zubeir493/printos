<?php

namespace Database\Factories;

use App\Models\Proforma;
use Illuminate\Database\Eloquent\Factories\Factory;

class ProformaItemFactory extends Factory
{
    public function definition(): array
    {
        return ['proforma_id' => Proforma::factory(), 'description' => fake()->words(3, true), 'quantity' => 100, 'unit_price' => 10, 'total' => 1000];
    }
}
