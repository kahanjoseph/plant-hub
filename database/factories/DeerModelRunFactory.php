<?php

namespace Database\Factories;

use App\Models\DeerModelRun;
use App\Models\DeerSighting;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<DeerModelRun> */
class DeerModelRunFactory extends Factory
{
    public function definition(): array
    {
        return [
            'deer_sighting_id' => DeerSighting::factory(),
            'model' => 'yard-only-640',
            'status' => 'pending',
        ];
    }
}
