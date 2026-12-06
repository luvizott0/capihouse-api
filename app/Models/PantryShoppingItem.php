<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PantryShoppingItem extends Model
{
    use HasFactory;

    protected $fillable = [
        'household_id',
        'product_id',
        'pantry_item_id',
        'custom_name',
        'quantity',
        'unit',
        'is_checked',
        'suggested_store_id',
        'estimated_unit_price',
        'added_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'float',
            'is_checked' => 'boolean',
            'estimated_unit_price' => 'float',
        ];
    }

    public function household(): BelongsTo
    {
        return $this->belongsTo(PantryHousehold::class, 'household_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(PantryProduct::class, 'product_id');
    }

    public function pantryItem(): BelongsTo
    {
        return $this->belongsTo(PantryItem::class, 'pantry_item_id');
    }

    public function suggestedStore(): BelongsTo
    {
        return $this->belongsTo(PantryStore::class, 'suggested_store_id');
    }

    public function addedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'added_by_user_id');
    }
}
