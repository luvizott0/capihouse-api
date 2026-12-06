<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class PantryStore extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'normalized_name',
        'type',
        'neighborhood',
        'city',
        'state',
        'created_by_user_id',
    ];

    protected static function booted(): void
    {
        static::saving(function (self $store) {
            $store->normalized_name = self::normalizeName($store->name, $store->city);
            if ($store->state) {
                $store->state = strtoupper(trim($store->state));
            }
            if ($store->city) {
                $store->city = trim($store->city);
            }
        });
    }

    public static function normalizeName(string $name, ?string $city = null): string
    {
        $combined = trim($name.($city ? ' '.$city : ''));

        return Str::of($combined)->ascii()->lower()->replaceMatches('/\s+/', ' ')->toString();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function purchases(): HasMany
    {
        return $this->hasMany(PantryPurchase::class, 'store_id');
    }
}
