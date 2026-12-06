<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PantryHousehold extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'city',
        'state',
        'created_by_user_id',
    ];

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(PantryHouseholdMember::class, 'household_id');
    }

    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'pantry_household_members', 'household_id', 'user_id')
            ->withPivot(['role', 'joined_at'])
            ->withTimestamps();
    }

    public function invites(): HasMany
    {
        return $this->hasMany(PantryHouseholdInvite::class, 'household_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(PantryItem::class, 'household_id');
    }

    public function locations(): HasMany
    {
        return $this->hasMany(PantryLocation::class, 'household_id');
    }

    public function purchases(): HasMany
    {
        return $this->hasMany(PantryPurchase::class, 'household_id');
    }

    public function shoppingItems(): HasMany
    {
        return $this->hasMany(PantryShoppingItem::class, 'household_id');
    }

    public function alerts(): HasMany
    {
        return $this->hasMany(PantryAlert::class, 'household_id');
    }
}
