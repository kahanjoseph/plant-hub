<?php

namespace Database\Factories;

use App\Models\DeerCamera;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<DeerCamera> */
class DeerCameraFactory extends Factory
{
    public function definition(): array
    {
        $number = fake()->unique()->numberBetween(1, 999);

        return [
            'name' => 'Camera '.$number,
            'stream_key' => 'camera-'.$number,
        ];
    }
}
