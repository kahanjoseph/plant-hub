<?php

namespace App\Jobs;

use App\Deer\CameraControls;
use App\Deer\Deterrent;
use App\Models\DeerSighting;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;

class RunDeerDeterrent implements ShouldQueue
{
    use Queueable;

    public const QUEUE = 'deer-deterrents';

    public int $tries = 1;

    public int $timeout = 30;

    public function __construct(public int $sightingId, public string $armingSession) {}

    public static function enqueue(DeerSighting $sighting, string $armingSession): void
    {
        Bus::dispatch((new self($sighting->id, $armingSession))->onConnection('database')->onQueue(self::QUEUE)->beforeCommit());
    }

    public function handle(CameraControls $camera): void
    {
        if (Deterrent::armedSession() !== $this->armingSession || ! CameraControls::configured()) {
            return;
        }

        $sighting = DeerSighting::query()->with('camera')->find($this->sightingId);
        if ($sighting === null || $sighting->ended_at !== null || $sighting->camera->stream_key !== CameraControls::STREAM_KEY
            || $sighting->event_id === null || $sighting->review_status === 'false-positive' || ! Deterrent::isFresh($sighting->triggeredAt())) {
            return;
        }

        $lock = Cache::lock(CameraControls::CONTROL_LOCK, 40);
        if (! $lock->get()) {
            return;
        }

        try {
            $camera->restoreDeterrentSettings();
            if (Deterrent::armedSession() !== $this->armingSession || ! Deterrent::isFresh($sighting->triggeredAt())
                || ! Cache::add('deer:deterrent:sighting:'.$this->sightingId, true, 60)) {
                return;
            }

            Bus::dispatch((new RestoreDeerDeterrent)->onConnection('database')->onQueue(self::QUEUE)->delay(now()->addSeconds(8)));
            $camera->runDeterrent();
        } finally {
            $lock->release();
        }
    }
}
