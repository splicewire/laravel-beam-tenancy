<?php

namespace Splicewire\Beam\Tenancy\Synthetic;

use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\Title;
use Splicewire\Beam\Config\Attributes\ConfigKey;
use Splicewire\Beam\Config\Attributes\ConfigRoot;
use Splicewire\Beam\Config\ConfigSection;
use Splicewire\Beam\Enums\ConfigEffect;
use Splicewire\Beam\Enums\ConfigTier;

/**
 * The synthetic-reporting toggle as a declared Config Section (config-sections ticket 09; PRD story 41): an
 * OPERATOR-tier LIVE key, so the operator flips it through `beam-config` (the Config area, the op, or the command) and
 * the next read sees it, with no redeploy. It replaces the cache-over-config override.
 */
#[ConfigRoot(root: 'beam.tenancy.synthetic', title: 'Synthetic tenants in reporting', description: 'Whether financial-truth reads leave Synthetic Tenants out.')]
class SyntheticReportingSection extends ConfigSection
{
    public function __construct(
        #[Title('Exclude synthetic tenants from reporting'), Description('While on, Tenant::reportable() leaves Synthetic Tenants out of financial-truth reads. Off, the default, includes them everywhere.'), ConfigKey(ceiling: ConfigTier::Operator, effect: ConfigEffect::Live, env: 'SYNTHETIC_EXCLUDE_FROM_REPORTING')]
        public bool $exclude_from_reporting,

        #[Title('Legacy override cache store'), Description('The cache store the retired synthetic-reporting override was kept in. Unset uses the default store. A value left there is honoured, read-only, while no operator override exists, and the next publish of this section clears it.')]
        public ?string $cache_store,
    ) {}
}
