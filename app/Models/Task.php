<?php

namespace App\Models;

use App\Models\Category;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Task extends Model
{
    /** @return BelongsToMany<Category, $this> */
    public function categories(){
        return $this->belongsToMany(Category::class)->withTimestamps();
    }
}
