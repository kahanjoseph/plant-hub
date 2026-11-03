<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class PlantFamily extends Model
{
    /** @use HasFactory<\Database\Factories\PlantFamilyFactory> */
    use HasFactory;

    protected $table = 'families';

    public function species()
    {
        return $this->hasMany(PlantSpecies::class, 'family_id');
    }
}
