<?php

namespace Splicewire\Beam\Tenancy\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Splicewire\Beam\Localization\CodedHttpException;
use Splicewire\Beam\Tenancy\Models\TenantUser;
use Splicewire\Beam\Tenancy\Localization\TenancyError;
use Splicewire\Beam\Tenancy\TenantAdmission;

/**
 * Resolve the authenticated principal onto its tenant identity, and deny it if it has none.
 *
 * A Sanctum token in this estate is a CENTRAL credential by construction: `personal_access_tokens` lives only in the
 * `public` schema, and the host's central user model pins `$connection = 'central'`. So a token
 * authenticates on every tenant by design. The boundary that has to hold is per-tenant AUTHORIZATION, and this
 * middleware is where it lives (beam-facade 188). It runs AFTER the tenant is identified. It never identifies the
 * tenant itself: the principal is authorized against the tenant the request named, never used to pick one
 * (tower-is-splicewire D4′).
 *
 * Lifted from the flagship's `App\Http\Middleware` (tower-is-splicewire ticket 07). The flagship typed the principal
 * as its own `App\Models\User`. Here it is the host's configured user model (`auth.providers.users.model`), which is
 * the same class at the flagship, and the class whose `authTenantUser()` answers membership.
 */
class ResolveTenantUser
{
    public function handle(Request $request, Closure $next)
    {
        if (! tenancy()->initialized) {
            return $next($request);
        }

        $principal = Auth::user();

        // The guest-token path (the host's Sanctum-or-guest-token authenticator) authenticates NOBODY: it validates an
        // X-Guest-Token and passes through with no principal at all. That is a legitimate way to reach a tenant route
        // group, so a null principal is not a denial here.
        if ($principal === null) {
            return $next($request);
        }

        // The principal may ALREADY be a TenantUser: Laravel's guards cache their resolved user for the container's
        // lifetime, so a second request in the same container (every multi-call feature test, and anything that
        // re-enters the stack in-process) arrives carrying what an earlier pass set via Auth::setUser(). Do not trust
        // the carried instance: it was resolved against whichever tenant was initialized THEN. Re-resolve its key
        // against the tenant initialized NOW, which is the same membership question asked of a central user below.
        //
        // And make THAT row the principal. Confirming the current tenant has the row but keeping the carried instance
        // would admit the request with the earlier tenant's model, attributes and already-loaded roles, so downstream
        // authorization would read another tenant's role state (review-r1 HIGH, ticket 07 S1). The central-user branch
        // below establishes the same invariant through `authTenantUser()`, which sets the guard to the tenant's row.
        // The flagship's original middleware carried the same flaw.
        if ($principal instanceof TenantUser) {
            $current = app(TenantAdmission::class)->memberForKey((string) $principal->getAuthIdentifier());

            if (! $current instanceof TenantUser) {
                throw new CodedHttpException(403, TenancyError::TenantMembershipRequired);
            }

            Auth::setUser($current);

            return $next($request);
        }

        // `auth:sanctum` returns whatever the token's tokenable is, WITHOUT checking it against the configured user
        // provider. A FederationGrant is Authenticatable and uses HasApiTokens (ADR-0126's peer-federation loopback
        // principal), so a grant token satisfies `auth:sanctum` on every tenant route. The guard this replaced was
        // `method_exists($user, 'authTenantUser')`, which a grant FAILS, so the middleware did nothing and the grant
        // stayed authenticated all the way into the controller. Measured 2026-08-28: GET /api/v1/me with a grant token
        // returned 500, having run to completion and died building AuthUserData from the grant. A machine principal
        // has no tenant membership and must not reach a user route.
        $userModel = config('auth.providers.users.model');

        if (! is_string($userModel) || ! $principal instanceof $userModel) {
            throw new CodedHttpException(403, TenancyError::TenantUserPrincipalRequired);
        }

        // Deny-by-default: no membership in the initialized tenant is a 403, not a pass-through.
        //
        // A host whose user mirrors into each tenant schema (the flagship) answers through `authTenantUser()`, which
        // also puts the tenant-side row on the guard. A host with a plain central user (the Tower starter) has no
        // tenant-side row: membership is the tenant's own seat list, `TeamContract::hasMember()` on the central
        // `tenant_users` pivot, which already excludes removed seats (ticket 07 S4 fresh-install proof). Neither
        // available is a refusal, never a pass.
        //
        // The decision is {@see TenantAdmission}, the side-effect-free predicate a connected-site token's approval asks
        // too (credential-scope 09), so the two cannot disagree. For a host that offers only the side-effecting
        // `authTenantUser()`, the admission resolver checks its active seat and mirror without mutating the guard; this
        // middleware still calls `authTenantUser()` below to install the admitted tenant identity.
        $admission = app(TenantAdmission::class);
        $member = $admission->memberForKey((string) $principal->getAuthIdentifier());

        if ($member === false) {
            throw new CodedHttpException(403, TenancyError::TenantMembershipRequired);
        }

        if (method_exists($principal, 'authTenantUser') && ! $principal->authTenantUser()) {
            throw new CodedHttpException(403, TenancyError::TenantMembershipRequired);
        }

        return $next($request);
    }
}
