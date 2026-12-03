<?php

namespace Splicewire\Beam\Tenancy\Seats;

use Illuminate\Database\Eloquent\Model;
use Splicewire\Beam\Accounts\Contracts\TeamContract;
use Splicewire\Beam\Notifications\Contracts\AccountsDirectory;
use Splicewire\Beam\Realm\Contracts\TenancyContext;

/**
 * beam-notifications' `AccountsDirectory` port answered from the central `tenant_users` seats, for a host
 * that declared beam's teams estate `'absent'` (beam-facade 160). It is bound by
 * {@see \Splicewire\Beam\Tenancy\Concerns\WiresTenantSeatRecipients} on that declaration only; a host that
 * carries the estate gets beam-accounts' `MembershipDirectory` instead, on the same predicate.
 *
 * ## Scope is the initialised tenant (100 D4, as amended by beam-facade 160)
 *
 * The scope is the host's isolation boundary. `tenant_users` is central and pinned there, so stancl's
 * connection swap isolates nothing for it, and an unscoped read would send one tenant's notification to
 * every tenant's owners. The boundary is therefore the tenant the request has initialised:
 *
 *  - `membersOfRole()` answers the current tenant's seats holding `$role`;
 *  - `membersOfTeam()` answers the current tenant's seats when `$team` is that tenant's own slug, and
 *    nobody for any other slug (addressing another tenant is a cross-tenant disclosure, not ruled);
 *  - with no tenant initialised, both answer nobody. The caller turns that into `NoRecipientsForKind`.
 *
 * No acting user and no "current team" setting is consulted.
 *
 * ## Which seats
 *
 * {@see TeamContract::members()} as the tenant model defines it, filtered by the pivot's `role`. That is
 * the predicate every other team surface uses for "who is in this team" (a removed seat is excluded
 * there), so this directory and the members list cannot disagree. `$role` is a raw string compared to
 * the pivot column, as in `MembershipDirectory`.
 */
class TenantSeatDirectory implements AccountsDirectory
{
    public function __construct(protected TenancyContext $tenancy) {}

    public function membersOfRole(string $role): array
    {
        $tenant = $this->currentTenant();

        if ($tenant === null) {
            return [];
        }

        return $this->seats($tenant, fn (Model $member): bool => (string) $member->pivot?->role === $role);
    }

    public function membersOfTeam(string $team): array
    {
        $tenant = $this->currentTenant();

        if ($tenant === null || (string) $tenant->getAttribute('slug') !== $team) {
            return [];
        }

        return $this->seats($tenant, fn (): bool => true);
    }

    /** The initialised tenant, or null in central context. */
    protected function currentTenant(): (TeamContract&Model)|null
    {
        $tenant = $this->tenancy->currentTenant();

        return $tenant instanceof TeamContract && $tenant instanceof Model ? $tenant : null;
    }

    /**
     * @param  callable(Model): bool  $keep
     * @return list<object>
     */
    protected function seats(TeamContract $tenant, callable $keep): array
    {
        return collect($tenant->members())
            ->filter(fn (mixed $member): bool => $member instanceof Model && $keep($member))
            ->unique(fn (Model $member): mixed => $member->getKey())
            ->values()
            ->all();
    }
}
