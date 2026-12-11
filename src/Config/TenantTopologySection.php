<?php

namespace Splicewire\Beam\Tenancy\Config;

use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\Title;
use Splicewire\Beam\Config\Attributes\ConfigKey;
use Splicewire\Beam\Config\Attributes\ConfigRoot;
use Splicewire\Beam\Config\ConfigSection;

/** Deploy-only addressing selection; no tenant/runtime override can change the topology. */
#[ConfigRoot(root: 'beam.tenancy', title: 'Workspace addresses', description: 'How a web address names its workspace.')]
class TenantTopologySection extends ConfigSection
{
    public function __construct(
        #[Title('Workspace addressing'), Description('How a request names its workspace: host (each workspace has its own subdomain; the default), path (/w/{workspace} in the address, for sites without wildcard DNS) or sole (this installation has exactly one workspace).'), ConfigKey(env: 'BEAM_TENANCY_TOPOLOGY')]
        public string $topology,
    ) {
    }
}
