<?php

namespace Splicewire\Beam\Tenancy\Config;

use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\Title;
use Spatie\LaravelData\Data;

/** One named CIDR range allowed to connect to the Cloud SQL instance. */
class TenancyAuthorizedNetworkConfig extends Data
{
    public function __construct(
        #[Title('Name'), Description('Operator-facing name for this authorized network.')]
        public string $name,
        #[Title('CIDR'), Description('IPv4 or IPv6 address range in CIDR notation.')]
        public string $cidr,
    ) {
    }
}
