<?php

namespace Splicewire\Beam\Tenancy\Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Splicewire\Beam\Models\CentralActivityLog;
use Splicewire\Beam\Tenancy\Provisioning\TenantProvisioningStepRegistry;
use Splicewire\Beam\Tenancy\Tenant;
use Splicewire\Beam\Tenancy\Tests\Fixtures\RecordingSpaceTenantDatabaseManager;
use Splicewire\Beam\Tenancy\Tests\Fixtures\RecordingSpaceTenantStep;
use Splicewire\Beam\Workflows\Display\StatusEmitter;
use Splicewire\Beam\Workflows\Display\StatusManager;
use Splicewire\Beam\Workflows\Facades\Status;
use Stancl\Tenancy\Events\DatabaseMigrated;
use Stancl\Tenancy\Jobs\CreateDatabase;

class SpaceTenantLifecycleSpaceTenantCommandTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('beam.tenancy.wire_stancl_events', true);
        $app['config']->set('tenancy.database.managers.sqlite', RecordingSpaceTenantDatabaseManager::class);
    }

    protected function setUp(): void
    {
        parent::setUp();

        RecordingSpaceTenantDatabaseManager::reset();
        RecordingSpaceTenantStep::$ran = [];
        $this->app->make(TenantProvisioningStepRegistry::class)
            ->register('default', [CreateDatabase::class, RecordingSpaceTenantStep::class]);
        config([
            'database.connections.central' => config('database.connections.testing'),
            'activitylog.activity_model' => CentralActivityLog::class,
            'activitylog.buffer.enabled' => false,
            'beam.workflows.status_log_name' => 'status',
        ]);
        Schema::connection('central')->create('activity_log', function (Blueprint $table): void {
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
            $tenantKey = $this->option('tenants')[0] ?? null;
            if ($tenantKey !== null) {
                event(new DatabaseMigrated(Tenant::query()->findOrFail($tenantKey)));
            }
            $this->line('Nothing to migrate.');

            return 0;
        });
    }

    public function test_success_closes_the_provisioning_run_and_marks_the_tenant_active(): void
    {
        Queue::fake();

        $this->assertSame(0, Artisan::call('splicewire:beam:tenancy:space-tenant'));

        $tenant = Tenant::query()->sole();
        $this->assertSame('active', $tenant->provisioning_status);
        $this->assertNotNull($tenant->status_run_id);
        $runId = $tenant->status_run_id;
        $this->assertSame($runId, $tenant->status_run_closed);
        $this->assertFalse($tenant->fresh()->isBusy());

        $this->assertSame(0, Artisan::call('splicewire:beam:tenancy:space-tenant'));
        $tenant->refresh();
        $this->assertSame('active', $tenant->provisioning_status);
        $this->assertSame($runId, $tenant->status_run_id);
        $this->assertSame($runId, $tenant->status_run_closed);
        $this->assertFalse($tenant->isBusy());
        Queue::assertNothingPushed();
    }
}
