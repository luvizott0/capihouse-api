<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PantryAlert extends Model
{
    protected $fillable = [
        'household_id',
        'pantry_item_id',
        'type',
        'title',
        'message',
        'read_at',
    ];

    protected function casts(): array
    {
        return [
            'read_at' => 'datetime',
        ];
    }

    public function household(): BelongsTo
    {
        return $this->belongsTo(PantryHousehold::class, 'household_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(PantryItem::class, 'pantry_item_id');
    }
}
