<?php

namespace App\Jobs;

use App\Deer\Deterrent;
use App\Deer\Fence;
use App\Models\DeerSighting;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Bus;

/**
 * Turns the fence on for a fresh deer sighting, or off. Turning off retries
 * until the plug confirms, because a fence left on is the unsafe failure.
 */
class SwitchDeerFence implements ShouldQueue
{
    use Queueable;

    public const QUEUE = 'deer-fence';

    public int $timeout = 20;

    public function __construct(public bool $on, public ?int $sightingId = null) {}

    public static function turnOnFor(DeerSighting $sighting): void
    {
        Bus::dispatch((new self(true, $sighting->id))->onConnection('database')->onQueue(self::QUEUE)->beforeCommit());
    }

    public static function turnOff(?int $delaySeconds = null): void
    {
        $job = (new self(false))->onConnection('database')->onQueue(self::QUEUE);
        Bus::dispatch($delaySeconds === null ? $job : $job->delay(now()->addSeconds($delaySeconds)));
    }

    public function tries(): int
    {
        return $this->on ? 1 : 24;
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [5];
    }

    public function handle(Fence $fence): void
    {
        if (! Fence::configured()) {
            return;
        }

        if (! $this->on) {
            $fence->turnOff();

            return;
        }

        $sighting = $this->sightingId === null ? null : DeerSighting::query()->find($this->sightingId);
        if ($sighting === null || $sighting->ended_at !== null || $sighting->review_status === 'false-positive'
            || ! Deterrent::isFresh($sighting->started_at) || ! Fence::mayRun()) {
            return;
        }

        self::turnOff(config()->integer('deer.fence.max_on_seconds'));
        $fence->turnOn();
    }
}
