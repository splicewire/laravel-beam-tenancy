<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Notifications\Notifiable;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Splicewire\Beam\Notifications\Contracts\AccountsDirectory;
use Splicewire\Beam\Tenancy\BeamTenancyServiceProvider;
use Splicewire\Beam\Tenancy\Seats\TenantSeatDirectory;
use Splicewire\Beam\Tenancy\Tenant;
use Splicewire\Beam\Tenancy\Tests\Fixtures\User;
use Stancl\Tenancy\Tenancy;

/**
 * beam-facade 160, unmeasured 1: a `database`-channel send to a tenant-seat recipient, inside a schema tenant
 * under stancl's real DatabaseTenancyBootstrapper, and which connection the row lands on.
 *
 * The recipient is read by {@see TenantSeatDirectory} through `Tenant::members()`, and the Tenant model is
 * pinned central, so the user model it returns may carry the central connection into the channel's
 * `notifications()` relation while the default connection is the tenant's. The ruling asks for the landing
 * to be recorded, not assumed. This case asserts the row exists on exactly one side, writes which side to
 * STDERR as `bf160-database-channel-landed-on=<connection>`, and asserts it: if the answer is not the one the
 * ruling expects, that is a report and a new ticket, not a patch here.
 */
/**
 * The harness user, notifiable as every real host's user model is. The shared fixture carries no
 * Notifiable on purpose, so this case configures its own subclass as the central user model rather than
 * widening the fixture every other test reads.
 */
final class Bf160NotifiableUser extends User
{
    use Notifiable;

    /** `tenant_users.user_id`, as for the fixture: Eloquent would otherwise derive `bf160_notifiable_user_id` from this class name. */
    public function getForeignKey(): string
    {
        return 'user_id';
    }
}

final class Bf160DatabaseNote extends Notification
{
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, string> */
    public function toArray(object $notifiable): array
    {
        return ['ticket' => 'beam-facade 160'];
    }
}

/**
 * Create only, never drop: the harness empties `public` before each test, and the tenant schema is new. (A drop through
 * the tenant connection would also be wrong: its search_path is '<tenant>,public', so it falls through to central's table.)
 */
function bf160NotificationsTable(string $connection): void
{
    Schema::connection($connection)->create('notifications', function (Blueprint $table) {
        $table->uuid('id')->primary();
        $table->string('type');
        $table->string('notifiable_type');
        $table->string('notifiable_id');
        $table->text('data');
        $table->timestamp('read_at')->nullable();
        $table->timestamps();
    });
}

beforeEach(function () {
    app()->bind(Stancl\Tenancy\Contracts\Tenant::class, fn ($app) => $app[Tenancy::class]->tenant);
    config()->set('auth.providers.users.model', Bf160NotifiableUser::class);

    // The estate declaration is boot-time config; this harness boots present, so the link is re-run under 'absent'.
    config()->set('beam.accounts.publish_migrations', 'absent');
    (fn () => $this->bootTenantSeatRecipients())->call(app()->getProvider(BeamTenancyServiceProvider::class));
});

it('records which connection a database-channel row lands on when sent to a tenant seat inside a schema tenant', function () {
    bf160NotificationsTable('central');

    $tenant = Tenant::create(['id' => 'bf160', 'name' => 'Bf160', 'slug' => 'bf160']);
    $tenant->database()->makeCredentials();
    $tenant->database()->manager()->createDatabase($tenant);
    $tenant = Tenant::find('bf160');

    // Teardown is this fixture's own tenant only, through the tenancy manager that created it.
    try {
        $owner = Bf160NotifiableUser::create(['name' => 'Owner', 'email' => 'owner@bf160.test', 'password' => 'x']);
        $tenant->users()->attach($owner->getKey(), ['role' => 'owner', 'invited_at' => now(), 'accepted_at' => now()]);

        tenancy()->initialize($tenant);

        try {
            expect(DB::getDefaultConnection())->toBe('tenant');
            bf160NotificationsTable('tenant');

            $directory = app(AccountsDirectory::class);
            expect($directory)->toBeInstanceOf(TenantSeatDirectory::class);

            $recipients = $directory->membersOfRole('owner');
            expect($recipients)->toHaveCount(1)
                ->and($recipients[0]->email)->toBe('owner@bf160.test');

            $recipients[0]->notify(new Bf160DatabaseNote);

            $counts = [
                'central' => DB::connection('central')->table('notifications')->where('type', Bf160DatabaseNote::class)->count(),
                'tenant' => DB::connection('tenant')->table('notifications')->where('type', Bf160DatabaseNote::class)->count(),
            ];
        } finally {
            tenancy()->end();
        }
    } finally {
        $tenant->database()->manager()->deleteDatabase($tenant);
    }

    // The path ran: one row exists, on exactly one side.
    expect(array_sum($counts))->toBe(1);

    $landed = array_search(1, $counts, true);
    fwrite(STDERR, "\nbf160-database-channel-landed-on={$landed} (recipient connection: {$recipients[0]->getConnectionName()})\n");

    // The tenant model is pinned central and the seat's user model rides its relation, so the row is expected
    // central, beside the user it belongs to. A tenant landing fails here and is reported, not patched.
    expect($landed)->toBe('central');
});
