<?php

namespace Splicewire\Beam\Tenancy\Tests;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Splicewire\Beam\Models\CentralActivityLog;
use Splicewire\Beam\Tenancy\Provisioning\TenantProvisioningStepRegistry;
use Splicewire\Beam\Tenancy\Resolvers\SoleTenantResolver;
use Splicewire\Beam\Tenancy\Tenant;
use Splicewire\Beam\Tenancy\Tests\Fixtures\FailingSpaceTenantStep;
use Splicewire\Beam\Tenancy\Tests\Fixtures\RecordingSpaceTenantDatabaseManager;
use Splicewire\Beam\Tenancy\Tests\Fixtures\RecordingSpaceTenantStep;
use Splicewire\Beam\Tenancy\Tests\Fixtures\RecordingTenantMigrationStatus;
use Splicewire\Beam\Workflows\Display\StatusEmitter;
use Splicewire\Beam\Workflows\Display\StatusManager;
use Splicewire\Beam\Workflows\Facades\Status;
use Stancl\Tenancy\Jobs\CreateDatabase;

class SpaceTenantCommandTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('tenancy.database.managers.sqlite', RecordingSpaceTenantDatabaseManager::class);
    }

    protected function setUp(): void
    {
        parent::setUp();

        RecordingSpaceTenantDatabaseManager::reset();
        RecordingSpaceTenantStep::$ran = [];
        RecordingTenantMigrationStatus::$pending = false;
        $this->app->make(TenantProvisioningStepRegistry::class)
            ->register('default', [CreateDatabase::class, RecordingSpaceTenantStep::class]);

        config([
            'database.connections.central' => config('database.connections.testing'),
            'activitylog.activity_model' => CentralActivityLog::class,
            'activitylog.buffer.enabled' => false,
            'beam.workflows.status_log_name' => 'status',
        ]);
        Schema::connection('central')->create('activity_log', function (\Illuminate\Database\Schema\Blueprint $table): void {
            $table->increments('id');
            $table->string('log_name')->nullable();
            $table->text('description');
            $table->string('subject_type')->nullable();
            $table->string('subject_id')->nullable();
            $table->string('causer_type')->nullable();
            $table->string('causer_id')->nullable();
            $table->json('properties')->nullable();
            $table->json('attribute_changes')->nullable();
            $table->uuid('batch_uuid')->nullable();
            $table->string('event')->nullable();
            $table->timestamps();
        });
        Status::swap(new StatusManager(new StatusEmitter(config(), app('events'))));

        Artisan::command('tenants:migrate {--tenants=*} {--pretend}', function (): int {
            $this->line(RecordingTenantMigrationStatus::$pending ? 'Pending migrations remain.' : 'Nothing to migrate.');

            return 0;
        });
    }

    public function test_it_creates_one_eligible_tenant_runs_the_registered_pipeline_and_creates_no_auth_rows(): void
    {
        $createdEvents = 0;
        Tenant::created(function () use (&$createdEvents): void {
            $createdEvents++;
        });
        Queue::fake();

        $this->assertSame(0, Artisan::call('splicewire:beam:tenancy:space-tenant'));

        $tenant = Tenant::query()->sole();
        $this->assertSame([(string) $tenant->getTenantKey()], RecordingSpaceTenantStep::$ran);
        $this->assertSame($tenant->getTenantKey(), app(SoleTenantResolver::class)->resolve()->getTenantKey());
        $this->assertSame(1, RecordingSpaceTenantDatabaseManager::$createCalls);
        $this->assertSame(0, DB::table('users')->count());
        $this->assertSame(0, DB::table('tenant_users')->count());
        $this->assertSame(0, DB::table('tenant_machine_identities')->count());
        $this->assertSame(0, $createdEvents);
        Queue::assertNothingPushed();
    }

    public function test_a_complete_space_tenant_is_a_no_op_on_the_second_run(): void
    {
        $this->assertSame(0, Artisan::call('splicewire:beam:tenancy:space-tenant'));
        $firstTenant = Tenant::query()->sole();
        $firstRunCount = count(RecordingSpaceTenantStep::$ran);

        $this->assertSame(0, Artisan::call('splicewire:beam:tenancy:space-tenant'));

        $this->assertSame($firstTenant->getTenantKey(), Tenant::query()->sole()->getTenantKey());
        $this->assertCount($firstRunCount, RecordingSpaceTenantStep::$ran);
    }

    public function test_it_resumes_one_incomplete_tenant_without_recreating_its_database(): void
    {
        RecordingSpaceTenantDatabaseManager::$exists = true;
        RecordingTenantMigrationStatus::$pending = true;
        Tenant::create(['id' => 'space-resume', 'name' => 'Space resume', 'slug' => 'space-resume']);

        $this->assertSame(0, Artisan::call('splicewire:beam:tenancy:space-tenant'));

        $this->assertSame(0, RecordingSpaceTenantDatabaseManager::$createCalls);
        $this->assertSame(['space-resume'], RecordingSpaceTenantStep::$ran);
    }

    public function test_it_refuses_an_ambiguous_installation_before_running_steps(): void
    {
        Tenant::create(['id' => 'space-one', 'name' => 'Space one', 'slug' => 'space-one']);
        Tenant::create(['id' => 'space-two', 'name' => 'Space two', 'slug' => 'space-two']);

        $this->assertSame(1, Artisan::call('splicewire:beam:tenancy:space-tenant'));
        $this->assertSame([], RecordingSpaceTenantStep::$ran);
        $this->assertSame(0, RecordingSpaceTenantDatabaseManager::$createCalls);
    }

    public function test_a_failing_step_returns_nonzero_and_runs_inline_without_queueing(): void
    {
        $this->app->make(TenantProvisioningStepRegistry::class)
            ->register('default', [CreateDatabase::class, FailingSpaceTenantStep::class]);
        Queue::fake();

        $this->assertSame(1, Artisan::call('splicewire:beam:tenancy:space-tenant'));
        $this->assertStringContainsString(FailingSpaceTenantStep::class, Artisan::output());
        Queue::assertNothingPushed();
    }

    public function test_it_refuses_outside_local_or_testing(): void
    {
        $this->app['env'] = 'production';

        $this->assertSame(1, Artisan::call('splicewire:beam:tenancy:space-tenant'));
        $this->assertSame(0, Tenant::query()->count());
    }
}
