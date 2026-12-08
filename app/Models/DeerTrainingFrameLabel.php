<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\DeerTrainingFrameLabelFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A human or AI review of one photo the detector kept for training. Stored here, not beside the photo, so it
 * outlives the detector pruning old day folders.
 *
 * @property CarbonImmutable $observed_at
 */
class DeerTrainingFrameLabel extends Model
{
    /** @use HasFactory<DeerTrainingFrameLabelFactory> */
    use HasFactory;

    public const LABELS = ['deer', 'other-animal', 'empty', 'unusable'];

    protected $fillable = ['file', 'camera', 'observed_at', 'detector_kind', 'label', 'deer_count', 'notes'];

    protected function casts(): array
    {
        return [
            'observed_at' => 'immutable_datetime',
            'deer_count' => 'integer',
        ];
    }
}
