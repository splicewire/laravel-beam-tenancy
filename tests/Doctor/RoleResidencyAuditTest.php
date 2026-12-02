<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Rushing\Doctor\DoctorStatus;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Splicewire\Beam\Doctor\BeamDoctorManifest;
use Splicewire\Beam\Tenancy\Doctor\RoleResidencyAudit;
use Splicewire\Beam\Tenancy\Tenant;
use Splicewire\Beam\Tenancy\Tests\Fixtures\CentralPermission;
use Splicewire\Beam\Tenancy\Tests\Fixtures\CentralRole;
use Splicewire\Beam\Tenancy\Tests\Fixtures\DirectorySqliteDatabaseManager;
use Stancl\Tenancy\Bootstrappers\DatabaseTenancyBootstrapper;
use Stancl\Tenancy\Events\TenancyEnded;
use Stancl\Tenancy\Events\TenancyInitialized;
use Stancl\Tenancy\Listeners\BootstrapTenancy;
use Stancl\Tenancy\Listeners\RevertToCentralContext;
use Stancl\Tenancy\Tenancy;

/**
 * api-surface-coherence 152(b): the guard splicewire-app ADR-0226 owes. The failure it reproduces is tower f670bd6:
 * Role and Permission pinned to `central` with no data migration, so the assignments already written in the tenant
 * schemas stayed there and the gate read an empty central set.
 *
 * Tenant contexts here are REAL. The harness turns stancl's events off (TestCase.php:80) and does not bind the
 * `Tenancy` singleton, so on its own `initialize()` flips a flag on a throwaway object and the "tenant" still reads
 * the central connection. This file binds the singleton, wires BootstrapTenancy and RevertToCentralContext, and
 * gives each tenant its own sqlite file through stancl's DatabaseTenancyBootstrapper
 * ({@see DirectorySqliteDatabaseManager}). Entering a tenant switches the default connection to that file.
 *
 * Which test fails when the audit's tenant handling is removed:
 * - the tenant `initialize()`: 'warns about a stray that exists only in a tenant relation' (the tenant pass then
 *   reads the central default, which holds no rows);
 * - the tenant `observe()`: the same test (nothing is read in the tenant);
 * - the `finally` `end()`: 'records a tenant it could not read, ends it, and measures the rest' and
 *   'stops the sweep when a tenant will not end' (the last tenant stays initialized);
 * - the restore of an active tenant: 'restores a tenant that was active when the doctor ran';
 * - the catch around that restore: 'keeps what it gathered when the tenant active at entry cannot be restored'
 *   (without it the exception reaches run()'s catch-all, which reports that nothing was measured);
 * - physical identity (comparing connection names): 'treats two connection names that reach one relation as one'.
 */
function residencyDir(): string
{
    return (string) config('beam-tenancy-test.residency_dir');
}

function residencyTables(string $connection): void
{
    Schema::connection($connection)->create('roles', function ($table) {
        $table->id();
        $table->string('name');
        $table->string('guard_name');
        $table->timestamps();
    });

    Schema::connection($connection)->create('permissions', function ($table) {
        $table->id();
        $table->string('name');
        $table->string('guard_name');
        $table->timestamps();
    });

    Schema::connection($connection)->create('model_has_roles', function ($table) {
        $table->unsignedBigInteger('role_id');
        $table->string('model_type');
        $table->string('model_id');
    });

    Schema::connection($connection)->create('model_has_permissions', function ($table) {
        $table->unsignedBigInteger('permission_id');
        $table->string('model_type');
        $table->string('model_id');
    });
}

/** Tables a read fails on: the definition tables have no `guard_name`, so the guard join throws. */
function residencyBrokenTables(string $connection): void
{
    Schema::connection($connection)->create('roles', function ($table) {
        $table->id();
        $table->string('name');
    });

    Schema::connection($connection)->create('model_has_roles', function ($table) {
        $table->unsignedBigInteger('role_id');
        $table->string('model_type');
        $table->string('model_id');
    });

    $roleId = DB::connection($connection)->table('roles')->insertGetId(['name' => 'Admin']);
    DB::connection($connection)->table('model_has_roles')
        ->insert(['role_id' => $roleId, 'model_type' => 'App\\Models\\User', 'model_id' => 'u1']);
}

/** Assign one role and one permission on `$guard` in the tables on `$connection`. */
function residencyAssign(string $connection, string $guard): void
{
    $db = DB::connection($connection);

    $roleId = $db->table('roles')->insertGetId(['name' => 'Admin', 'guard_name' => $guard]);
    $permissionId = $db->table('permissions')->insertGetId(['name' => 'silos.view', 'guard_name' => $guard]);

    $db->table('model_has_roles')->insert(['role_id' => $roleId, 'model_type' => 'App\\Models\\User', 'model_id' => 'u1']);
    $db->table('model_has_permissions')->insert(['permission_id' => $permissionId, 'model_type' => 'App\\Models\\User', 'model_id' => 'u1']);
}

/** Declare a `central` sqlite-file connection, bind the central-pinned fixtures, and build the tables on both sides. */
function residencyCentralHost(): void
{
    $path = residencyDir().'/central.sqlite';
    touch($path);

    config([
        'database.connections.central' => ['driver' => 'sqlite', 'database' => $path, 'prefix' => ''],
        'permission.models.role' => CentralRole::class,
        'permission.models.permission' => CentralPermission::class,
    ]);

    residencyTables('central');
    residencyTables('testing');
}

/**
 * A tenant with its own sqlite file, its tables built, and (unless `$guard` is null) one role and one permission
 * assigned on `$guard` inside it. `$broken` builds tables a read fails on instead.
 */
function residencyTenant(string $id, ?string $guard = 'web', bool $broken = false): Tenant
{
    $tenant = Tenant::create(['id' => $id]);
    $path = $tenant->database()->connection()['database'];
    touch($path);

    config(['database.connections.residency_seed' => ['driver' => 'sqlite', 'database' => $path, 'prefix' => '']]);

    if ($broken) {
        residencyBrokenTables('residency_seed');
    } else {
        residencyTables('residency_seed');

        if ($guard !== null) {
            residencyAssign('residency_seed', $guard);
        }
    }

    DB::purge('residency_seed');

    return $tenant;
}

beforeEach(function () {
    $dir = sys_get_temp_dir().'/beam-tenancy-residency-'.getmypid().'-'.bin2hex(random_bytes(6));
    mkdir($dir);

    app()->singleton(Tenancy::class);
    Event::listen(TenancyInitialized::class, BootstrapTenancy::class);
    Event::listen(TenancyEnded::class, RevertToCentralContext::class);

    config([
        'beam-tenancy-test.residency_dir' => $dir,
        'tenancy.bootstrappers' => [DatabaseTenancyBootstrapper::class],
        'tenancy.database.managers' => ['sqlite' => DirectorySqliteDatabaseManager::class],
        'auth.guards' => ['web' => ['driver' => 'session', 'provider' => 'users']],
    ]);
});

afterEach(function () {
    try {
        if (tenancy()->initialized) {
            tenancy()->end();
        }
    } catch (Throwable) {
        // A test that makes end() throw has already asserted what it needed.
    }

    foreach (['central', 'alias', 'tenant', 'residency_seed'] as $connection) {
        DB::purge($connection);
    }

    $dir = residencyDir();

    if ($dir !== '' && is_dir($dir)) {
        foreach (glob($dir.'/*') ?: [] as $file) {
            unlink($file);
        }

        rmdir($dir);
    }
});

it('warns when assignments sit on the central default connection but the bound models read central', function () {
    residencyCentralHost();
    residencyAssign('testing', 'web');

    // Central is empty: a gate reading the bound models sees nothing. That is the defect.
    expect(DB::connection('central')->table('model_has_roles')->count())->toBe(0);

    $findings = (new RoleResidencyAudit)->run();

    expect($findings)->toHaveCount(1)
        ->and($findings[0]->status)->toBe(DoctorStatus::Warn)
        ->and($findings[0]->conclusive)->toBeTrue()
        ->and($findings[0]->detail)->toContain('1 `model_has_roles` row(s) on an authenticated guard sit on connection `testing` in the central context')
        ->and($findings[0]->detail)->toContain('1 `model_has_permissions` row(s) on an authenticated guard')
        ->and($findings[0]->detail)->toContain(CentralRole::class);
});

it('passes when the assignments sit where the bound models read them', function () {
    residencyCentralHost();
    residencyAssign('central', 'web');

    $findings = (new RoleResidencyAudit)->run();

    expect($findings[0]->status)->toBe(DoctorStatus::Pass)
        ->and($findings[0]->conclusive)->toBeTrue()
        ->and($findings[0]->detail)->toContain('sits where its bound model reads it');
});

it('names only the bound model when one of the two is bound', function () {
    residencyCentralHost();
    config(['permission.models.permission' => null]);
    residencyAssign('central', 'web');

    $findings = (new RoleResidencyAudit)->run();

    expect($findings[0]->status)->toBe(DoctorStatus::Pass)
        ->and($findings[0]->detail)->toContain('Every role assignment on an authenticated guard')
        ->and($findings[0]->detail)->not->toContain('permission assignment');
});

it('passes for an unpinned host, where model and default connection are the same relation', function () {
    config([
        'permission.models.role' => Role::class,
        'permission.models.permission' => Permission::class,
    ]);
    residencyTables('testing');
    residencyAssign('testing', 'web');

    $findings = (new RoleResidencyAudit)->run();

    expect($findings[0]->status)->toBe(DoctorStatus::Pass)
        ->and($findings[0]->conclusive)->toBeTrue();
});

it('ignores assignments on a guard the host does not authenticate', function () {
    residencyCentralHost();

    // A guard absent from auth.guards. (On the flagship lunar registers `staff` INTO auth.guards, so there a staff
    // assignment IS reported; this harness does not boot lunar.)
    residencyAssign('testing', 'staff');

    expect((new RoleResidencyAudit)->run()[0]->status)->toBe(DoctorStatus::Pass);
});

it('warns about a stray that exists only in a tenant relation, the tower f670bd6 shape', function () {
    residencyCentralHost();
    residencyTenant('acme-residency-key');

    // Central and the central default are both empty: only the tenant's own relation holds the rows.
    expect(DB::connection('central')->table('model_has_roles')->count())->toBe(0)
        ->and(DB::connection('testing')->table('model_has_roles')->count())->toBe(0);

    $findings = (new RoleResidencyAudit)->run();

    expect($findings[0]->status)->toBe(DoctorStatus::Warn)
        ->and($findings[0]->conclusive)->toBeTrue()
        ->and($findings[0]->detail)->toContain('1 `model_has_roles` row(s) on an authenticated guard sit in 1 distinct tenant relation(s)')
        ->and($findings[0]->detail)->toContain('the central context and 1 of 1 tenant context(s)')
        ->and($findings[0]->detail)->not->toContain('acme-residency-key')
        ->and(tenancy()->initialized)->toBeFalse()
        ->and(DB::getDefaultConnection())->toBe('testing');
});

it('aggregates strays in many tenants into one line with a count', function () {
    residencyCentralHost();
    residencyTenant('one');
    residencyTenant('two');

    $detail = (new RoleResidencyAudit)->run()[0]->detail;

    expect($detail)->toContain('2 `model_has_roles` row(s) on an authenticated guard sit in 2 distinct tenant relation(s)')
        ->and(substr_count($detail, '`model_has_roles` row(s)'))->toBe(1);
});

it('records a tenant it could not read, ends it, and measures the rest', function () {
    residencyCentralHost();
    residencyTenant('a-clean', null);
    residencyTenant('z-broken', broken: true);

    $findings = (new RoleResidencyAudit)->run();

    expect($findings[0]->status)->toBe(DoctorStatus::Warn)
        ->and($findings[0]->conclusive)->toBeFalse()
        ->and($findings[0]->detail)->toContain('not a clean result')
        ->and($findings[0]->detail)->toContain('1 tenant(s) were entered but could not be read (QueryException')
        ->and($findings[0]->detail)->toContain('1 of 2 tenant context(s)')
        ->and(tenancy()->initialized)->toBeFalse()
        ->and(DB::getDefaultConnection())->toBe('testing');
});

it('records a tenant it could not enter, by exception class and never by message or key', function () {
    residencyCentralHost();
    residencyTenant('locked-key', null);

    Event::listen(TenancyInitialized::class, function (TenancyInitialized $event) {
        if ($event->tenancy->tenant->getTenantKey() === 'locked-key') {
            throw new RuntimeException('tenant_locked-key is unreachable');
        }
    });

    $findings = (new RoleResidencyAudit)->run();

    expect($findings[0]->status)->toBe(DoctorStatus::Warn)
        ->and($findings[0]->conclusive)->toBeFalse()
        ->and($findings[0]->detail)->toContain('1 tenant(s) could not be entered (RuntimeException x1)')
        ->and($findings[0]->detail)->not->toContain('locked-key')
        ->and(tenancy()->initialized)->toBeFalse();
});

it('stops the sweep when a tenant will not end, and says the end state is wrong', function () {
    residencyCentralHost();
    residencyTenant('a-sticky', null);
    residencyTenant('b-after');

    $thrown = false;
    Event::listen(TenancyEnded::class, function (TenancyEnded $event) use (&$thrown) {
        if (! $thrown && $event->tenancy->tenant->getTenantKey() === 'a-sticky') {
            $thrown = true;

            throw new RuntimeException('revert failed');
        }
    });

    $findings = (new RoleResidencyAudit)->run();

    // b-after holds a stray, but it is never entered: the sweep stopped at a-sticky.
    expect($findings[0]->status)->toBe(DoctorStatus::Warn)
        ->and($findings[0]->conclusive)->toBeFalse()
        ->and($findings[0]->detail)->toContain('1 tenant(s) would not end')
        ->and($findings[0]->detail)->toContain('the sweep stopped')
        ->and($findings[0]->detail)->toContain('did not match the state at entry')
        ->and($findings[0]->detail)->toContain('1 of 2 tenant context(s)')
        ->and($findings[0]->detail)->not->toContain('distinct tenant relation(s)');
});

it('restores a tenant that was active when the doctor ran, even after a tenant fails', function () {
    residencyCentralHost();
    $home = residencyTenant('home', null);
    residencyTenant('z-broken', broken: true);
    $homePath = $home->database()->connection()['database'];

    tenancy()->initialize($home);
    expect(DB::getDefaultConnection())->toBe('tenant');

    $findings = (new RoleResidencyAudit)->run();

    expect($findings[0]->status)->toBe(DoctorStatus::Warn)
        ->and(tenancy()->initialized)->toBeTrue()
        ->and(tenancy()->tenant->getTenantKey())->toBe('home')
        ->and(DB::getDefaultConnection())->toBe('tenant')
        ->and(DB::connection()->getConfig('database'))->toBe($homePath);
});

it('keeps what it gathered when the tenant active at entry cannot be restored', function () {
    residencyCentralHost();
    residencyTenant('a-sticky');
    $home = residencyTenant('home', null);

    tenancy()->initialize($home);

    // a-sticky never ends: every revert throws, including the one stancl runs when the audit re-enters `home`.
    Event::listen(TenancyEnded::class, function (TenancyEnded $event) {
        if ($event->tenancy->tenant->getTenantKey() === 'a-sticky') {
            throw new RuntimeException('revert failed');
        }
    });

    $findings = (new RoleResidencyAudit)->run();

    expect($findings[0]->status)->toBe(DoctorStatus::Warn)
        ->and($findings[0]->conclusive)->toBeFalse()
        ->and($findings[0]->detail)->not->toContain('nothing was measured')
        ->and($findings[0]->detail)->toContain('1 `model_has_roles` row(s) on an authenticated guard sit in 1 distinct tenant relation(s)')
        ->and($findings[0]->detail)->toContain('1 tenant(s) would not end (RuntimeException x1)')
        ->and($findings[0]->detail)->toContain('the tenant active at entry could not be restored (RuntimeException x1)')
        ->and($findings[0]->detail)->toContain('did not match the state at entry')
        ->and($findings[0]->detail)->toContain('1 of 2 tenant context(s)')
        ->and(DB::getDefaultConnection())->toBe('tenant');
});

it('treats two connection names that reach one relation as one', function () {
    residencyCentralHost();
    residencyAssign('central', 'web');

    // `alias` spells the same file differently, and is this host's central (store) connection.
    config([
        'database.connections.alias' => ['driver' => 'sqlite', 'database' => residencyDir().'/./central.sqlite', 'prefix' => ''],
        'tenancy.database.central_connection' => 'alias',
    ]);
    Schema::connection('alias')->create('tenants', function ($table) {
        $table->string('id')->primary();
        $table->json('data')->nullable();
        $table->timestamps();
    });

    $findings = (new RoleResidencyAudit)->run();

    expect($findings[0]->status)->toBe(DoctorStatus::Pass)
        ->and($findings[0]->conclusive)->toBeTrue();
});

it('does not pass a read/write split connection it cannot identify', function () {
    residencyCentralHost();
    $path = residencyDir().'/central.sqlite';
    config(['database.connections.central' => [
        'driver' => 'sqlite', 'database' => $path, 'prefix' => '',
        'read' => ['database' => $path], 'write' => ['database' => $path],
    ]]);
    DB::purge('central');

    $findings = (new RoleResidencyAudit)->run();

    expect($findings[0]->conclusive)->toBeFalse()
        ->and($findings[0]->detail)->toContain('a read/write split connection has no single relation to identify');
});

it('is inconclusive, not failing, when the permission tables are absent', function () {
    config([
        'permission.models.role' => Role::class,
        'permission.models.permission' => Permission::class,
    ]);

    $findings = (new RoleResidencyAudit)->run();

    expect($findings[0]->status)->toBe(DoctorStatus::Pass)
        ->and($findings[0]->conclusive)->toBeFalse();
});

it('is inconclusive when the bound connection cannot be read, and prints no exception message', function () {
    config(['permission.models.role' => CentralRole::class, 'permission.models.permission' => CentralPermission::class]);
    config(['database.connections.central' => null]);

    $findings = (new RoleResidencyAudit)->run();

    expect($findings)->toHaveCount(1)
        ->and($findings[0]->status)->not->toBe(DoctorStatus::Fail)
        ->and($findings[0]->conclusive)->toBeFalse()
        ->and($findings[0]->detail)->toContain('InvalidArgumentException')
        ->and($findings[0]->detail)->not->toContain('not configured');
});

it('is registered with the doctor as advisory, so host data can never fail a run', function () {
    $registration = collect(app(BeamDoctorManifest::class)->registrations())
        ->firstWhere(fn ($registration) => $registration->audit === RoleResidencyAudit::class);

    expect($registration)->not->toBeNull()
        ->and($registration->gate)->toBeFalse();
});
