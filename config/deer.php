<?php

return [
    'ingest_token' => env('DEER_INGEST_TOKEN'),
    'live_url' => env('DEER_LIVE_URL', 'http://127.0.0.1:18888'),
    'playback_url' => env('DEER_PLAYBACK_URL', 'http://127.0.0.1:19996'),
    'camera_control' => [
        'url' => env('DEER_CAMERA_CONTROL_URL', ''),
        'operator_id' => (int) env('DEER_CAMERA_CONTROL_OPERATOR_ID', 0),
    ],
    'fence' => [
        'url' => env('DEER_FENCE_URL', ''),
        'timezone' => env('DEER_FENCE_TIMEZONE', 'America/New_York'),
        'starts_at' => env('DEER_FENCE_STARTS_AT', '21:40'),
        'ends_at' => env('DEER_FENCE_ENDS_AT', '06:40'),
        'human_cooldown_minutes' => (int) env('DEER_FENCE_HUMAN_COOLDOWN_MINUTES', 30),
        'max_on_seconds' => (int) env('DEER_FENCE_MAX_ON_SECONDS', 120),
    ],
    'clips_path' => env('DEER_CLIPS_PATH', storage_path('app/private/deer-clips')),
    'clip_budget_bytes' => 10 * 1024 ** 3,
    'activity_clip_budget_bytes' => 3 * 1024 ** 3,
    'training_frames_path' => env('DEER_TRAINING_FRAMES_PATH', storage_path('app/private/deer-training-frames')),
    'sighting_frames_path' => env('DEER_SIGHTING_FRAMES_PATH', dirname((string) env('DEER_TRAINING_FRAMES_PATH', storage_path('app/private/deer-training-frames'))).'/sighting-frames'),
    'reserve_bytes' => 20 * 1024 ** 3,
    'ffmpeg' => env('DEER_FFMPEG', 'ffmpeg'),
    'python' => env('DEER_PYTHON', '/var/lib/plants-app/detector/venv/bin/python'),

    /*
     * Models a saved clip can be run through from the dashboard. Only the live detector triggers anything.
     * Weights are TorchScript exports; null means SpeciesNet, checked about as often as the live detector manages.
     */
    'models' => [
        'speciesnet' => [
            'name' => 'Current detector (SpeciesNet)',
            'weights' => null,
            'checks_per_second' => 0.5,
            'confidence' => ['deer' => 0.75, 'person' => 0.65],
        ],
        'yard-only-640' => [
            'name' => 'Yard-only 640',
            'weights' => app_path('Deer/models/yard-only-640.torchscript'),
            'checks_per_second' => 2,
            'confidence' => ['deer' => 0.5, 'person' => 0.5],
        ],
        'mixed-640' => [
            'name' => 'Mixed 640',
            'weights' => app_path('Deer/models/mixed-640.torchscript'),
            'checks_per_second' => 2,
            'confidence' => ['deer' => 0.5, 'person' => 0.5],
        ],
    ],
    'telegram' => [
        'enabled' => env('DEER_TELEGRAM_ENABLED', false),
        'token' => env('DEER_TELEGRAM_TOKEN'),
        'chat_id' => env('DEER_TELEGRAM_CHAT_ID'),
    ],
];
