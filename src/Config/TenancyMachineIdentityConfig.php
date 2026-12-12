<?php

namespace Splicewire\Beam\Tenancy\Config;

use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\MapValues;
use Schemastud\DataSchemas\Attributes\Title;
use Spatie\LaravelData\Data;
use Splicewire\Beam\Config\Attributes\ConfigKey;

/**
 * `beam.tenancy /machine_identity` (generated with {@see TenancySection}).
 */
class TenancyMachineIdentityConfig extends Data
{
    public function __construct(
        /** @var array<string, \Splicewire\Beam\Tenancy\MachineIdentity\MachineIdentityKind> Host-provided entries; this Host-capped key is not operator-overridable. */
        #[Title('Kinds'), Description('Host-provided machine-identity kinds merged into `MachineIdentityKindRegistry` at boot.'), ConfigKey, MapValues(\Splicewire\Beam\Tenancy\MachineIdentity\MachineIdentityKind::class)]
        public array $kinds,
    ) {
    }
}
