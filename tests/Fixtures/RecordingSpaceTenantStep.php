<?php

namespace Splicewire\Beam\Tenancy\Tests\Fixtures;

use Splicewire\Beam\Tenancy\Tenant;

class RecordingSpaceTenantStep
{
    /** @var list<string> */
    public static array $ran = [];

    public function __construct(public Tenant $tenant) {}

    public function handle(): void
    {
        self::$ran[] = (string) $this->tenant->getTenantKey();
        RecordingTenantMigrationStatus::$pending = false;
    }
}
