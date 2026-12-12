<?php

namespace Splicewire\Beam\Tenancy\Config;

use Schemastud\DataSchemas\Attributes\ArrayItems;
use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\Title;
use Spatie\LaravelData\Data;
use Splicewire\Beam\Config\Attributes\ConfigKey;

/**
 * `beam.tenancy /isolated_database` (generated with {@see TenancySection}).
 */
class TenancyIsolatedDatabaseConfig extends Data
{
    public function __construct(
        #[Title('Cloud binary'), Description('Executable name or absolute path of the Laravel Cloud CLI used to provision a managed database cluster.'), ConfigKey(env: 'LARAVEL_CLOUD_CLI_BIN')]
        public string $cloud_binary,
        #[Title('pg_dump binary'), Description('Path to pg_dump, used to copy data when a tenant is migrated to its own database.'), ConfigKey(env: 'PG_DUMP_BIN')]
        public string $pg_dump_bin,
        #[Title('psql binary'), Description('Executable name or absolute path of `psql`, used by live migration’s data-copy step.'), ConfigKey(env: 'PSQL_BIN')]
        public string $psql_bin,
        #[Title('API token'), Description('Credential used to authenticate the Laravel Cloud CLI; secret and redacted from read surfaces.'), ConfigKey(secret: true, env: 'LARAVEL_CLOUD_API_TOKEN')]
        public ?string $api_token,
        #[Title('Region'), Description('Laravel Cloud region where the managed database cluster is created.'), ConfigKey(env: 'LARAVEL_CLOUD_DB_REGION')]
        public string $region,
        #[Title('Cluster type'), Description('Laravel Cloud managed database cluster type.'), ConfigKey(env: 'LARAVEL_CLOUD_DB_TYPE')]
        public string $cluster_type,
        #[Title('Extensions'), Description('Postgres extensions installed in each new isolated database.'), ConfigKey, ArrayItems('string')]
        public array $extensions,
        #[Title('CLI home'), Description('A home directory reserved for the Laravel Cloud command-line tool, so it never reads or changes a real user\'s credentials.'), ConfigKey]
        public string $cli_home,
    ) {
    }
}
