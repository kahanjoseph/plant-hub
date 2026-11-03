<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class PlantPlantCultivar extends Model
{
    /** @use HasFactory<\Database\Factories\PlantPlantCultivarFactory> */
    use HasFactory;

    protected $table = 'cultivar_plant';
}
