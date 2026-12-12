<?php

namespace Splicewire\Beam\Tenancy\Config;

use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\Title;
use Spatie\LaravelData\Data;
use Splicewire\Beam\Config\Attributes\ConfigKey;

/**
 * `beam.tenancy /seat_roles` (generated with {@see TenancySection}).
 */
class TenancySeatRolesConfig extends Data
{
    public function __construct(
        #[Title('Owner'), Description('Tenant role assigned to workspace owners.'), ConfigKey]
        public string $owner,
        #[Title('Admin'), Description('Tenant role assigned to workspace administrators.'), ConfigKey]
        public string $admin,
        #[Title('Member'), Description('Tenant role assigned to workspace members.'), ConfigKey]
        public string $member,
    ) {
    }
}
