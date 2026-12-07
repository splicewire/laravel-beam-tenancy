<?php

namespace Splicewire\Beam\Tenancy\Commands;

use Illuminate\Console\Command;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Artisan;
use RuntimeException;
use Splicewire\Beam\Tenancy\Provisioning\TenantProvisioningStepRegistry;
use Splicewire\Beam\Tenancy\Tenant;
use Stancl\Tenancy\Contracts\TenantDatabaseManager;
use Stancl\Tenancy\Contracts\TenantWithDatabase;
use Stancl\Tenancy\Jobs\CreateDatabase;
use Throwable;

/** Provision the single user-free tenant a local, sole-tenant host needs to serve its product UI. */
class ProvisionSpaceTenant extends Command
{
    protected $signature = 'splicewire:beam:tenancy:space-tenant';

    protected $description = 'Create or resume the one tenant in a local space through its registered provisioning pipeline';

    public function handle(Dispatcher $dispatcher): int
    {
        if (! app()->environment(['local', 'testing'])) {
            $this->components->error('Space tenant provisioning is limited to local and testing environments.');

            return self::FAILURE;
        }

        try {
            $tenants = $this->eligibleTenants();

            if ($tenants->count() > 1) {
                throw new RuntimeException('Refusing an ambiguous installation: more than one non-system tenant exists.');
            }

            $tenant = $tenants->first();

            if ($tenant !== null && $this->isComplete($tenant)) {
                $this->components->info('The sole space tenant is already provisioned.');

                return self::SUCCESS;
            }

            $steps = $this->pipeline();
            $hasCreateDatabase = in_array(CreateDatabase::class, $steps, true);

            if (! $hasCreateDatabase) {
                throw new RuntimeException('The registered default provisioning pipeline does not include CreateDatabase.');
            }

            $tenant ??= $this->createTenant();
            $manager = $this->databaseManager($tenant);
            $databaseExists = $manager->databaseExists($this->databaseName($tenant));

            foreach ($steps as $step) {
                if (! is_string($step) || ! class_exists($step)) {
                    throw new RuntimeException('The registered default provisioning pipeline contains an invalid step.');
                }

                if ($databaseExists && $step === CreateDatabase::class) {
                    continue;
                }

                try {
                    $dispatcher->dispatchNow(new $step($tenant));
                } catch (Throwable $e) {
                    throw new RuntimeException("Provisioning step {$step} failed: {$e->getMessage()}", previous: $e);
                }

                $tenant->refresh();
            }

            if (! $this->isComplete($tenant)) {
                throw new RuntimeException('The default pipeline finished, but the tenant database or migrations are still incomplete.');
            }

            // `CreateDatabase` and the `--pretend` migration check both emit lifecycle events that
            // can open the host's provisioning run. Close that run only after the complete pipeline
            // has been verified, matching DemoTenantSeeder's terminal marker.
            $tenant->refresh();
            if ($tenant->provisioning_status !== 'active') {
                $tenant->markActive();
            }

            $this->components->info("Provisioned the sole space tenant [{$tenant->getTenantKey()}].");

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }
    }

    /** @return Collection<int, Tenant> */
    private function eligibleTenants(): Collection
    {
        $query = Tenant::query();

        if (method_exists(Tenant::class, 'systemRole')) {
            $role = Tenant::systemRole();
            $query->where(fn ($query) => $query->whereNull('data->role')->orWhere('data->role', '!=', $role));
        }

        return $query->orderBy((new Tenant)->getKeyName())->limit(2)->get();
    }

    /** @return list<class-string> */
    private function pipeline(): array
    {
        $registry = app(TenantProvisioningStepRegistry::class);
        $name = (string) config('beam.tenancy.provisioning.pipeline', 'default');

        if (! in_array($name, $registry->names(), true)) {
            throw new RuntimeException("No tenant provisioning pipeline is registered as [{$name}].");
        }

        $steps = $registry->stepsFor($name);

        if ($steps === []) {
            throw new RuntimeException("The tenant provisioning pipeline [{$name}] is empty.");
        }

        return $steps;
    }

    private function createTenant(): Tenant
    {
        $slug = 'space-'.bin2hex(random_bytes(8));

        return Tenant::withoutEvents(fn () => Tenant::create([
            'id' => $slug,
            'name' => 'Space tenant',
            'slug' => $slug,
        ]));
    }

    private function isComplete(Tenant $tenant): bool
    {
        $manager = $this->databaseManager($tenant);

        if (! $manager->databaseExists($this->databaseName($tenant))) {
            return false;
        }

        if (! array_key_exists('tenants:migrate', Artisan::all())) {
            throw new RuntimeException('Cannot verify the space tenant: tenants:migrate is not registered.');
        }

        $exit = Artisan::call('tenants:migrate', [
            '--tenants' => [(string) $tenant->getTenantKey()],
            '--pretend' => true,
        ]);
        $output = Artisan::output();

        if ($exit !== 0) {
            throw new RuntimeException(sprintf(
                'Cannot verify migrations for space tenant [%s]: tenants:migrate exited %d. %s',
                (string) $tenant->getTenantKey(),
                $exit,
                trim($output),
            ));
        }

        return str_contains(strtolower($output), 'nothing to migrate')
            || str_contains(strtolower($output), 'no migrations to run');
    }

    private function databaseName(Tenant $tenant): string
    {
        $name = $tenant->database()->getName();

        if (! is_string($name) || $name === '') {
            throw new RuntimeException('The space tenant has no configured database name.');
        }

        return $name;
    }

    private function databaseManager(Tenant $tenant): TenantDatabaseManager
    {
        if (! $tenant instanceof TenantWithDatabase) {
            throw new RuntimeException('The configured tenant model does not own a database.');
        }

        $connection = $tenant->getInternal('db_connection')
            ?? config('tenancy.database.template_tenant_connection')
            ?? config('tenancy.database.central_connection');

        if (! is_string($connection) || $connection === '') {
            throw new RuntimeException('No central or template tenant database connection is configured.');
        }

        $driver = config("database.connections.{$connection}.driver");
        $class = config("tenancy.database.managers.{$driver}");

        if (! is_string($class) || ! class_exists($class)) {
            throw new RuntimeException("No tenant database manager is configured for [{$driver}].");
        }

        $manager = app($class);
        $manager->setConnection($connection);

        return $manager;
    }
}
