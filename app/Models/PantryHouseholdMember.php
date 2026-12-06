<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PantryHouseholdMember extends Model
{
    protected $fillable = [
        'household_id',
        'user_id',
        'role',
        'joined_at',
    ];

    protected function casts(): array
    {
        return [
            'joined_at' => 'datetime',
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
}
