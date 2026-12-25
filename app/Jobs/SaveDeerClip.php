<?php

namespace App\Jobs;

use App\Deer\Archive;
use App\Models\DeerSighting;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use RuntimeException;
use Throwable;

class SaveDeerClip implements ShouldQueue
{
    use Queueable;

    private const PADDING_SECONDS = 30;

    public int $tries = 5;

    public int $timeout = 270;

    /** @var list<int> */
    public array $backoff = [10, 25, 60, 120];

    public function __construct(public int $sightingId) {}

    public static function enqueue(DeerSighting $sighting): void
    {
        Bus::dispatch((new self($sighting->id))->onConnection('database')->onQueue('deer-clips')
            ->delay(now()->addSeconds(7))->beforeCommit());
    }

    public function handle(Archive $archive): void
    {
        $lock = Cache::lock('deer-clip-storage', 330);
        if (! $lock->get()) {
            $this->release(15);

            return;
        }

        try {
            $this->saveClip($archive);
        } finally {
            $lock->release();
        }
    }

    private function saveClip(Archive $archive): void
    {
        $sighting = DeerSighting::query()->with('camera')->findOrFail($this->sightingId);
        if ($sighting->clip_status !== 'pending' || $sighting->ended_at === null) {
            return;
        }

        $start = $sighting->started_at->subSeconds(self::PADDING_SECONDS);
        $end = $sighting->ended_at->addSeconds(self::PADDING_SECONDS);
        $ranges = $archive->ranges($sighting->camera, $start, $end) ?? [];

        foreach ($ranges as $range) {
            $rangeStart = CarbonImmutable::parse($range['start']);
            $rangeEnd = CarbonImmutable::parse($range['end']);
            if ($rangeStart->gt($sighting->started_at) || $rangeEnd->lt($sighting->ended_at)) {
                continue;
            }

            $clipStart = $start->max($rangeStart);
            $clipEnd = $end->min($rangeEnd);
            $duration = max(1, (int) ceil($clipStart->diffInSeconds($clipEnd)));

            $sighting->clip_started_at = $clipStart;
            $this->export($sighting, $archive->url($sighting->camera, $clipStart, $duration));

            return;
        }

        throw new RuntimeException('Camera archive does not yet contain the whole sighting.');
    }

    private function export(DeerSighting $sighting, string $url): void
    {
        $final = $sighting->clipPath();
        $partial = $final.'.part';
        File::ensureDirectoryExists(dirname($final), 0750);
        if ($sighting->kind !== 'deer') {
            $this->makeRoomForActivityClip();
        }
        $free = disk_free_space(dirname($final));
        $remaining = min(
            config()->integer('deer.clip_budget_bytes') - (int) DeerSighting::query()->sum('clip_bytes'),
            ($free === false ? 0 : (int) $free) - config()->integer('deer.reserve_bytes'),
        );

        if ($remaining < 1024 ** 2) {
            $sighting->update(['clip_status' => 'no-space']);

            return;
        }

        try {
            $result = Process::timeout(240)->run([
                config()->string('deer.ffmpeg'), '-nostdin', '-loglevel', 'error', '-y', '-threads', '2',
                '-i', $url, '-map', '0:v:0', '-map', '0:a?',
                '-c:v', 'copy',
                '-c:a', 'aac', '-movflags', '+faststart', '-fs', (string) $remaining, '-f', 'mp4', $partial,
            ]);

            clearstatcache(true, $partial);
            $size = is_file($partial) ? filesize($partial) : false;
            if ($size !== false && $size >= $remaining) {
                $sighting->update(['clip_status' => 'no-space']);

                return;
            }
            if (! $result->successful() || $size === false || $size === 0 || ! File::move($partial, $final)) {
                throw new RuntimeException('Could not export the Camera 01 clip.');
            }

            $sighting->update(['clip_status' => 'ready', 'clip_bytes' => $size]);
        } finally {
            File::delete($partial);
        }
    }

    /**
     * People and other animals share a small part of the clip storage, oldest clips first out, so deer always have room.
     */
    private function makeRoomForActivityClip(): void
    {
        $clips = DeerSighting::query()->where('kind', '!=', 'deer')->where('clip_status', 'ready')->oldest('started_at')->get();
        $used = (int) $clips->sum('clip_bytes');
        foreach ($clips as $clip) {
            if ($used < config()->integer('deer.activity_clip_budget_bytes')) {
                return;
            }
            $used -= (int) $clip->clip_bytes;
            $clip->deleteClip();
        }
    }

    public function failed(?Throwable $failure): void
    {
        DeerSighting::query()->whereKey($this->sightingId)->where('clip_status', 'pending')
            ->update(['clip_status' => 'unavailable']);
    }
}
