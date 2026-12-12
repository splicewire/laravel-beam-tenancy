<?php

namespace Splicewire\Beam\Tenancy\Config;

use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\Title;
use Spatie\LaravelData\Data;
use Splicewire\Beam\Config\Attributes\ConfigKey;

/**
 * `beam.tenancy /demo` (generated with {@see TenancySection}).
 */
class TenancyDemoConfig extends Data
{
    public function __construct(
        #[Title('Seed tenant'), Description('When false, disables demo-tenant seeding; true and null leave the decision to the active seeding scenario.'), ConfigKey(env: 'BEAM_TENANCY_SEED_DEMO_TENANT')]
        public bool|string|null $seed_tenant,
        #[Title('Tenant'), Description('Identity and provisioning settings for the dedicated demo tenant.'), ConfigKey]
        public TenancyDemoTenantConfig $tenant,
    ) {
    }
}
