<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class PantryCity extends Model
{
    protected $fillable = [
        'name',
        'normalized_name',
        'state',
        'created_by_user_id',
    ];

    protected static function booted(): void
    {
        static::saving(function (self $city) {
            $city->name = trim($city->name);
            $city->state = strtoupper(trim($city->state));
            $city->normalized_name = self::normalizeName($city->name);
        });
    }

    public static function normalizeName(string $name): string
    {
        return Str::of($name)->ascii()->lower()->trim()->replaceMatches('/\s+/', ' ')->toString();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}
