<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\DeerSightingFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property CarbonImmutable $started_at
 * @property CarbonImmutable|null $ended_at
 */
class DeerSighting extends Model
{
    /** @use HasFactory<DeerSightingFactory> */
    use HasFactory;

    protected $fillable = [
        'deer_camera_id', 'event_id', 'started_at', 'ended_at', 'confidence', 'trigger_rule',
        'review_status', 'alert_status', 'clip_status', 'clip_bytes',
    ];

    protected function casts(): array
    {
        return [
            'started_at' => 'immutable_datetime',
            'ended_at' => 'immutable_datetime',
            'confidence' => 'float',
            'clip_bytes' => 'integer',
        ];
    }

    /** @return BelongsTo<DeerCamera, $this> */
    public function camera(): BelongsTo
    {
        return $this->belongsTo(DeerCamera::class, 'deer_camera_id');
    }

    public function clipPath(): string
    {
        return config()->string('deer.clips_path').DIRECTORY_SEPARATOR.$this->id.'.mp4';
    }
}
