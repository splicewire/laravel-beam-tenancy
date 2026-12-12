<?php

namespace Splicewire\Beam\Tenancy\Config;

use Schemastud\DataSchemas\Attributes\ArrayItems;
use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\Title;
use Spatie\LaravelData\Data;
use Splicewire\Beam\Config\Attributes\ConfigKey;

/**
 * `beam.tenancy /seat_role_permissions` (generated with {@see TenancySection}).
 */
class TenancySeatRolePermissionsConfig extends Data
{
    public function __construct(
        #[Title('Admin'), Description('Permission names granted by default to the tenant Admin role.'), ConfigKey, ArrayItems('string')]
        public array $Admin,
    ) {
    }
}
