<?php

namespace Splicewire\Beam\Tenancy\Config;

use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\MapValues;
use Schemastud\DataSchemas\Attributes\Title;
use Spatie\LaravelData\Data;
use Splicewire\Beam\Config\Attributes\ConfigKey;

/**
 * `beam.tenancy /config_overrides` (generated with {@see TenancySection}).
 */
class TenancyConfigOverridesConfig extends Data
{
    public function __construct(
        #[Title('Legacy data'), Description('Maps legacy tenant data paths to the registered section root and JSON pointer used during cutover.'), ConfigKey, MapValues(TenancyLegacyDataEntry::class)]
        public array $legacy_data,
    ) {
    }
}
