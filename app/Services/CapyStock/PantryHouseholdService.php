<?php

namespace App\Services\CapyStock;

use App\Models\PantryCategory;
use App\Models\PantryCity;
use App\Models\PantryHousehold;
use App\Models\PantryHouseholdInvite;
use App\Models\PantryHouseholdMember;
use App\Models\PantryItem;
use App\Models\PantryLocation;
use App\Models\User;
use Database\Seeders\PantryCategorySeeder;
use Database\Seeders\PantryCitySeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PantryHouseholdService
{
    public function ensureCategoriesSeeded(): void
    {
        if (! PantryCategory::query()->exists()) {
            foreach (PantryCategorySeeder::defaultCategories() as $category) {
                PantryCategory::updateOrCreate(
                    ['slug' => $category['slug']],
                    $category
                );
            }
        }

        $this->ensureCitiesSeeded();
    }

    public function ensureCitiesSeeded(): void
    {
        if (PantryCity::query()->exists()) {
            return;
        }

        foreach (PantryCitySeeder::defaultCities() as $city) {
            $normalized = PantryCity::normalizeName($city['name']);
            PantryCity::updateOrCreate(
                [
                    'normalized_name' => $normalized,
                    'state' => strtoupper($city['state']),
                ],
                [
                    'name' => $city['name'],
                    'state' => strtoupper($city['state']),
                ]
            );
        }
    }

    public function ensureCity(?string $name, ?string $state, ?int $userId = null): ?PantryCity
    {
        $cleanName = $name ? trim($name) : '';
        $cleanState = $state ? strtoupper(trim($state)) : '';

        if ($cleanName === '' || strlen($cleanState) !== 2) {
            return null;
        }

        $this->ensureCitiesSeeded();
        $normalized = PantryCity::normalizeName($cleanName);

        return PantryCity::firstOrCreate(
            [
                'normalized_name' => $normalized,
                'state' => $cleanState,
            ],
            [
                'name' => $cleanName,
                'state' => $cleanState,
                'created_by_user_id' => $userId,
            ]
        );
    }

    /**
     * Retorna a casa ativa do usuário. Caso não pertença a nenhuma, cria sua casa pessoal automaticamente.
     * Se o usuário fizer parte de uma casa compartilhada (>1 membro), ela tem prioridade sobre a casa vazia pessoal.
     */
    public function getActiveHousehold(User $user, ?int $preferredHouseholdId = null): PantryHousehold
    {
        $this->ensureCategoriesSeeded();

        if ($preferredHouseholdId) {
            $memberOfPreferred = PantryHousehold::query()
                ->whereKey($preferredHouseholdId)
                ->whereHas('memberships', fn ($q) => $q->where('user_id', $user->id))
                ->first();

            if ($memberOfPreferred) {
                return $memberOfPreferred->load('members:id,name,username,avatar_url');
            }
        }

        $households = PantryHousehold::query()
            ->whereHas('memberships', fn ($q) => $q->where('user_id', $user->id))
            ->withCount('memberships')
            ->with('members:id,name,username,avatar_url')
            ->orderByDesc('memberships_count')
            ->orderBy('id')
            ->get();

        if ($households->isNotEmpty()) {
            return $households->first();
        }

        return DB::transaction(function () use ($user) {
            $firstName = trim(explode(' ', $user->name ?: $user->username)[0]);
            $household = PantryHousehold::create([
                'name' => 'Casa de '.$firstName,
                'created_by_user_id' => $user->id,
            ]);

            PantryHouseholdMember::create([
                'household_id' => $household->id,
                'user_id' => $user->id,
                'role' => 'owner',
                'joined_at' => now(),
            ]);

            $this->ensureDefaultLocations($household);

            return $household->load('members:id,name,username,avatar_url');
        });
    }

    public function ensureDefaultLocations(PantryHousehold $household): void
    {
        foreach (['Despensa', 'Geladeira'] as $defaultName) {
            PantryLocation::firstOrCreate(
                [
                    'household_id' => $household->id,
                    'normalized_name' => PantryLocation::normalizeName($defaultName),
                ],
                [
                    'name' => $defaultName,
                    'is_default' => true,
                ]
            );
        }
    }

    public function getHouseholdLocations(PantryHousehold $household)
    {
        $this->ensureDefaultLocations($household);

        return PantryLocation::query()
            ->where('household_id', $household->id)
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->get();
    }

    public function ensureLocation(PantryHousehold $household, string $name, ?int $userId = null): PantryLocation
    {
        $this->ensureDefaultLocations($household);
        $trimmed = trim($name);
        $normalized = PantryLocation::normalizeName($trimmed);

        return PantryLocation::firstOrCreate(
            [
                'household_id' => $household->id,
                'normalized_name' => $normalized,
            ],
            [
                'name' => $trimmed,
                'is_default' => false,
                'created_by_user_id' => $userId,
            ]
        );
    }

    public function deleteLocation(PantryHousehold $household, int $locationId): void
    {
        $location = PantryLocation::query()
            ->where('household_id', $household->id)
            ->findOrFail($locationId);

        if ($location->is_default) {
            throw ValidationException::withMessages([
                'location' => ['Os locais básicos (Despensa e Geladeira) não podem ser removidos.'],
            ]);
        }

        DB::transaction(function () use ($household, $location) {
            PantryItem::query()
                ->where('household_id', $household->id)
                ->where('location', $location->name)
                ->update(['location' => 'Despensa']);

            $location->delete();
        });
    }

    public function getUserHouseholds(User $user)
    {
        return PantryHousehold::query()
            ->whereHas('memberships', fn ($q) => $q->where('user_id', $user->id))
            ->with('members:id,name,username,avatar_url')
            ->withCount('items')
            ->orderBy('id')
            ->get();
    }

    public function inviteUser(PantryHousehold $household, User $inviter, User $targetUser): PantryHouseholdInvite
    {
        if ($targetUser->id === $inviter->id) {
            throw ValidationException::withMessages([
                'user_id' => ['Você não pode convidar a si mesmo.'],
            ]);
        }

        $alreadyMember = PantryHouseholdMember::query()
            ->where('household_id', $household->id)
            ->where('user_id', $targetUser->id)
            ->exists();

        if ($alreadyMember) {
            throw ValidationException::withMessages([
                'user_id' => ['Este usuário já faz parte desta casa.'],
            ]);
        }

        $existingPending = PantryHouseholdInvite::query()
            ->where('household_id', $household->id)
            ->where('invited_user_id', $targetUser->id)
            ->where('status', 'pending')
            ->first();

        if ($existingPending) {
            return $existingPending->load(['household', 'invitedBy:id,name,username,avatar_url', 'invitedUser:id,name,username,avatar_url']);
        }

        $invite = PantryHouseholdInvite::create([
            'household_id' => $household->id,
            'invited_by_user_id' => $inviter->id,
            'invited_user_id' => $targetUser->id,
            'status' => 'pending',
        ]);

        return $invite->load(['household', 'invitedBy:id,name,username,avatar_url', 'invitedUser:id,name,username,avatar_url']);
    }

    public function respondInvite(PantryHouseholdInvite $invite, User $user, bool $accept): PantryHouseholdInvite
    {
        if ($invite->invited_user_id !== $user->id) {
            abort(403, 'Você não tem permissão para responder este convite.');
        }

        if ($invite->status !== 'pending') {
            throw ValidationException::withMessages([
                'invite' => ['Este convite já foi respondido.'],
            ]);
        }

        return DB::transaction(function () use ($invite, $user, $accept) {
            $invite->update([
                'status' => $accept ? 'accepted' : 'declined',
                'responded_at' => now(),
            ]);

            if ($accept) {
                PantryHouseholdMember::firstOrCreate(
                    [
                        'household_id' => $invite->household_id,
                        'user_id' => $user->id,
                    ],
                    [
                        'role' => 'member',
                        'joined_at' => now(),
                    ]
                );
            }

            return $invite->fresh(['household.members:id,name,username,avatar_url', 'invitedBy:id,name,username,avatar_url']);
        });
    }

    public function removeMember(PantryHousehold $household, User $actor, int $targetUserId): void
    {
        $actorMembership = PantryHouseholdMember::query()
            ->where('household_id', $household->id)
            ->where('user_id', $actor->id)
            ->firstOrFail();

        if ($actor->id !== $targetUserId && $actorMembership->role !== 'owner') {
            abort(403, 'Apenas o criador da casa pode remover outros moradores.');
        }

        $totalMembers = PantryHouseholdMember::query()
            ->where('household_id', $household->id)
            ->count();

        if ($totalMembers <= 1) {
            throw ValidationException::withMessages([
                'member' => ['A casa precisa ter pelo menos um morador.'],
            ]);
        }

        PantryHouseholdMember::query()
            ->where('household_id', $household->id)
            ->where('user_id', $targetUserId)
            ->delete();
    }
}
