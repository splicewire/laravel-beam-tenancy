<?php

namespace Splicewire\Beam\Tenancy\Tests;

use Illuminate\Support\Facades\Route;
use Splicewire\Beam\Tenancy\Http\Middleware\GuardCentralDomains;
use Splicewire\Beam\Tenancy\Http\Middleware\IdentifyTenant;
use Stancl\Tenancy\Middleware\InitializeTenancyBySubdomain;
use Stancl\Tenancy\TenancyServiceProvider;

class TenantBoundaryHostRoutingPriorityTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [TenancyServiceProvider::class, ...parent::getPackageProviders($app)];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('beam.tenancy.wire_host_routing', true);
        $app['config']->set('beam.tenancy.topology', 'host');
    }

    public function test_host_route_wiring_keeps_boundary_guards_ahead_of_stancl_initializers(): void
    {
        $route = Route::get('boundary-host-priority-proof', fn () => 'ordered')
            ->middleware([IdentifyTenant::class, InitializeTenancyBySubdomain::class, GuardCentralDomains::class]);

        $this->assertSame([
            GuardCentralDomains::class,
            IdentifyTenant::class,
            InitializeTenancyBySubdomain::class,
        ], app('router')->gatherRouteMiddleware($route));
    }
}
