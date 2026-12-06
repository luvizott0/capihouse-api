<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PantryPurchase extends Model
{
    use HasFactory;

    protected $fillable = [
        'household_id',
        'user_id',
        'store_id',
        'purchased_at',
        'total_amount',
        'share_prices_with_community',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'purchased_at' => 'datetime',
            'total_amount' => 'float',
            'share_prices_with_community' => 'boolean',
        ];
    }

    public function household(): BelongsTo
    {
        return $this->belongsTo(PantryHousehold::class, 'household_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(PantryStore::class, 'store_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(PantryPurchaseItem::class, 'purchase_id');
    }
}
