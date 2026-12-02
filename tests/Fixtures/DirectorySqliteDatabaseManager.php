<?php

namespace Splicewire\Beam\Tenancy\Tests\Fixtures;

use Stancl\Tenancy\Contracts\TenantDatabaseManager;
use Stancl\Tenancy\Contracts\TenantWithDatabase;

/**
 * Fixture (api-surface-coherence 152): stancl's SQLiteDatabaseManager, but rooted at a per-test temp directory
 * (`beam-tenancy-test.residency_dir`) instead of `database_path()`, which under testbench is inside vendor/. Each
 * tenant gets a real sqlite file, so entering it with stancl's DatabaseTenancyBootstrapper switches to a real,
 * separate tenant relation.
 */
class DirectorySqliteDatabaseManager implements TenantDatabaseManager
{
    public function createDatabase(TenantWithDatabase $tenant): bool
    {
        return touch($this->path($tenant->database()->getName()));
    }

    public function deleteDatabase(TenantWithDatabase $tenant): bool
    {
        $path = $this->path($tenant->database()->getName());

        return ! file_exists($path) || unlink($path);
    }

    public function databaseExists(string $name): bool
    {
        return file_exists($this->path($name));
    }

    public function makeConnectionConfig(array $baseConfig, string $databaseName): array
    {
        $baseConfig['database'] = $this->path($databaseName);

        return $baseConfig;
    }

    public function setConnection(string $connection): void
    {
        //
    }

    public function path(string $name): string
    {
        return rtrim((string) config('beam-tenancy-test.residency_dir'), '/').'/'.$name.'.sqlite';
    }
}
