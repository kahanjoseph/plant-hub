<?php

namespace App\Models;

use Database\Factories\PlantCultivarFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PlantCultivar extends Model
{
    /** @use HasFactory<PlantCultivarFactory> */
    use HasFactory;

    protected $table = 'cultivar_plant';

    /** @return BelongsTo<Plant, $this> */
    public function plant(): BelongsTo
    {
        return $this->belongsTo(Plant::class);
    }

    /** @return BelongsTo<Cultivar, $this> */
    public function cultivar(): BelongsTo
    {
        return $this->belongsTo(Cultivar::class);
    }
}
