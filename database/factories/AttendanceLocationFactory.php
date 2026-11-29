<?php

namespace Database\Factories;

use App\Models\AttendanceLocation;
use App\Models\Office;
use Illuminate\Database\Eloquent\Factories\Factory;

class AttendanceLocationFactory extends Factory
{
    protected $model = AttendanceLocation::class;

    public function definition(): array
    {
        return ['office_id' => Office::factory(), 'name' => 'Titik uji', 'latitude' => -7.0, 'longitude' => 110.4, 'radius_m' => 100, 'active' => true];
    }
}
