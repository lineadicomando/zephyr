<?php

namespace App\Support\Scope;

use App\Models\Scope;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class ScopeAccessResolver
{
    public function isEnforced(): bool
    {
        return true;
    }

    public function userHasAssignedScopes(User $user): bool
    {
        return $user->scopes()->exists();
    }

    /**
     * The panel opens only the active scopes: a user without any of them has
     * no access to the shared data either.
     */
    public function userHasActiveScopes(User $user): bool
    {
        return $user->scopes()->where('is_active', true)->exists();
    }

    public function canAccessScope(User $user, int $scopeId): bool
    {
        if ($user->isRoot()) {
            return true;
        }

        if (! $this->userHasAssignedScopes($user)) {
            return false;
        }

        return $user->hasScope($scopeId);
    }

    /**
     * Whether the user has the permission in the current scope or, outside a
     * scope (API, console), in any of their active scopes: roles are per scope.
     */
    public function hasPermissionInContext(User $user, string $permission): bool
    {
        if ($user->can($permission)) {
            return true;
        }

        if ((int) getPermissionsTeamId() !== Scope::GLOBAL_PERMISSIONS_TEAM) {
            return false;
        }

        return $this->scopeIdsWithPermission($user, $permission, $user->scopes()->where('is_active', true)->pluck('scopes.id'))->isNotEmpty();
    }

    /**
     * Whether the user has the permission in the given scope, which may not
     * be the current one.
     */
    public function hasPermissionInScope(User $user, string $permission, int $scopeId): bool
    {
        $currentTeamId = getPermissionsTeamId();

        if ((int) $currentTeamId === $scopeId) {
            return $user->checkPermissionTo($permission);
        }

        try {
            setPermissionsTeamId($scopeId);
            $user->unsetRelation('roles')->unsetRelation('permissions');

            return $user->checkPermissionTo($permission);
        } finally {
            setPermissionsTeamId($currentTeamId);
            $user->unsetRelation('roles')->unsetRelation('permissions');
        }
    }

    /**
     * Scopes of the user where they have the permission, optionally only
     * among the given ones.
     *
     * @param  Collection<int, int>|null  $scopeIds
     * @return Collection<int, int>
     */
    public function scopeIdsWithPermission(User $user, string $permission, ?Collection $scopeIds = null): Collection
    {
        return $user->scopes()
            ->when($scopeIds !== null, fn (Builder $scopes): Builder => $scopes->whereIn('scopes.id', $scopeIds))
            ->pluck('scopes.id')
            ->filter(fn (int $scopeId): bool => $this->hasPermissionInScope($user, $permission, $scopeId))
            ->values();
    }

    public function defaultScopeId(): ?int
    {
        $id = Scope::query()->where('slug', 'default')->value('id');

        return is_int($id) ? $id : null;
    }
}
