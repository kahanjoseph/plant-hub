<?php

return [
    'ingest_token' => env('DEER_INGEST_TOKEN'),
    'playback_url' => env('DEER_PLAYBACK_URL', 'http://127.0.0.1:19996'),
    'clips_path' => env('DEER_CLIPS_PATH', storage_path('app/private/deer-clips')),
    'clip_budget_bytes' => 10 * 1024 ** 3,
    'reserve_bytes' => 20 * 1024 ** 3,
    'ffmpeg' => env('DEER_FFMPEG', 'ffmpeg'),
    'telegram' => [
        'enabled' => env('DEER_TELEGRAM_ENABLED', false),
        'token' => env('DEER_TELEGRAM_TOKEN'),
        'chat_id' => env('DEER_TELEGRAM_CHAT_ID'),
    ],
];
