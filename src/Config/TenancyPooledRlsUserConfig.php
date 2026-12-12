<?php

namespace Splicewire\Beam\Tenancy\Config;

use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\Title;
use Spatie\LaravelData\Data;
use Splicewire\Beam\Config\Attributes\ConfigKey;

/**
 * `beam.tenancy /pooled/rls_user` (generated with {@see TenancySection}).
 */
class TenancyPooledRlsUserConfig extends Data
{
    public function __construct(
        #[Title('Username'), Description('Name of the non-owner PostgreSQL role pooled tenant connections authenticate as.'), ConfigKey(env: 'BEAM_TENANCY_RLS_USERNAME')]
        public ?string $username,
        #[Title('Password'), Description('Password for the non-owner PostgreSQL role.'), ConfigKey(secret: true, env: 'BEAM_TENANCY_RLS_PASSWORD')]
        public ?string $password,
    ) {
    }
}
