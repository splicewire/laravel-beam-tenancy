<?php

namespace Splicewire\Beam\Tenancy;

use Closure;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Splicewire\Beam\Tenancy\Http\Middleware\EnsureTenantNotSuspended;
use Splicewire\Beam\Tenancy\Http\Middleware\GuardCentralDomains;
use Splicewire\Beam\Tenancy\Http\Middleware\IdentifyTenant;
use Splicewire\Beam\Tenancy\Http\Middleware\ResolveTenantUser;
use Splicewire\Beam\Tenancy\Localization\TenancyError;
use Splicewire\Beam\Localization\CodedNotFoundHttpException;
use Stancl\Tenancy\Events\TenancyInitialized;
use Stancl\Tenancy\Exceptions\TenantCouldNotBeIdentifiedByPathException;
use Stancl\Tenancy\Middleware\InitializeTenancyByPath;
use Stancl\Tenancy\Resolvers\PathTenantResolver;

/** Generic tenant enclosure; hosts contribute their additional request policy. */
class TenantBoundaryServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->callAfterResolving(\Splicewire\Beam\Config\ConfigSectionRegistry::class, static function ($sections): void {
            $sections->section(\Splicewire\Beam\Tenancy\Config\TenantTopologySection::class,
                owner: 'splicewire/laravel-beam-tenancy', packageFile: __DIR__.'/../config/beam/tenancy.php');
        });
        $this->app->booting(function (): void {
            foreach (TenantTopology::configured()->reservedPrefixes() as $prefix) {
                config()->push('beam.ux.site.reserved_prefixes', $prefix);
            }
        });
    }

    public function boot(): void
    {
        TenantTopology::configured();
        Route::macro('beamTenantBoundary', function (
            Closure $routes,
            array $authenticate = ['auth:sanctum'],
            string $base = 'api/v1',
            string $group = 'api',
            array $policy = [EnsureTenantNotSuspended::class],
            bool $authorize = true,
        ): void {
            $topology = TenantTopology::configured();
            Route::middleware($topology->middleware($authenticate, $group, $policy, $authorize ? [ResolveTenantUser::class] : []))
                ->prefix($topology->prefix($base))->group($routes);
        });

        $kernel = $this->app->make(Kernel::class);
        if (method_exists($kernel, 'prependToMiddlewarePriority')) {
            // A host may use the enclosure while disabling automatic routes/tenant.php mounting.
            // Its guard must still sort before identification, authentication and tenant policy.
            foreach (array_reverse([
                \Stancl\Tenancy\Middleware\PreventAccessFromCentralDomains::class,
                \Stancl\Tenancy\Middleware\InitializeTenancyByDomain::class,
                \Stancl\Tenancy\Middleware\InitializeTenancyBySubdomain::class,
                \Stancl\Tenancy\Middleware\InitializeTenancyByDomainOrSubdomain::class,
                \Stancl\Tenancy\Middleware\InitializeTenancyByPath::class,
                \Stancl\Tenancy\Middleware\InitializeTenancyByRequestData::class,
                \Splicewire\Beam\Tenancy\Http\Middleware\InitializeTenancyBySoleTenant::class,
            ]) as $middleware) {
                $kernel->prependToMiddlewarePriority($middleware);
            }
            foreach ([IdentifyTenant::class, GuardCentralDomains::class] as $middleware) {
                $kernel->prependToMiddlewarePriority($middleware);
            }
        }

        Event::listen(TenancyInitialized::class, function (TenancyInitialized $event): void {
            if (TenantTopology::configured() === TenantTopology::Path) {
                URL::defaults([PathTenantResolver::$tenantParameterName => $event->tenancy->tenant->getTenantKey()]);
            }
        });
        InitializeTenancyByPath::$onFail = function ($exception): never {
            if ($exception instanceof TenantCouldNotBeIdentifiedByPathException) {
                throw new CodedNotFoundHttpException(TenancyError::TenantPathNotFound);
            }
            throw $exception;
        };
    }
}
