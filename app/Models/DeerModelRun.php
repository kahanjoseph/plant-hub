<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\DeerModelRunFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What one of the models in config('deer.models') saw in a sighting's saved clip. Never alerts or switches anything.
 *
 * @property CarbonImmutable|null $first_deer_at
 * @property CarbonImmutable|null $first_person_at
 */
class DeerModelRun extends Model
{
    /** @use HasFactory<DeerModelRunFactory> */
    use HasFactory;

    /** Keeps the fractions of a second that comparing models depends on. */
    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected $fillable = [
        'deer_sighting_id', 'model', 'status', 'fps', 'first_deer_at', 'deer_confidence', 'first_person_at', 'person_confidence',
    ];

    protected function casts(): array
    {
        return [
            'fps' => 'float',
            'first_deer_at' => 'immutable_datetime',
            'deer_confidence' => 'float',
            'first_person_at' => 'immutable_datetime',
            'person_confidence' => 'float',
        ];
    }

    /** @return BelongsTo<DeerSighting, $this> */
    public function sighting(): BelongsTo
    {
        return $this->belongsTo(DeerSighting::class, 'deer_sighting_id');
    }
}
