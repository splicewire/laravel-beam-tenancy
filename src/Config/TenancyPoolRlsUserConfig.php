<?php

namespace Splicewire\Beam\Tenancy\Config;

use Splicewire\Beam\Config\Attributes\ConfigKey;
use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\Title;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Optional;

/** Optional pool-specific non-owner PostgreSQL role credentials. */
class TenancyPoolRlsUserConfig extends Data
{
    public function __construct(
        #[Title('Username'), Description('Pool-specific role name; absent or empty uses the global pooled role.'), ConfigKey]
        public string|null|Optional $username,
        #[Title('Password'), Description('Password for the pool-specific role.'), ConfigKey(secret: true)]
        public string|null|Optional $password,
    ) {
    }
}
