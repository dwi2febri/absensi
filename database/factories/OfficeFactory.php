<?php

namespace Database\Factories;

use App\Models\Office;
use Illuminate\Database\Eloquent\Factories\Factory;

class OfficeFactory extends Factory
{
    protected $model = Office::class;

    public function definition(): array
    {
        return ['code' => fake()->unique()->numerify('######'), 'name' => fake()->company(), 'type' => 'KC', 'active' => true];
    }
}
