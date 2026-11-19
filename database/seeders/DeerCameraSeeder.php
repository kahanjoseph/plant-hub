<?php

namespace Database\Seeders;

use App\Models\DeerCamera;
use Illuminate\Database\Seeder;

class DeerCameraSeeder extends Seeder
{
    public function run(): void
    {
        DeerCamera::query()->firstOrCreate(['stream_key' => 'camera-01'], ['name' => 'Camera 01']);
    }
}
