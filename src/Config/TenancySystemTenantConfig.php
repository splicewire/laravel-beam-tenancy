<?php

namespace Splicewire\Beam\Tenancy\Config;

use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\Title;
use Spatie\LaravelData\Data;
use Splicewire\Beam\Config\Attributes\ConfigKey;

/**
 * `beam.tenancy /system_tenant` (generated with {@see TenancySection}).
 */
class TenancySystemTenantConfig extends Data
{
    public function __construct(
        #[Title('Slug'), Description('Stable slug used for the system tenant.'), ConfigKey(env: 'SPLICEWIRE_SYSTEM_TENANT_SLUG')]
        public string $slug,
        #[Title('Name'), Description('Display name assigned to the system tenant.'), ConfigKey]
        public string $name,
        #[Title('Role'), Description('Tenant role held by the system tenant.'), ConfigKey]
        public string $role,
    ) {
    }
}
