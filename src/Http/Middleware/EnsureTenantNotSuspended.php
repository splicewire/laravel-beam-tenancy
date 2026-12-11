<?php

namespace Splicewire\Beam\Tenancy\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Splicewire\Beam\Localization\CodedHttpException;
use Splicewire\Beam\Tenancy\Localization\TenancyError;
use Symfony\Component\HttpFoundation\Response;

/**
 * Blocks tenant-scoped access to a suspended tenant (app ADR-0020). Must run AFTER the tenant is identified, so
 * `tenant()` is resolved. Returns 403: the tenant exists and is frozen, so this is not a 404. Central admin routes
 * carry no tenancy middleware, so Root keeps managing a suspended tenant through them.
 *
 * Lifted from the flagship's `App\Http\Middleware` (tower-is-splicewire ticket 07): tenant request policy belongs to
 * the engine every host composes, not to one host.
 */
class EnsureTenantNotSuspended
{
    public function handle(Request $request, Closure $next): Response
    {
        $tenant = tenant();

        if ($tenant && $tenant->suspended_at !== null) {
            throw new CodedHttpException(403, TenancyError::WorkspaceSuspended);
        }

        return $next($request);
    }
}
