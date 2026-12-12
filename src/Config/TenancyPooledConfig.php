<?php

namespace Splicewire\Beam\Tenancy\Config;

use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\MapValues;
use Schemastud\DataSchemas\Attributes\Title;
use Spatie\LaravelData\Data;
use Splicewire\Beam\Config\Attributes\ConfigKey;

/**
 * `beam.tenancy /pooled` (generated with {@see TenancySection}).
 */
class TenancyPooledConfig extends Data
{
    public function __construct(
        #[Title('Schema prefix'), Description('Prefix for pool schema names. The pool name is appended, so the default pool uses the schema pool_default.'), ConfigKey(env: 'BEAM_TENANCY_POOL_PREFIX')]
        public string $schema_prefix,
        #[Title('Default pool'), Description('Pool selected for a new tenant when no other pool is requested.'), ConfigKey(env: 'BEAM_TENANCY_DEFAULT_POOL')]
        public string $default_pool,
        #[Title('Default for new tenants'), Description('Place new tenants in a pool when neither the tenant nor the storage resolver chooses. Off places them in their own schema.'), ConfigKey(env: 'BEAM_TENANCY_POOL_NEW_TENANTS')]
        public bool $default_for_new_tenants,
        #[Title('Storage resolver'), Description('Optional class that chooses storage for each new tenant, for example by plan. Leave empty to use the default for new tenants.'), ConfigKey]
        public ?string $storage_resolver,
        #[Title('RLS user'), Description('The Postgres login that pooled tenant connections use. It must not own the pool tables, so row-level security applies to it. Pooled tenants refuse to connect until it is set.'), ConfigKey]
        public TenancyPooledRlsUserConfig $rls_user,
        #[Title('Force RLS'), Description('Apply row-level security to the table owner as well. The owner then needs permission to bypass it to run migrations, which managed Postgres such as Cloud SQL cannot grant.'), ConfigKey(env: 'BEAM_TENANCY_FORCE_RLS')]
        public bool $force_rls,
        #[Title('Central access'), Description('Let the pooled login read and write the central schema, as schema tenants can.'), ConfigKey(env: 'BEAM_TENANCY_POOL_CENTRAL_ACCESS')]
        public bool $central_access,
        #[Title('Session setting'), Description('The Postgres setting that holds the current tenant for row-level security. The name must contain a dot.'), ConfigKey(env: 'BEAM_TENANCY_RLS_SETTING')]
        public string $session_setting,
        #[Title('Pools'), Description('Maps pool names to their database connection and optional pool-specific row-level security credentials.'), ConfigKey, MapValues(TenancyPoolConfig::class)]
        public array $pools,
        #[Title('Direct access roles'), Description('Whether `pools:direct-access` may issue or revoke one login role per pooled tenant. The role uses `ALTER ROLE ... SET` to bind the session setting, so direct Postgres clients see only that tenant’s rows. Off by default because this creates a credential surface.'), ConfigKey(env: 'BEAM_TENANCY_DIRECT_ACCESS_ROLES')]
        public bool $direct_access_roles,
    ) {
    }
}
