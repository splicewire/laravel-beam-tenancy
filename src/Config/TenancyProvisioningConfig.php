<?php

namespace Splicewire\Beam\Tenancy\Config;

use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\Title;
use Spatie\LaravelData\Data;
use Splicewire\Beam\Config\Attributes\ConfigKey;

/**
 * `beam.tenancy /provisioning` (generated with {@see TenancySection}).
 */
class TenancyProvisioningConfig extends Data
{
    public function __construct(
        #[Title('Pipeline'), Description('Registered tenant-provisioning pipeline resolved when the tenant is created.'), ConfigKey(env: 'BEAM_TENANCY_PROVISIONING_PIPELINE')]
        public string $pipeline,
    ) {
    }
}
