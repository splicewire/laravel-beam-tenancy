<?php

namespace Splicewire\Beam\Tenancy\Tests\Fixtures;

use RuntimeException;
use Splicewire\Beam\Tenancy\Tenant;

class FailingSpaceTenantStep
{
    public function __construct(public Tenant $tenant) {}

    public function handle(): void
    {
        throw new RuntimeException('fixture step failure');
    }
}
