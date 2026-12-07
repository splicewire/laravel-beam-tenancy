<?php

namespace Splicewire\Beam\Tenancy\Tests\Fixtures;

use Stancl\Tenancy\Contracts\TenantDatabaseManager;
use Stancl\Tenancy\Contracts\TenantWithDatabase;

class RecordingSpaceTenantDatabaseManager implements TenantDatabaseManager
{
    public static bool $exists = false;

    public static int $createCalls = 0;

    public static function reset(): void
    {
        self::$exists = false;
        self::$createCalls = 0;
    }

    public function createDatabase(TenantWithDatabase $tenant): bool
    {
        self::$createCalls++;
        self::$exists = true;

        return true;
    }

    public function deleteDatabase(TenantWithDatabase $tenant): bool
    {
        self::$exists = false;

        return true;
    }

    public function databaseExists(string $name): bool
    {
        return self::$exists;
    }

    public function makeConnectionConfig(array $baseConfig, string $databaseName): array
    {
        return [...$baseConfig, 'database' => $databaseName];
    }

    public function setConnection(string $connection): void {}
}
