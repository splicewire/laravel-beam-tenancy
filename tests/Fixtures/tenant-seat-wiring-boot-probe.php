<?php

/*
 * beam-facade 160: boots TenantSeatRecipientsWiringTest's own application (estate 'absent') in a fresh PHP process and
 * prints, as one JSON line, what the wiring left behind and which classes booting loaded. Run by that test through
 * Symfony Process, so no class another test loaded can hide or fake the answer.
 *
 * argv[1]: the package root (its vendor/autoload.php is the one loaded).
 */

require $argv[1].'/vendor/autoload.php';

$app = (new Splicewire\Beam\Tenancy\Tests\TenantSeatRecipientsWiringTest('probe'))->createApplication();

$abstract = 'Splicewire\Beam\Notifications\Contracts\AccountsDirectory';
$closure = $app->getBindings()[$abstract]['concrete'] ?? null;
$concrete = $closure === null ? null : ((new ReflectionFunction($closure))->getStaticVariables()['concrete'] ?? null);

$named = [
    'Splicewire\Beam\Accounts\Notify\RolesRecipientKind',
    'Splicewire\Beam\Accounts\Notify\TeamsRecipientKind',
    'Splicewire\Beam\Tenancy\Seats\TenantSeatDirectory',
];
$loaded = array_values(array_filter(
    [...get_declared_classes(), ...get_declared_interfaces()],
    fn (string $name): bool => str_starts_with($name, 'Splicewire\\Beam\\Notifications\\') || in_array($name, $named, true),
));

echo 'BF160-PROBE '.json_encode([
    'concrete' => $concrete,
    'to_roles' => $app['config']->get('beam.notifications.recipient-kinds.to_roles'),
    'to_teams' => $app['config']->get('beam.notifications.recipient-kinds.to_teams'),
    'loaded' => $loaded,
]).PHP_EOL;
