<?php

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Splicewire\Beam\Accounts\Authorization\MembershipPolicy;
use Splicewire\Beam\Accounts\Enums\Role;
use Splicewire\Beam\Accounts\Facades\BeamDemo;
use Splicewire\Beam\Accounts\Roles\RoleDefinitionRegistry;
use Splicewire\Beam\Seed\BeamSeedManifest;
use Splicewire\Beam\Seed\SeedStep;
use Splicewire\Beam\Tenancy\BeamTenancyServiceProvider;
use Splicewire\Beam\Tenancy\Database\Seeders\DemoTenantSeeder;
use Splicewire\Beam\Tenancy\Tenant;
use Splicewire\Beam\Tenancy\TenantProvisioningStatus;
use Splicewire\Beam\Tenancy\Tests\Fixtures\RecordingTenantDatabaseManager;
use Splicewire\Beam\Tenancy\Tests\Fixtures\RecordingTenantsMigrateCommand;
use Splicewire\Beam\Tenancy\Tests\Fixtures\User;
use Splicewire\Beam\Workflows\Display\StatusEmitter;
use Splicewire\Beam\Workflows\Display\StatusManager;

beforeEach(function () {
    config([
        'auth.providers.users.model' => User::class,
        'beam.accounts.user_model' => null,
        'beam.tenancy.demo.tenant.slug' => 'beam_demo',
        'beam.tenancy.demo.tenant.name' => 'Beam Demo',
    ]);

    RecordingTenantDatabaseManager::reset();
    RecordingTenantsMigrateCommand::reset();
});

/**
 * Turn this harness into a host that HAS tenant databases: register a recording manager for the
 * sqlite driver and a recording `tenants:migrate`. Both are opt-in per test, because the harness's
 * default posture — no manager, no command — is itself a case worth pinning.
 *
 * A provisioned demo tenant is stamped Active through `Tenant::markActive()`, which writes the
 * Display timeline through beam-workflows' `Status` facade to `activity_log`. Neither the facade's
 * bindings nor the table exist in this harness (it boots no beam-workflows provider), so a host
 * with tenant databases carries both — bound and shaped exactly as `tests/Postgres/PostgresTestCase`
 * does for `pools:move`.
 */
function hostWithTenantDatabases(): void
{
    config(['tenancy.database.managers.sqlite' => RecordingTenantDatabaseManager::class]);

    Artisan::registerCommand(new RecordingTenantsMigrateCommand);

    // The recording host RECORDS provisioning without creating a schema, so it records the in-tenant seat too rather
    // than performing it (this harness has no tenant schema and, deliberately, no permission tables). The seat itself is
    // proven against real tenant schemas at the flagship (DemoTenantSeatsAreUsableTest).
    app()->bind(DemoTenantSeeder::class, fn () => recordingSeeder());

    withTenancyTimeline();
}

/** The Display timeline `Tenant::markActive()` writes: beam-workflows' Status bindings and the central `activity_log`. */
function withTenancyTimeline(): void
{
    app()->singleton(StatusEmitter::class, fn ($app) => new StatusEmitter($app['config'], fn () => $app['events']));
    app()->singleton(StatusManager::class, fn ($app) => new StatusManager($app->make(StatusEmitter::class)));

    if (! Schema::hasTable('activity_log')) {
        Schema::create('activity_log', function (\Illuminate\Database\Schema\Blueprint $table) {
            $table->id();
            $table->string('log_name')->nullable();
            $table->text('description');
            $table->string('subject_type')->nullable();
            $table->string('subject_id')->nullable();
            $table->string('event')->nullable();
            $table->string('causer_type')->nullable();
            $table->string('causer_id')->nullable();
            $table->json('attribute_changes')->nullable();
            $table->json('properties')->nullable();
            $table->uuid('batch_uuid')->nullable();
            $table->timestamps();
        });
    }
}

function seedDemoTenant(): Tenant
{
    app(DemoTenantSeeder::class)->run();

    return Tenant::find(config('beam.tenancy.demo.tenant.slug'));
}

it('creates the dedicated demo tenant and seats the shared demo roster on it', function () {
    $tenant = seedDemoTenant();

    expect($tenant)->not->toBeNull()
        ->and($tenant->name)->toBe('Beam Demo');

    // One seat per SHARED subject in beam-accounts' role-derived roster — Owner/Admin/Member.
    $shared = array_filter(BeamDemo::subjects(), fn (array $s): bool => $s['shared']);

    expect($tenant->members())->toHaveCount(count($shared));

    foreach ($shared as $key => $subject) {
        $user = User::where('email', BeamDemo::email($key))->first();

        expect($user)->not->toBeNull("demo subject [{$key}] was not provisioned")
            ->and($tenant->hasMember($user))->toBeTrue()
            ->and($tenant->memberRole($user))->toEqual(app(RoleDefinitionRegistry::class)->require($subject['role']->value));
    }
});

it('seats the roster as accepted members, not pending invitations', function () {
    $tenant = seedDemoTenant();

    $member = User::where('email', BeamDemo::email(Role::Member->value))->firstOrFail();
    $pivot = $tenant->users()->wherePivot('user_id', $member->getKey())->firstOrFail()->pivot;

    expect($pivot->accepted_at)->not->toBeNull()
        ->and($pivot->removed_at)->toBeNull();
});

it('excludes the solo subject — it models a team-of-one shape, not a tenant seat', function () {
    $tenant = seedDemoTenant();

    expect(User::where('email', BeamDemo::email('solo'))->exists())->toBeFalse()
        ->and($tenant->users()->count())->toBe(3);
});

it('records the Owner-role subject as the tenant owner_email', function () {
    $tenant = seedDemoTenant();

    expect($tenant->owner_email)->toBe(BeamDemo::email(Role::Owner->value));
});

it('is idempotent — a second run duplicates no seat, no user and no tenant', function () {
    seedDemoTenant();

    $before = [
        'tenants' => DB::table('tenants')->count(),
        'users' => DB::table('users')->count(),
        'seats' => DB::table('tenant_users')->get()->map(fn ($r) => Arr::except((array) $r, 'updated_at'))->toArray(),
    ];

    // Ten seconds later, so a re-stamped `accepted_at` always differs. It used to share the first run's
    // second most of the time — and `updated_at`, which the second run's seat sync legitimately touches,
    // failed the comparison whenever the runs straddled a second boundary.
    $this->travel(10)->seconds();
    seedDemoTenant();

    $after = [
        'tenants' => DB::table('tenants')->count(),
        'users' => DB::table('users')->count(),
        'seats' => DB::table('tenant_users')->get()->map(fn ($r) => Arr::except((array) $r, 'updated_at'))->toArray(),
    ];

    // Row-for-row identical but for `updated_at`, INCLUDING `accepted_at` — the second run must not re-stamp it.
    expect($after)->toBe($before)
        ->and($before['tenants'])->toBe(1)
        ->and($before['users'])->toBe(3)
        ->and($before['seats'])->toHaveCount(3);
});

it('seeds with the demo login door shut: the scenario decides what seeds, the door only who logs in', function () {
    // seeding-scenarios 01: this was "skips itself when the demo affordances are off". The seeder no longer reads
    // BeamDemo::enabled(); a shut door keeps these subjects from logging in, on the login path.
    config(['beam.accounts.demo.enabled' => false]);

    app(DemoTenantSeeder::class)->run();

    expect(DB::table('tenants')->count())->toBe(1)
        ->and(DB::table('tenant_users')->count())->toBeGreaterThan(0);
});

it('registers itself into the beam seed manifest after beam-accounts, as a demo step behind a config gate', function () {
    $step = collect(app(BeamSeedManifest::class)->steps())
        ->firstWhere('package', 'splicewire/laravel-beam-tenancy');

    expect($step)->not->toBeNull()
        ->and($step->seeder)->toBe(DemoTenantSeeder::class)
        ->and($step->configGate)->toBe('beam.tenancy.demo.seed_tenant')
        ->and($step->memberships)->toBe([SeedStep::DEMO])
        // beam-accounts' DemoTeamSeeder registers at 10; the demo users must exist first.
        ->and($step->order)->toBeGreaterThan(10)
        // Null is no objection, and the resolved boolean is written back so the manifest's raw
        // `config($gate)` read sees the effective value.
        ->and(config('beam.tenancy.demo.seed_tenant'))->toBeTrue();
});

it('no longer reads the environment for its seed gate: production with no host opinion leaves it open', function () {
    app()['env'] = 'production';
    config(['beam.tenancy.demo.seed_tenant' => null]);
    app()->register(new BeamTenancyServiceProvider(app()), force: true);

    expect(config('beam.tenancy.demo.seed_tenant'))->toBeTrue();
});

it('is left out under the baseline scenario and seeds the demo tenant under local, in production', function () {
    app()['env'] = 'production';

    $this->artisan('splicewire:beam:seed', ['--force' => true])
        ->expectsOutputToContain('splicewire/laravel-beam-tenancy: left out by scenario baseline (does not include demo)')
        ->assertExitCode(0);

    expect(DB::table('tenants')->count())->toBe(0);

    $this->artisan('splicewire:beam:seed', ['--force' => true, '--scenario' => 'local'])
        ->expectsOutputToContain('splicewire/laravel-beam-tenancy: '.DemoTenantSeeder::class)
        ->assertExitCode(0);

    expect(DB::table('tenants')->count())->toBe(1)
        ->and(DB::table('tenant_users')->count())->toBeGreaterThan(0);
});

/**
 * ⚠️ THE DELIVERABLE.
 *
 * The dataset must DISCRIMINATE a gate — that is the whole reason this seeder exists. Before it,
 * the estate had a role-differentiated demo roster with zero central spatie roles (good) that was
 * seated on no tenant at all (useless), and every real `tenant_users` seat belonged to a root
 * account (useless in the other direction). No test could obtain "an authenticated, role-less,
 * genuine tenant member" and therefore no authorization regression test could be written.
 *
 * `manageInvitations` is beam-accounts' own {@see MembershipPolicy} ability. It is registered here
 * with the single `Gate::define` line beam-accounts' provider runs (that provider is not booted in
 * this package's harness), and it reads the actor's role through `TeamContract::memberRole()` —
 * i.e. off the seat, and off nothing else.
 *
 * The gate is CLOSED for this check: no `Gate::before`, no ambient allow. The estate has been
 * burned by authorization traces taken with a `Gate::before(fn () => true)` open, which measure
 * nothing at all.
 */
it('DELIVERABLE: the seeded dataset discriminates an authorization gate', function () {
    Gate::define('manageInvitations', [MembershipPolicy::class, 'manageInvitations']);
    Gate::define('manageMembers', [MembershipPolicy::class, 'manageMembers']);

    $tenant = seedDemoTenant();

    $owner = User::where('email', BeamDemo::email(Role::Owner->value))->firstOrFail();
    $admin = User::where('email', BeamDemo::email(Role::Admin->value))->firstOrFail();
    $member = User::where('email', BeamDemo::email(Role::Member->value))->firstOrFail();
    $outsider = User::create(['name' => 'Outsider', 'email' => 'outsider@example.test']);

    // Precondition: NOBODY here holds a central grant. There are no spatie tables in this harness,
    // so the seat is provably the only authorization signal in play.
    expect(Schema::hasTable('roles'))->toBeFalse()
        ->and(Schema::hasTable('model_has_roles'))->toBeFalse()
        ->and(Schema::hasTable('permissions'))->toBeFalse();

    // Precondition: the member is a GENUINE member of the tenant.
    expect($tenant->hasMember($member))->toBeTrue()
        ->and($tenant->memberRole($member))->toEqual(app(RoleDefinitionRegistry::class)->require(Role::Member->value));

    // The discrimination. Same tenant, same gate, three different answers, all from seeded data.
    expect($admin->can('manageInvitations', $tenant))->toBeTrue()
        ->and($member->can('manageInvitations', $tenant))->toBeFalse()
        ->and($outsider->can('manageInvitations', $tenant))->toBeFalse();

    // And the stricter tier discriminates Admin from Owner, so the roster spans both rungs.
    expect($owner->can('manageMembers', $tenant))->toBeTrue()
        ->and($admin->can('manageMembers', $tenant))->toBeFalse()
        ->and($member->can('manageMembers', $tenant))->toBeFalse();
});

/**
 * ⚠️ THE REGRESSION.
 *
 * The first cut of this seeder created the tenant row and stopped. At the flagship the host's
 * `TenantCreated` pipeline is `shouldBeQueued(true)` against a redis queue with no worker, so
 * nothing provisioned it: the row landed carrying `owner_email` and nothing else — no
 * `tenancy_db_name`, no schema — and `$tenant->run(...)` threw `Database tenant_beam-demo does
 * not exist.` Every other tenant in the estate (`system`, `demo`, `entreport`) carries the key
 * and has the schema.
 *
 * That is a landmine, not a cosmetic gap: the estate sweeps with a bare `Tenant::all()` loop, and
 * a tenant that throws on connect ABORTS the loop, leaving a partial list that reads like a
 * complete one.
 */
it('REGRESSION: provisions the tenant storage, so the row is one a sweep can connect to', function () {
    hostWithTenantDatabases();

    $tenant = seedDemoTenant();

    // The key stancl derives the connection from — absent on the broken row.
    expect($tenant->getInternal('db_name'))->toBe('tenant_beam_demo')
        ->and(DB::table('tenants')->where('id', 'beam_demo')->value('data'))
        ->toContain('tenancy_db_name');

    // And the storage was actually asked for, once.
    expect(RecordingTenantDatabaseManager::$created)->toBe(['tenant_beam_demo']);
});

/**
 * Provisioned means ACTIVE. The first provisioning cut created the storage and stamped nothing:
 * `tenant()` sets only name/slug and no host pipeline runs, so the row landed with
 * `provisioning_status = NULL` — and a fresh site's operator dashboard counted its one tenant as
 * Active 0 (realm-dashboards ticket 10 review). The stamp goes through the model's own terminal
 * marker, the one a host's pipeline and `pools:move` end on.
 */
it('stamps the demo tenant Active once its storage is provisioned, and never a second time', function () {
    hostWithTenantDatabases();

    $tenant = seedDemoTenant();

    expect($tenant->provisioning_status)->toBe(TenantProvisioningStatus::Active->value);

    // The marker's own evidence: one terminal `complete` event on the timeline...
    $complete = DB::table('activity_log')->where('subject_id', 'beam_demo')->where('event', 'complete');
    expect($complete->count())->toBe(1);

    // ...and a second run leaves it at one: an Active tenant is not re-marked.
    seedDemoTenant();

    expect(Tenant::find('beam_demo')->provisioning_status)->toBe(TenantProvisioningStatus::Active->value)
        ->and($complete->count())->toBe(1);
});

it('does not claim Active for a tenant whose storage it could not provision', function () {
    // The harness's default posture: no manager, so nothing was provisioned and nothing is stamped.
    $tenant = seedDemoTenant();

    expect($tenant->provisioning_status)->toBeNull();
});

/**
 * A tenant pass that FAILS must fail the seed (launch G6, integrator ruling 2026-10-17). The seeder called
 * `tenants:migrate`, ignored its exit code, and marked the tenant Active, so a fresh fixture reported "demo tenant
 * ready" while its tenant schema never got its shared estate. That hid two reds for weeks.
 */
it('fails the seed, and claims nothing Active, when the scoped tenants:migrate exits non-zero', function () {
    hostWithTenantDatabases();
    Artisan::registerCommand(new class extends Illuminate\Console\Command
    {
        protected $signature = 'tenants:migrate {--tenants=*}';

        public function handle(): int
        {
            $this->error('SQLSTATE[42P01]: relation "lunar_products" does not exist');

            return self::FAILURE;
        }
    });

    expect(fn () => app(DemoTenantSeeder::class)->run())
        ->toThrow(RuntimeException::class, 'tenants:migrate exited 1');

    expect(Tenant::find(config('beam.tenancy.demo.tenant.slug'))?->provisioning_status)
        ->not->toBe(TenantProvisioningStatus::Active->value);
});

it('migrates the new schema, SCOPED to its own tenant key and never fanned out', function () {
    hostWithTenantDatabases();

    seedDemoTenant();

    expect(RecordingTenantsMigrateCommand::$calls)->toBe([['beam_demo']]);
});

it('provisions idempotently — a second run creates no second database', function () {
    hostWithTenantDatabases();

    seedDemoTenant();
    seedDemoTenant();

    // stancl's own `ensureTenantCanBeCreated()` THROWS on an existing database rather than
    // no-opping, so the seeder must check before dispatching, not lean on the job.
    expect(RecordingTenantDatabaseManager::$created)->toBe(['tenant_beam_demo'])
        ->and(RecordingTenantsMigrateCommand::$calls)->toHaveCount(2);
});

it('leaves storage alone when the host already provisioned it', function () {
    hostWithTenantDatabases();

    // A host whose TenantCreated pipeline ran normally: the schema is already there.
    RecordingTenantDatabaseManager::$existing = ['tenant_beam_demo'];

    seedDemoTenant();

    expect(RecordingTenantDatabaseManager::$created)->toBe([]);
});

it('still seats the roster on a host with no tenant-database manager, and warns instead of throwing', function () {
    // The harness's default posture, and a real one: `tenancy.database.managers` is empty. Whether
    // this host provisions tenant databases is a fact about the HOST, so it is advisory.
    $tenant = seedDemoTenant();

    expect($tenant->getInternal('db_name'))->toBeNull()
        ->and($tenant->members())->toHaveCount(3);
});

it('does not provision when the host says something else owns the storage', function () {
    hostWithTenantDatabases();
    config(['beam.tenancy.demo.tenant.provision' => false]);

    $tenant = seedDemoTenant();

    expect(RecordingTenantDatabaseManager::$created)->toBe([])
        ->and(RecordingTenantsMigrateCommand::$calls)->toBe([])
        ->and($tenant->members())->toHaveCount(3);
});

/**
 * The hyphen. `tenant_beam-demo` is not a legal bare Postgres identifier, and the slug is spliced
 * into a schema name, a `search_path`, a Redis `prefix_base` and a search-index name. Whether the
 * slug is a bare identifier is the one thing the DECLARATION's author can get right without
 * knowing the host — so this one throws where the rest of the class warns.
 */
it('refuses a slug that is not a bare identifier — the shipped default was hyphenated', function () {
    config(['beam.tenancy.demo.tenant.slug' => 'beam-demo']);

    expect(fn () => app(DemoTenantSeeder::class)->run())
        ->toThrow(InvalidArgumentException::class, 'beam-demo');

    expect(DB::table('tenants')->count())->toBe(0);
});

it('ships an underscore default, matching every tenant id already in the estate', function () {
    // Re-read the package config rather than the value beforeEach set, so this pins the SHIPPED
    // default and not the test's own fixture.
    $shipped = require __DIR__.'/../config/beam/tenancy.php';

    expect($shipped['demo']['tenant']['slug'])->toBe('beam_demo')
        ->and($shipped['demo']['tenant']['provision'])->toBeTrue();
});

/**
 * The seats must be USABLE (nomination 2026-10-06 01:40Z; launch row b8d2a72d). A central `tenant_users` seat alone is
 * refused by a host's `ResolveTenantUser` ("You are not a member of this tenant.") until the tenant's own schema holds the
 * seat's `TenantUser`. Measured on the flagship: demo-owner had the central owner pivot and no tenant row, so its own
 * workspace answered 403. On a host whose tenant storage is ready the seeder seats each subject IN the tenant too, the way
 * `Tenant::assignOwner()` does: the TenantUser, plus the tenant `Admin` role for the Owner and Admin seats.
 */
function recordingSeeder(): DemoTenantSeeder
{
    return new class extends DemoTenantSeeder
    {
        /** @var list<array{email: string, role: string}> */
        public array $seated = [];

        protected function seatInTenant(Illuminate\Database\Eloquent\Model $tenant, Illuminate\Contracts\Auth\Authenticatable $user, Role $role): void
        {
            $this->seated[] = ['email' => $user->getAttribute('email'), 'role' => $role->value];
        }
    };
}

it('seats every shared subject in the tenant once its storage is ready', function () {
    hostWithTenantDatabases();
    $seeder = app(DemoTenantSeeder::class);
    $seeder->run();

    expect(collect($seeder->seated)->pluck('email')->sort()->values()->all())
        ->toBe(collect(BeamDemo::subjects())->filter(fn ($s) => $s['shared'])->keys()->map(fn ($k) => BeamDemo::email($k))->sort()->values()->all());
    expect(collect($seeder->seated)->pluck('role')->all())->toContain(Role::Owner->value, Role::Admin->value, Role::Member->value);
});

it('seats nobody in the tenant when its storage is not ready, and keeps the central seats', function () {
    $seeder = recordingSeeder();
    $seeder->run();

    expect($seeder->seated)->toBe([])
        ->and(Tenant::find(config('beam.tenancy.demo.tenant.slug'))->members())->toHaveCount(3);
});

/**
 * A host that owns `users` CENTRAL-only (a Commerce-shaped starter: beam-accounts' `publish_auth_migrations` 'absent')
 * provisions and migrates the demo tenant, but its schema holds no `users` table, so there is no `TenantUser` to seat.
 * The seeder entered the tenant anyway and `TenantUser::updateOrCreate` failed with "relation users does not exist"
 * (launch G6 discovery c, 2026-10-17, tenantfresh_commerce_*). The tenant here is REAL storage: a sqlite tenant database
 * created by stancl's own manager and entered through its database bootstrapper, migrated with nothing, which is what a
 * Commerce tenant pass leaves of `users`.
 */
it('keeps the seats central and warns when the ready tenant schema has no users table', function () {
    $dir = sys_get_temp_dir().'/beam-tenancy-central-seat-'.bin2hex(random_bytes(4));
    mkdir($dir);
    app()->useDatabasePath($dir);

    config([
        'tenancy.database.managers.sqlite' => \Stancl\Tenancy\TenantDatabaseManagers\SQLiteDatabaseManager::class,
        'tenancy.bootstrappers' => [\Stancl\Tenancy\Bootstrappers\DatabaseTenancyBootstrapper::class],
    ]);
    app()->singleton(\Stancl\Tenancy\Tenancy::class);
    Illuminate\Support\Facades\Event::listen(\Stancl\Tenancy\Events\TenancyInitialized::class, \Stancl\Tenancy\Listeners\BootstrapTenancy::class);
    Illuminate\Support\Facades\Event::listen(\Stancl\Tenancy\Events\TenancyEnded::class, \Stancl\Tenancy\Listeners\RevertToCentralContext::class);
    Artisan::registerCommand(new RecordingTenantsMigrateCommand);
    withTenancyTimeline();

    $warnings = [];
    $seeder = new DemoTenantSeeder;
    $seeder->setCommand(new class($warnings) extends Illuminate\Console\Command
    {
        public function __construct(private array &$warnings)
        {
            parent::__construct('recording');
        }

        public function warn($string, $verbosity = null)
        {
            $this->warnings[] = (string) $string;
        }

        public function info($string, $verbosity = null) {}
    });

    try {
        $seeder->run();

        $tenant = Tenant::find(config('beam.tenancy.demo.tenant.slug'));
        $tenantDb = $dir.'/'.$tenant->database()->getName();

        expect(file_exists($tenantDb))->toBeTrue('the tenant storage was not really provisioned, so this test proves nothing')
            ->and(RecordingTenantsMigrateCommand::$calls)->toHaveCount(1)
            ->and($tenant->members())->toHaveCount(3)
            ->and($tenant->owner_email)->toBe(BeamDemo::email(Role::Owner->value))
            ->and(implode("\n", $warnings))->toContain('no users table');

        // Central context is restored, and the tenant schema is untouched: still no users table.
        expect(tenancy()->initialized)->toBeFalse();
        $tenant->run(fn () => expect(Schema::hasTable('users'))->toBeFalse());
    } finally {
        foreach (glob($dir.'/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($dir);
    }
});
