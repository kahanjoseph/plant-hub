<?php

return [
    'ingest_token' => env('DEER_INGEST_TOKEN'),
    'live_url' => env('DEER_LIVE_URL', 'http://127.0.0.1:18888'),
    'playback_url' => env('DEER_PLAYBACK_URL', 'http://127.0.0.1:19996'),
    'camera_control' => [
        'url' => env('DEER_CAMERA_CONTROL_URL', ''),
        'operator_id' => (int) env('DEER_CAMERA_CONTROL_OPERATOR_ID', 0),
    ],
    'clips_path' => env('DEER_CLIPS_PATH', storage_path('app/private/deer-clips')),
    'clip_budget_bytes' => 10 * 1024 ** 3,
    'training_frames_path' => env('DEER_TRAINING_FRAMES_PATH', storage_path('app/private/deer-training-frames')),
    'reserve_bytes' => 20 * 1024 ** 3,
    'ffmpeg' => env('DEER_FFMPEG', 'ffmpeg'),
    'telegram' => [
        'enabled' => env('DEER_TELEGRAM_ENABLED', false),
        'token' => env('DEER_TELEGRAM_TOKEN'),
        'chat_id' => env('DEER_TELEGRAM_CHAT_ID'),
    ],
];
