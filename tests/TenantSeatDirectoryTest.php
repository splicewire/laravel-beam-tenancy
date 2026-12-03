<?php

namespace Splicewire\Beam\Tenancy\Tests;

use Splicewire\Beam\Notifications\BeamNotificationsServiceProvider;
use Splicewire\Beam\Notifications\Contracts\AccountsDirectory;
use Splicewire\Beam\Notifications\Recipients\DefaultRecipientResolver;
use Splicewire\Beam\Notifications\Recipients\NoRecipientsForKind;
use Splicewire\Beam\Notifications\Recipients\Recipient;
use Splicewire\Beam\Tenancy\Seats\TenantSeatDirectory;
use Splicewire\Beam\Tenancy\Tenant;
use Splicewire\Beam\Tenancy\Tests\Fixtures\User;
use Stancl\Tenancy\Contracts\Tenant as TenantContract;
use Stancl\Tenancy\Tenancy;

/**
 * beam-facade 160, the answers: at a host that declared beam's teams estate `'absent'`, `to_roles:` and
 * `to_teams:` resolve through {@see TenantSeatDirectory} over the initialised tenant's seats, and through
 * nothing else. Each case drives the real resolver from beam-notifications, so a green result means a
 * recipient came back (or the named fault was thrown), not that nothing ran.
 *
 * Fixture: tenants `acme` and `globex`. acme has two owners (one invited and not yet accepted), one member
 * and one removed owner; globex has one owner. Q8 keeps `Tenant::members()` as the predicate, so the
 * invited-not-accepted owner is a recipient; the count of such seats is asserted so it is recorded.
 */
class TenantSeatDirectoryTest extends TestCase
{
    protected Tenant $acme;

    protected Tenant $globex;

    protected function getPackageProviders($app): array
    {
        return [...parent::getPackageProviders($app), BeamNotificationsServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('beam.accounts.publish_migrations', 'absent');
        $app['config']->set('auth.providers.users.model', User::class);
    }

    protected function setUp(): void
    {
        parent::setUp();

        app()->singleton(Tenancy::class);
        app()->bind(TenantContract::class, fn ($app) => $app[Tenancy::class]->tenant);

        $this->acme = Tenant::create(['id' => 'acme', 'name' => 'Acme', 'slug' => 'acme']);
        $this->globex = Tenant::create(['id' => 'globex', 'name' => 'Globex', 'slug' => 'globex']);

        $this->seat($this->acme, 'owner@acme.test', 'owner');
        $this->seat($this->acme, 'invited-owner@acme.test', 'owner', accepted: false);
        $this->seat($this->acme, 'member@acme.test', 'member');
        $this->seat($this->acme, 'removed-owner@acme.test', 'owner', removed: true);
        $this->seat($this->globex, 'owner@globex.test', 'owner');
    }

    protected function tearDown(): void
    {
        if (app()->bound(Tenancy::class) && tenancy()->initialized) {
            tenancy()->end();
        }

        parent::tearDown();
    }

    protected function seat(Tenant $tenant, string $email, string $role, bool $accepted = true, bool $removed = false): User
    {
        $user = User::create(['name' => $email, 'email' => $email, 'password' => 'x']);

        $tenant->users()->attach($user->getKey(), [
            'role' => $role,
            'invited_at' => now(),
            'accepted_at' => $accepted ? now() : null,
            'removed_at' => $removed ? now() : null,
        ]);

        return $user;
    }

    /**
     * @param  list<Recipient>  $recipients
     * @return list<string>
     */
    protected function emails(array $recipients): array
    {
        return collect($recipients)->map(fn (Recipient $r): string => $r->notifiable->email)->sort()->values()->all();
    }

    public function test_the_tenant_seat_directory_is_the_one_bound(): void
    {
        $this->assertInstanceOf(TenantSeatDirectory::class, app(AccountsDirectory::class));
    }

    public function test_to_roles_reaches_the_current_tenants_owners_only_and_never_a_removed_seat(): void
    {
        tenancy()->initialize($this->acme);

        $recipients = app(DefaultRecipientResolver::class)->resolve(['to_roles' => ['owner']], []);

        $this->assertSame(['invited-owner@acme.test', 'owner@acme.test'], $this->emails($recipients));

        // Q8, recorded: one of the two reached owners has not accepted; the shared predicate keeps them.
        $this->assertSame(1, $this->acme->users()->wherePivotNull('accepted_at')->wherePivotNull('removed_at')->count());
    }

    public function test_to_teams_with_the_current_tenants_slug_reaches_its_members(): void
    {
        tenancy()->initialize($this->acme);

        $recipients = app(DefaultRecipientResolver::class)->resolve(['to_teams' => ['acme']], []);

        $this->assertSame(['invited-owner@acme.test', 'member@acme.test', 'owner@acme.test'], $this->emails($recipients));
    }

    public function test_to_teams_with_another_tenants_slug_is_nobody(): void
    {
        tenancy()->initialize($this->acme);

        $this->expectException(NoRecipientsForKind::class);

        app(DefaultRecipientResolver::class)->resolve(['to_teams' => ['globex']], []);
    }

    public function test_the_other_tenant_resolves_its_own_owner(): void
    {
        tenancy()->initialize($this->globex);

        $recipients = app(DefaultRecipientResolver::class)->resolve(['to_roles' => ['owner']], []);

        $this->assertSame(['owner@globex.test'], $this->emails($recipients));
    }

    /** @return array<string, array{array<string, list<string>>}> */
    public static function centralSelectors(): array
    {
        return [
            'to_roles owner' => [['to_roles' => ['owner']]],
            'to_teams acme' => [['to_teams' => ['acme']]],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('centralSelectors')]
    public function test_any_selector_in_central_context_is_nobody(array $notify): void
    {
        $this->assertFalse(tenancy()->initialized);

        $this->expectException(NoRecipientsForKind::class);

        app(DefaultRecipientResolver::class)->resolve($notify, []);
    }
}
