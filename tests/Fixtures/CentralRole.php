<?php

namespace Splicewire\Beam\Tenancy\Tests\Fixtures;

use Spatie\Permission\Models\Role;

/** Fixture (api-surface-coherence 152): a host Role pinned to a `central` connection, the shape tower's Role has. */
class CentralRole extends Role
{
    protected $connection = 'central';
}
