<?php

namespace Splicewire\Beam\Tenancy\Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Splicewire\Beam\Tenancy\Tenant;
use Splicewire\Beam\Tenancy\Tests\Fixtures\User;
use Stancl\Tenancy\TenancyServiceProvider;

/** A real router/stancl/member boundary on a host with no Tower provider or authorizer fake. */
class TenantBoundaryHttpTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [TenancyServiceProvider::class, ...parent::getPackageProviders($app)];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('auth.providers.users.model', User::class);
        $app['config']->set('tenancy.central_domains', ['localhost']);
        $app['config']->set('tenancy.bootstrappers', []);
        $app['config']->set('tenancy.identification.middleware', []);
        $app['config']->set('tenancy.resolver_cache', false);
        $app['config']->set('beam.tenancy.topology', 'host');
    }

    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();
        Schema::create('domains', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('domain')->unique();
            $table->string('tenant_id');
            $table->timestamps();
        });
    }

    public static function boundaryCases(): array
    {
        $cases = [];
        foreach (['host', 'path', 'sole'] as $mode) {
            foreach (['member' => 200, 'non-member' => 403, 'suspended' => 403, 'mirror-member' => 200, 'legacy-member' => 200] as $case => $status) {
                $cases["{$mode}:{$case}"] = [$mode, $case, $status];
            }
        }

        return $cases;
    }

    #[DataProvider('boundaryCases')]
    public function test_the_request_names_the_tenant_and_membership_gates_the_route(string $mode, string $case, int $status): void
    {
        config(['beam.tenancy.topology' => $mode]);
        $tenant = Tenant::create(['id' => 'acme', 'name' => 'Acme', 'slug' => 'acme']);
        $tenant->domains()->create(['domain' => 'acme']);
        if ($case === 'suspended') {
            $tenant->suspended_at = now();
            $tenant->save();
        }
        $model = match ($case) {
            'mirror-member' => BoundaryPureMember::class,
            'legacy-member' => BoundaryLegacyMember::class,
            default => User::class,
        };
        config(['auth.providers.users.model' => $model]);
        $user = $model::create(['name' => 'Member', 'email' => 'boundary@example.invalid']);
        if ($case !== 'non-member') {
            $tenant->users()->attach($user->getKey(), ['role' => 'member', 'accepted_at' => now()]);
        }
        $this->actingAs($user, 'web');

        // Missing boundary capability leaves the requested surface unmounted: the baseline
        // answers 404 instead of the expected domain response, rather than an import/setup error.
        if (Route::hasMacro('beamTenantBoundary')) {
            Route::beamTenantBoundary(function (): void {
                Route::get('boundary-proof', fn () => response()->json(['tenant' => tenant()->getTenantKey()]));
            }, authenticate: ['auth:web'], base: '', group: 'api');
        }

        $url = $mode === 'host' ? 'http://acme.localhost/boundary-proof'
            : 'http://localhost/'.($mode === 'path' ? 'w/acme/' : '').'boundary-proof';
        $response = $this->getJson($url)->assertStatus($status);
        if ($status === 200) {
            $response->assertJsonPath('tenant', 'acme');
            if ($case === 'legacy-member') {
                $this->assertInstanceOf(\Splicewire\Beam\Tenancy\Models\TenantUser::class, auth()->user());
            }
        }
    }

    public function test_host_boundary_refuses_the_central_host_before_identification(): void
    {
        Route::beamTenantBoundary(fn () => Route::get('boundary-central-proof', fn () => 'not central'), authenticate: [], base: '', group: 'api', authorize: false);
        $this->getJson('http://localhost/boundary-central-proof')->assertNotFound();
    }

    public function test_path_boundary_refuses_an_unknown_named_tenant_with_the_existing_code(): void
    {
        config(['beam.tenancy.topology' => 'path']);
        Route::beamTenantBoundary(fn () => Route::get('boundary-missing-proof', fn () => 'not missing'), authenticate: [], base: '', group: 'api', authorize: false);
        $this->getJson('http://localhost/w/missing/boundary-missing-proof')->assertNotFound();
    }

    public function test_unknown_topology_refuses_when_the_boundary_provider_boots(): void
    {
        config(['beam.tenancy.topology' => 'host,path']);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('beam.tenancy.topology must be exactly one');
        (new \Splicewire\Beam\Tenancy\TenantBoundaryServiceProvider($this->app))->boot();
    }

    public function test_config_delegates_keep_the_existing_priority_ahead_of_stancl_initializers(): void
    {
        $identify = \Splicewire\Beam\Tenancy\Http\Middleware\IdentifyTenant::class;
        $guard = \Splicewire\Beam\Tenancy\Http\Middleware\GuardCentralDomains::class;
        $initialize = \Stancl\Tenancy\Middleware\InitializeTenancyBySubdomain::class;
        $route = Route::get('boundary-priority-proof', fn () => 'ordered')->middleware([$identify, $initialize, $guard]);
        $this->assertSame([$guard, $identify, $initialize], app('router')->gatherRouteMiddleware($route));
    }

    public function test_the_config_registry_names_the_new_owner_and_key(): void
    {
        $sections = app(\Splicewire\Beam\Config\ConfigSectionRegistry::class);
        $this->assertTrue($sections->has('beam.tenancy'));
        $section = $sections->get('beam.tenancy');
        $this->assertNotNull($section);
        $this->assertSame('splicewire/laravel-beam-tenancy', $section->owner);
        $this->assertSame(\Splicewire\Beam\Tenancy\Config\TenancySection::class, $section->section);
        $this->assertFalse($sections->has('tower.tenancy'));
    }

    public function test_the_retired_tower_key_is_not_a_fallback(): void
    {
        config(['beam.tenancy.topology' => 'host', 'tower.tenancy.topology' => 'sole']);
        $this->assertSame(\Splicewire\Beam\Tenancy\TenantTopology::Host, \Splicewire\Beam\Tenancy\TenantTopology::configured());
    }

}


/** Host-declared pure membership branch; the database seat is the authority. */
class BoundaryPureMember extends User
{
    public function getForeignKey(): string
    {
        return 'user_id';
    }

    public function tenantAdmission(): ?\Illuminate\Contracts\Auth\Authenticatable
    {
        return tenant()->hasMember($this) ? $this : null;
    }
}

/** Legacy host branch installs the admitted tenant mirror on the real guard. */
class BoundaryLegacyMember extends User
{
    public function getForeignKey(): string
    {
        return 'user_id';
    }

    public function authTenantUser(): bool
    {
        if (! tenant()->hasMember($this)) {
            return false;
        }
        $mirror = \Splicewire\Beam\Tenancy\Models\TenantUser::query()->find($this->getKey());
        if ($mirror === null) {
            return false;
        }
        \Illuminate\Support\Facades\Auth::setUser($mirror);

        return true;
    }
}
