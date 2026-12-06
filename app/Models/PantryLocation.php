<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class PantryLocation extends Model
{
    protected $fillable = [
        'household_id',
        'name',
        'normalized_name',
        'is_default',
        'created_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'is_default' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (self $location) {
            $location->name = trim($location->name);
            $location->normalized_name = self::normalizeName($location->name);
        });
    }

    public static function normalizeName(string $name): string
    {
        return Str::of($name)->ascii()->lower()->trim()->replaceMatches('/\s+/', ' ')->toString();
    }

    public function household(): BelongsTo
    {
        return $this->belongsTo(PantryHousehold::class, 'household_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}
