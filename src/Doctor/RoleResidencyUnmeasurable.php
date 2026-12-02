<?php

namespace Splicewire\Beam\Tenancy\Doctor;

use RuntimeException;

/**
 * {@see RoleResidencyAudit} met a relation it cannot identify, so that part of the host is unmeasured.
 *
 * Its own class because the audit prints a failure by class only (a message can carry a tenant database name), and
 * this is the one failure whose message the audit writes itself and may print.
 *
 * @internal
 */
final class RoleResidencyUnmeasurable extends RuntimeException {}
