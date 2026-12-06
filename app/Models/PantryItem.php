<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PantryItem extends Model
{
    use HasFactory;

    protected $fillable = [
        'household_id',
        'product_id',
        'location',
        'stock_unit',
        'portion_size_grams',
        'current_quantity',
        'min_quantity',
        'alert_days_before',
        'avg_duration_days',
        'manual_duration_days',
        'estimated_empty_at',
        'last_purchased_at',
        'last_consumed_at',
        'last_alerted_at',
        'notes',
    ];

    protected $appends = [
        'estimated_days_remaining',
        'stock_status',
        'progress_percent',
    ];

    protected function casts(): array
    {
        return [
            'portion_size_grams' => 'integer',
            'current_quantity' => 'float',
            'min_quantity' => 'float',
            'alert_days_before' => 'integer',
            'avg_duration_days' => 'float',
            'manual_duration_days' => 'float',
            'estimated_empty_at' => 'datetime',
            'last_purchased_at' => 'datetime',
            'last_consumed_at' => 'datetime',
            'last_alerted_at' => 'datetime',
        ];
    }

    public function getEffectiveDurationDays(): ?float
    {
        if ($this->avg_duration_days && $this->avg_duration_days > 0) {
            return (float) $this->avg_duration_days;
        }

        if ($this->manual_duration_days && $this->manual_duration_days > 0) {
            return (float) $this->manual_duration_days;
        }

        return null;
    }

    public function getEstimatedDaysRemainingAttribute(): ?int
    {
        if ($this->current_quantity <= 0) {
            return 0;
        }

        if ($this->estimated_empty_at) {
            $diff = now()->diffInSeconds($this->estimated_empty_at, false);
            if ($diff <= 0) {
                return 0;
            }

            return (int) ceil($diff / 86400);
        }

        $duration = $this->getEffectiveDurationDays();
        if ($duration !== null) {
            return (int) max(0, round($this->current_quantity * $duration));
        }

        return null;
    }

    public function getStockStatusAttribute(): string
    {
        if ($this->current_quantity <= 0) {
            return 'out';
        }

        $daysRemaining = $this->estimated_days_remaining;
        if ($daysRemaining !== null && $daysRemaining <= $this->alert_days_before) {
            return 'low';
        }

        if ($this->min_quantity > 0 && $this->current_quantity <= $this->min_quantity) {
            return 'low';
        }

        return 'ok';
    }

    public function getProgressPercentAttribute(): int
    {
        if ($this->current_quantity <= 0) {
            return 4;
        }

        $daysRemaining = $this->estimated_days_remaining;
        if ($daysRemaining !== null) {
            $referenceDays = max(14, ($this->alert_days_before ?: 3) * 4);

            return (int) max(8, min(100, round(($daysRemaining / $referenceDays) * 100)));
        }

        $target = max(1, $this->min_quantity * 3);

        return (int) max(10, min(100, round(($this->current_quantity / $target) * 100)));
    }

    public function household(): BelongsTo
    {
        return $this->belongsTo(PantryHousehold::class, 'household_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(PantryProduct::class, 'product_id');
    }

    public function movements(): HasMany
    {
        return $this->hasMany(PantryStockMovement::class, 'pantry_item_id');
    }

    public function purchaseItems(): HasMany
    {
        return $this->hasMany(PantryPurchaseItem::class, 'pantry_item_id');
    }

    public function shoppingItems(): HasMany
    {
        return $this->hasMany(PantryShoppingItem::class, 'pantry_item_id');
    }

    public function alerts(): HasMany
    {
        return $this->hasMany(PantryAlert::class, 'pantry_item_id');
    }
}
