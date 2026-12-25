<?php

namespace App\Models;

use App\Jobs\SaveDeerClip;
use Carbon\CarbonImmutable;
use Database\Factories\DeerSightingFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * @property CarbonImmutable $started_at
 * @property CarbonImmutable|null $ended_at
 * @property CarbonImmutable|null $clip_started_at
 */
class DeerSighting extends Model
{
    /** @use HasFactory<DeerSightingFactory> */
    use HasFactory;

    public const KINDS = ['deer', 'person', 'animal'];

    protected $attributes = ['kind' => 'deer'];

    protected $fillable = [
        'deer_camera_id', 'kind', 'event_id', 'started_at', 'ended_at', 'confidence', 'trigger_rule',
        'review_status', 'alert_status', 'clip_status', 'clip_bytes', 'clip_started_at',
    ];

    protected function casts(): array
    {
        return [
            'started_at' => 'immutable_datetime',
            'ended_at' => 'immutable_datetime',
            'confidence' => 'float',
            'clip_bytes' => 'integer',
            'clip_started_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<DeerCamera, $this> */
    public function camera(): BelongsTo
    {
        return $this->belongsTo(DeerCamera::class, 'deer_camera_id');
    }

    /**
     * The frames that triggered this sighting, oldest first. Empty for manual sightings.
     *
     * @return HasMany<DeerSightingFrame, $this>
     */
    public function frames(): HasMany
    {
        return $this->hasMany(DeerSightingFrame::class)->orderBy('position');
    }

    /**
     * When its trigger frames were seen. Later than started_at when an animal visit turned out to be a deer.
     */
    public function triggeredAt(): CarbonImmutable
    {
        return $this->frames()->first()->observed_at ?? $this->started_at;
    }

    /** @return HasMany<DeerModelRun, $this> */
    public function modelRuns(): HasMany
    {
        return $this->hasMany(DeerModelRun::class)->orderBy('id');
    }

    /**
     * When the clip's first frame was recorded. Clips saved before this was stored began 5 seconds before the sighting.
     */
    public function clipStartedAt(): CarbonImmutable
    {
        return $this->clip_started_at ?? $this->started_at->subSeconds(5);
    }

    public function clipPath(): string
    {
        return config()->string('deer.clips_path').DIRECTORY_SEPARATOR.$this->id.'.mp4';
    }

    /**
     * Record a deer the detector missed and queue saving its clip from the camera archive.
     */
    public static function recordMissed(int $cameraId, CarbonImmutable $startedAt, CarbonImmutable $endedAt): self
    {
        return DB::transaction(function () use ($cameraId, $startedAt, $endedAt): self {
            $sighting = self::query()->create([
                'deer_camera_id' => $cameraId,
                'started_at' => $startedAt->utc(),
                'ended_at' => $endedAt->utc(),
                'review_status' => 'manual',
                'alert_status' => 'skipped',
                'clip_status' => 'pending',
            ]);

            SaveDeerClip::enqueue($sighting);

            return $sighting;
        });
    }

    /**
     * Remove the saved clip to free space, keeping the sighting. Does nothing unless the clip is ready.
     */
    public function deleteClip(): void
    {
        DB::transaction(function (): void {
            $current = self::query()->lockForUpdate()->findOrFail($this->id);
            if ($current->clip_status !== 'ready') {
                return;
            }

            $path = $current->clipPath();
            abort_if(is_file($path) && ! File::delete($path), 503, 'The saved clip could not be removed.');
            $current->update(['clip_status' => 'deleted', 'clip_bytes' => null]);
        });

        $this->refresh();
    }
}
