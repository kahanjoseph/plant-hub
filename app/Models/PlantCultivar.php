<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Database\Factories\PlantCultivarFactory;

class PlantCultivar extends Model
{
    /** @use HasFactory<PlantCultivarFactory> */
    use HasFactory;

    protected $table = 'cultivar_plant';

    public function plant(): BelongsTo
    {
        return $this->belongsTo(Plant::class);
    }

    public function cultivar(): BelongsTo
    {
        return $this->belongsTo(Cultivar::class);
    }
}
