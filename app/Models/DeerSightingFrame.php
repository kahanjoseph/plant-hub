<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\DeerSightingFrameFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One of the frames that triggered a sighting. The detector writes the image itself; this row records what it saw.
 *
 * @property CarbonImmutable $observed_at
 * @property list<array{label: string, score: float}> $guesses
 */
class DeerSightingFrame extends Model
{
    /** @use HasFactory<DeerSightingFrameFactory> */
    use HasFactory;

    /** Keeps the fractions of a second that comparing models depends on. */
    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected $fillable = ['deer_sighting_id', 'position', 'observed_at', 'deer_confidence', 'guesses'];

    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'observed_at' => 'immutable_datetime',
            'deer_confidence' => 'float',
            'guesses' => 'array',
        ];
    }

    /** @return BelongsTo<DeerSighting, $this> */
    public function sighting(): BelongsTo
    {
        return $this->belongsTo(DeerSighting::class, 'deer_sighting_id');
    }

    /** Matches save_sighting_frames() in detect.py. */
    public function imagePath(): string
    {
        return implode(DIRECTORY_SEPARATOR, [
            config()->string('deer.sighting_frames_path'), $this->sighting?->event_id, $this->position.'.jpg',
        ]);
    }
}
