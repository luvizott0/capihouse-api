<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PantryStockMovement extends Model
{
    protected $fillable = [
        'pantry_item_id',
        'user_id',
        'type',
        'quantity_delta',
        'quantity_after',
        'notes',
        'occurred_at',
    ];

    protected function casts(): array
    {
        return [
            'quantity_delta' => 'float',
            'quantity_after' => 'float',
            'occurred_at' => 'datetime',
        ];
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(PantryItem::class, 'pantry_item_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
