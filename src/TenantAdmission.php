<?php

namespace Splicewire\Beam\Tenancy;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Splicewire\Beam\Accounts\Contracts\TeamContract;
use Splicewire\Beam\Tenancy\Models\TenantUser;
use Splicewire\Beam\Tenancy\Tenant;
use Splicewire\Beam\Tenancy\Http\Middleware\ResolveTenantUser;
use Throwable;

/**
 * Whether a principal is admitted to a tenant: the one side-effect-free predicate tower's tenant boundary
 * ({@see ResolveTenantUser}) decides by, and the one a connected-site token's
 * approval probe asks (credential-scope 09, review cs09 finding 1), so the two can never disagree.
 *
 * Asked in the initialized tenant ({@see admitsCurrent()}):
 *
 *  - not the host's user model (`auth.providers.users.model`): refused;
 *  - a host whose user mirrors into each tenant schema declares `tenantAdmission(): ?Model` on its user model, the pure
 *    form of its `authTenantUser()` (the flagship: a live mirror, no removed seat, no wholly revoked machine grant).
 *    Admitted exactly when it answers a row;
 *  - a host that declares only the side-effecting `authTenantUser()` cannot answer `admitsCurrent()` without moving the
 *    guard; the tenant boundary retains its call to that method, while a key-based guest-grant check uses the pure
 *    active-seat and tenant-mirror fallback;
 *  - a host with a plain central user (the Tower starter): the tenant's own seat list, `TeamContract::hasMember()`.
 *
 * Nothing here writes, authenticates or swaps the guard.
 */
class TenantAdmission
{
    /** Resolve a stored user key through the same pure host-selected membership branch as the tenant boundary. */
    public function memberForKey(string $key): Authenticatable|false
    {
        if ($key === '' || ! function_exists('tenancy') || ! tenancy()->initialized) {
            return false;
        }

        $model = config('auth.providers.users.model');

        if (! is_string($model) || ! class_exists($model) || ! is_subclass_of($model, Model::class)) {
            return false;
        }

        try {
            $principal = (new $model)->newQuery()->find($key);
        } catch (Throwable) {
            return false;
        }

        if (! $principal instanceof Authenticatable) {
            return false;
        }

        return $this->resolveMember($principal);
    }

    /** Admitted to the initialized tenant, or null when only the guard-mutating host resolver can answer. */
    public function admitsCurrent(Authenticatable $principal): ?bool
    {
        if (! function_exists('tenancy') || ! tenancy()->initialized) {
            return false;
        }

        $model = config('auth.providers.users.model');

        if (! is_string($model) || ! $principal instanceof $model) {
            return false;
        }

        if ($this->hostBranch($principal) === 'auth-tenant-user') {
            return null;
        }

        return $this->resolveMember($principal) !== false;
    }

    /** Select the host branch once so single-key and batched resolution cannot choose different host contracts. */
    private function hostBranch(Authenticatable $principal): string
    {
        return match (true) {
            method_exists($principal, 'tenantAdmission') => 'tenant-admission',
            method_exists($principal, 'authTenantUser') => 'auth-tenant-user',
            default => 'team-contract',
        };
    }

    /** Resolve through the host-selected membership branch for a stored key, without mutating the guard. */
    private function resolveMember(Authenticatable $principal): Authenticatable|false
    {
        if ($this->hostBranch($principal) === 'tenant-admission') {
            $member = $principal->tenantAdmission();

            return $member instanceof Authenticatable ? $member : false;
        }

        if ($this->hostBranch($principal) === 'auth-tenant-user') {
            $tenant = tenant();

            if (! $tenant instanceof TeamContract || ! $tenant->hasMember($principal)) {
                return false;
            }

            $member = TenantUser::query()->find($principal->getAuthIdentifier());

            return $member instanceof Authenticatable ? $member : false;
        }

        $tenant = tenant();

        return $tenant instanceof TeamContract && $tenant->hasMember($principal)
            ? $principal
            : false;
    }

    /**
     * Resolve the list's distinct stored keys in bounded queries. Team members, tenant mirrors, and revoked machine
     * grants are loaded in batches; the same host branch selection as {@see resolveMember()} is used.
     *
     * @param  list<string>  $keys
     * @return array<string, Authenticatable>
     */
    public function membersForKeys(array $keys): array
    {
        $keys = array_values(array_unique(array_filter(array_map('strval', $keys), fn (string $key) => $key !== '')));

        if ($keys === [] || ! function_exists('tenancy') || ! tenancy()->initialized) {
            return [];
        }

        $model = config('auth.providers.users.model');

        if (! is_string($model) || ! class_exists($model) || ! is_subclass_of($model, Model::class)) {
            return [];
        }

        try {
            $principals = (new $model)->newQuery()->whereKey($keys)->get()->keyBy(fn (Authenticatable $user) => (string) $user->getAuthIdentifier());
            $tenant = tenant();

            if (! $tenant instanceof TeamContract) {
                return [];
            }

            $first = $principals->first();

            if (! $first instanceof Authenticatable) {
                return [];
            }

            $branch = $this->hostBranch($first);
            $hasTenantAdmission = $branch === 'tenant-admission';

            if ($branch === 'auth-tenant-user') {
                return $this->resolveBatchFallback([], $keys);
            }

            $activeKeys = $tenant->members()
                ->map(fn (Authenticatable $member) => (string) $member->getAuthIdentifier())
                ->intersect($keys)
                ->mapWithKeys(fn (string $key) => [$key => true]);

            if (! $hasTenantAdmission) {
                return $this->resolveBatchFallback($principals->only($activeKeys->keys())->all(), $keys);
            }

            if ($hasTenantAdmission && method_exists($tenant, 'machineIdentities')) {
                $revokedGrants = $tenant->machineIdentities()->whereIn('user_id', $keys)->get()
                    ->groupBy(fn ($grant) => (string) $grant->user_id)
                    ->filter(fn ($grants) => $grants->isNotEmpty() && $grants->every(fn ($grant) => $grant->revoked_at !== null))
                    ->keys();
                $activeKeys = $activeKeys->except($revokedGrants->all());
            }

            $mirrors = TenantUser::query()->whereKey($activeKeys->keys())->get()
                ->keyBy(fn (TenantUser $member) => (string) $member->getAuthIdentifier());

            return $this->resolveBatchFallback($mirrors->all(), $keys);
        } catch (Throwable) {
            return [];
        }
    }

    /** A batch cannot infer host-specific exceptions (for example a live machine grant with no seat); ask the door. */
    private function resolveBatchFallback(array $members, array $keys): array
    {
        foreach ($keys as $key) {
            if (isset($members[$key])) {
                continue;
            }

            $member = $this->memberForKey($key);

            if ($member instanceof Authenticatable) {
                $members[$key] = $member;
            }
        }

        return $members;
    }

    /**
     * Whether the principal is admitted, now, to at least one tenant it holds a seat row in (removed seats included as
     * candidates, so the admission check itself refuses them). Each candidate is asked inside that tenant, the way the
     * boundary asks it. "Cannot decide" and any failure count as not admitted.
     */
    public function admitsAny(Authenticatable $principal): bool
    {
        if (! $principal instanceof Model || ! method_exists($principal, 'tenants')) {
            return false;
        }

        $read = function () use ($principal): bool {
            foreach ($principal->tenants()->get() as $tenant) {
                if (! $tenant instanceof Tenant) {
                    continue;
                }

                try {
                    if ($tenant->run(fn () => $this->admitsCurrent($principal)) === true) {
                        return true;
                    }
                } catch (Throwable) {
                    continue;
                }
            }

            return false;
        };

        return function_exists('tenancy') && tenancy()->initialized ? (bool) tenancy()->central($read) : $read();
    }
}
