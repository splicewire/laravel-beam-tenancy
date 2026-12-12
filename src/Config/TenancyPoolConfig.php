<?php

namespace Splicewire\Beam\Tenancy\Config;

use Splicewire\Beam\Config\Attributes\ConfigKey;
use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\Title;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Optional;

/** Configuration for one named pooled database server. */
class TenancyPoolConfig extends Data
{
    public function __construct(
        #[Title('Connection'), Description('Laravel database connection name for this pool.'), ConfigKey]
        public string $connection,
        #[Title('RLS user'), Description('Optional credentials for this pool; when omitted the global pooled RLS user is used.'), ConfigKey]
        public TenancyPoolRlsUserConfig|Optional $rls_user,
    ) {
    }
}
