<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PantryCategory extends Model
{
    protected $fillable = [
        'name',
        'slug',
        'icon',
        'default_location',
        'default_pricing_mode',
        'sort_order',
    ];

    public function products(): HasMany
    {
        return $this->hasMany(PantryProduct::class, 'category_id');
    }
}
