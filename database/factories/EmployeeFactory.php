<?php

namespace Database\Factories;

use App\Models\Employee;
use App\Models\Office;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class EmployeeFactory extends Factory
{
    protected $model = Employee::class;

    public function definition(): array
    {
        return ['user_id' => User::factory(), 'office_id' => Office::factory(), 'simpeg_id' => fake()->unique()->uuid(), 'nip' => fake()->unique()->numerify('##########'), 'name' => fake()->name(), 'active' => true];
    }
}
