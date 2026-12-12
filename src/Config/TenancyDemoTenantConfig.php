<?php

namespace Splicewire\Beam\Tenancy\Config;

use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\Title;
use Spatie\LaravelData\Data;
use Splicewire\Beam\Config\Attributes\ConfigKey;

/**
 * `beam.tenancy /demo/tenant` (generated with {@see TenancySection}).
 */
class TenancyDemoTenantConfig extends Data
{
    public function __construct(
        #[Title('Slug'), Description('The demo tenant\'s identifier. Lowercase letters, digits and underscores only, because it becomes part of the database schema name.'), ConfigKey(env: 'BEAM_TENANCY_DEMO_TENANT_SLUG')]
        public string $slug,
        #[Title('Name'), Description('Display name assigned to the seeded tenant.'), ConfigKey]
        public string $name,
        #[Title('Provision'), Description('Create and migrate the demo tenant\'s storage when seeding. Turn off only if something else provisions demo tenants.'), ConfigKey(env: 'BEAM_TENANCY_DEMO_TENANT_PROVISION')]
        public bool|string $provision,
    ) {
    }
}
