<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class PlantSpecies extends Model
{
    /** @use HasFactory<\Database\Factories\PlantSpeciesFactory> */
    use HasFactory;

    protected $table = 'species';

    public function family()
    {
        return $this->belongsTo(PlantFamily::class, 'family_id');
    }
}
