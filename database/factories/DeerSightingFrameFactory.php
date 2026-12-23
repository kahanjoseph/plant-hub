<?php

namespace Database\Factories;

use App\Models\DeerSighting;
use App\Models\DeerSightingFrame;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DeerSightingFrame>
 */
class DeerSightingFrameFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'deer_sighting_id' => DeerSighting::factory(),
            'position' => 1,
            'observed_at' => now()->subMinute(),
            'deer_confidence' => 0.91,
            'guesses' => [
                ['label' => 'a1;mammalia;artiodactyla;cervidae;odocoileus;virginianus;white-tailed deer', 'score' => 0.91],
                ['label' => 'b2;;;;;;blank', 'score' => 0.06],
            ],
        ];
    }
}
