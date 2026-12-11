<?php

namespace Splicewire\Beam\Tenancy\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Splicewire\Beam\Tenancy\TenantTopology;
use Stancl\Tenancy\Middleware\PreventAccessFromCentralDomains;
use Symfony\Component\HttpFoundation\Response;

/**
 * stancl's central-domain guard, applied the way the install's topology applies it (tower-is-splicewire ticket 07;
 * ADR-0010): in `host` it delegates to `PreventAccessFromCentralDomains`, and in `path` and `sole` it passes, because
 * there the tenant surfaces are served ON the central host and the guard would refuse every request. It is the
 * config-list counterpart of the guard `Route::towerTenantBoundary()` adds in `host` only.
 */
class GuardCentralDomains
{
    public function handle(Request $request, Closure $next): Response
    {
        if (TenantTopology::configured() !== TenantTopology::Host) {
            return $next($request);
        }

        return app(PreventAccessFromCentralDomains::class)->handle($request, $next);
    }
}
