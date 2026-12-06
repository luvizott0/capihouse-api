<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PantryPurchaseItem extends Model
{
    use HasFactory;

    protected $fillable = [
        'purchase_id',
        'product_id',
        'brand',
        'pantry_item_id',
        'pricing_mode',
        'purchased_weight_grams',
        'price_per_kg',
        'quantity',
        'unit_price',
        'total_price',
        'normalized_price',
        'normalized_unit',
        'stock_quantity_added',
        'stock_unit',
        'portion_size_grams',
    ];

    protected function casts(): array
    {
        return [
            'purchased_weight_grams' => 'integer',
            'price_per_kg' => 'float',
            'quantity' => 'float',
            'unit_price' => 'float',
            'total_price' => 'float',
            'normalized_price' => 'float',
            'stock_quantity_added' => 'float',
            'portion_size_grams' => 'integer',
        ];
    }

    public function purchase(): BelongsTo
    {
        return $this->belongsTo(PantryPurchase::class, 'purchase_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(PantryProduct::class, 'product_id');
    }

    public function pantryItem(): BelongsTo
    {
        return $this->belongsTo(PantryItem::class, 'pantry_item_id');
    }
}
