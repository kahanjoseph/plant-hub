<?php

namespace Database\Factories;

use App\Models\DeerTrainingFrameLabel;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<DeerTrainingFrameLabel> */
class DeerTrainingFrameLabelFactory extends Factory
{
    public function definition(): array
    {
        $observedAt = now()->subHour()->startOfSecond();

        return [
            'file' => 'camera-01_'.$observedAt->format('Ymd\THis').'_'.fake()->unique()->numerify('###').'_deer.jpg',
            'camera' => 'camera-01',
            'observed_at' => $observedAt,
            'detector_kind' => 'deer',
            'label' => 'deer',
            'deer_count' => 1,
        ];
    }

    public function notDeer(): static
    {
        return $this->state(['label' => 'other-animal', 'deer_count' => null]);
    }
}
