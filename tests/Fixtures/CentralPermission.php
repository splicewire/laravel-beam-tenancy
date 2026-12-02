<?php

namespace Splicewire\Beam\Tenancy\Tests\Fixtures;

use Spatie\Permission\Models\Permission;

/** Fixture (api-surface-coherence 152): a host Permission pinned to a `central` connection, the shape tower's has. */
class CentralPermission extends Permission
{
    protected $connection = 'central';
}
