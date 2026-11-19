<?php

namespace Database\Factories;

use App\Models\DeerCamera;
use App\Models\DeerSighting;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<DeerSighting> */
class DeerSightingFactory extends Factory
{
    public function definition(): array
    {
        return [
            'deer_camera_id' => DeerCamera::factory(),
            'event_id' => (string) Str::uuid(),
            'started_at' => now()->subMinute(),
            'ended_at' => now()->subSeconds(20),
            'confidence' => 0.9,
            'review_status' => 'unreviewed',
            'alert_status' => 'sent',
            'clip_status' => 'pending',
        ];
    }
}
