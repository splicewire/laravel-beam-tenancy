<?php

namespace Splicewire\Beam\Tenancy\Tests;

use Splicewire\Beam\Accounts\Models\Team;
use Splicewire\Beam\Accounts\Notify\RolesRecipientKind;
use Splicewire\Beam\Accounts\Notify\TeamsRecipientKind;
use Splicewire\Beam\Notifications\Contracts\AccountsDirectory;
use Splicewire\Beam\Tenancy\BeamTenancyServiceProvider;
use Symfony\Component\Process\Process;

/**
 * beam-facade 160, the wiring: {@see \Splicewire\Beam\Tenancy\Concerns\WiresTenantSeatRecipients} binds the
 * tenant-seat directory and the two leaf keys only where the host declared beam's teams estate `'absent'`.
 *
 * This harness boots neither beam-accounts' provider nor beam-notifications', so every binding and key read
 * here was written by beam-tenancy alone. Nothing here resolves the binding: resolving it loads the
 * port's interface, and the point of the first case is that booting does not. The directory's answers
 * are measured in {@see TenantSeatDirectoryTest}.
 */
class TenantSeatRecipientsWiringTest extends TestCase
{
    /** @var array<string, mixed> */
    protected array $bootConfig = ['beam.accounts.publish_migrations' => 'absent'];

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        foreach ($this->bootConfig as $key => $value) {
            $app['config']->set($key, $value);
        }
    }

    /** @param  array<string, mixed>  $bootConfig */
    protected function bootWith(array $bootConfig): void
    {
        $this->bootConfig = $bootConfig;
        $this->refreshApplication();
    }

    /** The concrete a binding was registered with, read off the container without resolving it. */
    protected function boundConcrete(string $abstract): ?string
    {
        $concrete = app()->getBindings()[$abstract]['concrete'] ?? null;

        if ($concrete === null) {
            return null;
        }

        return (new \ReflectionFunction($concrete))->getStaticVariables()['concrete'] ?? null;
    }

    /**
     * In a fresh PHP process, so a class another test loaded cannot hide or fake the result: the probe boots this
     * case's own application and reports back. (PHPUnit's #[RunInSeparateProcess] is not usable here: under Pest its
     * child starts without PHPUnit's autoloader.) Nothing from beam-notifications is loaded at boot, so whether the
     * package is installed cannot change it: this is the "notifications not installed" case without uninstalling a
     * dev dependency mid-suite.
     */
    public function test_an_absent_estate_boots_with_inert_leaf_keys_and_loads_nothing_from_notifications(): void
    {
        $process = new Process([PHP_BINARY, __DIR__.'/Fixtures/tenant-seat-wiring-boot-probe.php', dirname(__DIR__)]);
        $process->mustRun();

        preg_match('/^BF160-PROBE (.+)$/m', $process->getOutput(), $line);
        $this->assertNotEmpty($line, 'the probe printed no result: '.$process->getOutput().$process->getErrorOutput());
        $probe = json_decode($line[1], true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame('Splicewire\Beam\Tenancy\Seats\TenantSeatDirectory', $probe['concrete']);
        $this->assertSame(RolesRecipientKind::class, $probe['to_roles']);
        $this->assertSame(TeamsRecipientKind::class, $probe['to_teams']);
        $this->assertSame([], $probe['loaded'], 'booting loaded a class the wiring names only as a string');
    }

    public function test_a_present_estate_wires_nothing_from_tenancy(): void
    {
        $this->bootWith(['beam.accounts.publish_migrations' => false]);

        $this->assertFalse(app()->bound(AccountsDirectory::class));
        $this->assertNull(config('beam.notifications.recipient-kinds.to_roles'));
        $this->assertNull(config('beam.notifications.recipient-kinds.to_teams'));
    }

    public function test_a_leaf_key_the_host_set_is_left_alone(): void
    {
        $this->bootWith([
            'beam.accounts.publish_migrations' => 'absent',
            'beam.notifications.recipient-kinds.to_roles' => 'App\Notify\HostRoles',
        ]);

        $this->assertSame('App\Notify\HostRoles', config('beam.notifications.recipient-kinds.to_roles'));
        $this->assertSame(TeamsRecipientKind::class, config('beam.notifications.recipient-kinds.to_teams'));
    }

    public function test_teams_model_set_to_team_does_not_reopen_an_absent_estate(): void
    {
        $this->bootWith(['beam.accounts.publish_migrations' => 'absent', 'beam.accounts.teams.model' => Team::class]);

        $this->assertSame(Team::class, config('beam.accounts.teams.model'));
        $this->assertSame('Splicewire\Beam\Tenancy\Seats\TenantSeatDirectory', $this->boundConcrete(AccountsDirectory::class));
    }

    public function test_teams_model_false_does_not_close_a_present_estate(): void
    {
        $this->bootWith(['beam.accounts.publish_migrations' => false, 'beam.accounts.teams.model' => false]);

        $this->assertFalse(app()->bound(AccountsDirectory::class));
    }

    public function test_the_link_ran_at_boot_rather_than_the_keys_arriving_from_elsewhere(): void
    {
        config()->set('beam.notifications.recipient-kinds', []);
        app()->offsetUnset(AccountsDirectory::class);

        (fn () => $this->bootTenantSeatRecipients())->call(app()->getProvider(BeamTenancyServiceProvider::class));

        $this->assertSame(RolesRecipientKind::class, config('beam.notifications.recipient-kinds.to_roles'));
        $this->assertTrue(app()->bound(AccountsDirectory::class));
    }
}
