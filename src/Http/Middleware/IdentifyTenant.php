<?php

namespace Splicewire\Beam\Tenancy\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Splicewire\Beam\Localization\CodedNotFoundHttpException;
use Splicewire\Beam\Tenancy\TenantTopology;
use Splicewire\Beam\Tenancy\Localization\TenancyError;
use Symfony\Component\HttpFoundation\Response;

/**
 * Identify the tenant the way the install's topology does, for a tenant surface whose middleware is a config list
 * rather than a `Route::towerTenantBoundary()` group (tower-is-splicewire ticket 07, orch-lead 03:31Z/03:35Z;
 * ADR-0010). It only delegates: `host` runs stancl's subdomain initializer, `sole` beam-tenancy's sole initializer.
 * There is no identification logic of its own.
 *
 * `path` needs `w/{tenant}` leading the route's URI path, and a package-mounted surface whose prefix is package config
 * has none (a `{tenant}` in its domain does not count). There it fails closed with a 404 naming the surface as
 * host/sole-only, never identifying a tenant from anything else. Moving such a surface onto `path` means giving its
 * package a prefix seam.
 */
class IdentifyTenant
{
    public function handle(Request $request, Closure $next): Response
    {
        $topology = TenantTopology::configured();
        $route = $request->route();

        // The tenant must lead the URI PATH (`w/{tenant}/…`). `parameterNames()` would also count a `{tenant}` DOMAIN
        // parameter (the data-schemas door declares one), and stancl's path initializer would then read the tenant
        // from the host name: the leak D4′ forbids (orch-peer, ticket 07).
        if ($topology === TenantTopology::Path
            && ! str_starts_with(ltrim((string) $route?->uri(), '/'), TenantTopology::Path->prefix('').'/')) {
            throw new CodedNotFoundHttpException(TenancyError::TenantSurfaceUnavailable);
        }

        return app($topology->identification())->handle($request, $next);
    }
}
