<?php

namespace Splicewire\Beam\Tenancy\Concerns;

use Splicewire\Beam\Accounts\BeamAccountsServiceProvider;
use Splicewire\Beam\Accounts\Notify\RolesRecipientKind;
use Splicewire\Beam\Accounts\Notify\TeamsRecipientKind;
use Splicewire\Beam\Notifications\Contracts\AccountsDirectory;
use Splicewire\Beam\Tenancy\Seats\TenantSeatDirectory;

/**
 * One concern of {@see \Splicewire\Beam\Tenancy\BeamTenancyServiceProvider}: the `to_roles:` / `to_teams:`
 * recipient kinds at a host that declared beam's teams estate `'absent'` (beam-facade 160).
 *
 * Such a host carries no `beam_memberships` / `beam_teams`, so beam-accounts'
 * {@see \Splicewire\Beam\Accounts\Concerns\WiresNotifyRecipients} writes nothing there. This link writes
 * the other half on the same predicate, {@see BeamAccountsServiceProvider::estateDeclaredAbsent()}: it binds
 * {@see TenantSeatDirectory} and points the two leaf keys at beam-accounts' own kind classes. The two
 * wirings are disjoint by that predicate, so neither replaces the other and boot order does not matter.
 * `beam.accounts.teams.model` does not enter it.
 *
 * It follows `WiresNotifyRecipients`' rules:
 *
 *  - **Leaf keys, never `recipient-kinds` wholesale**, so the notify package's `to` and any host kind survive.
 *  - **In `boot`**, so `mergeConfigFrom()`'s shallow merge cannot erase the notify package's defaults.
 *  - **No probe for beam-notifications.** `::class` resolves without autoloading and a config value is an
 *    inert string, so a host without the notify package boots with two unread entries and one unread
 *    binding, and no class from that package is loaded. beam-notifications stays out of `require`; it is a
 *    `require-dev` only, for this package's own tests.
 *
 * And one of its own: a leaf key the host already set is left alone. A host with another team notion
 * overrides by setting the two keys itself.
 */
trait WiresTenantSeatRecipients
{
    protected function bootTenantSeatRecipients(): void
    {
        if (! BeamAccountsServiceProvider::estateDeclaredAbsent('migrations')) {
            return;
        }

        $this->app->bind(AccountsDirectory::class, TenantSeatDirectory::class);

        foreach (['to_roles' => RolesRecipientKind::class, 'to_teams' => TeamsRecipientKind::class] as $key => $kind) {
            if (config("beam.notifications.recipient-kinds.{$key}") === null) {
                config()->set("beam.notifications.recipient-kinds.{$key}", $kind);
            }
        }
    }
}
