<?php

namespace Splicewire\Beam\Tenancy\Doctor;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Rushing\Doctor\DoctorAudit;
use Rushing\Doctor\DoctorStatus;
use Rushing\Doctor\Finding;
use Splicewire\Beam\Tenancy\Support\TenancyConnections;
use Throwable;

/**
 * Reports role and permission ASSIGNMENTS stored where the bound Spatie model never reads them.
 *
 * splicewire-app ADR-0226 (Spatie role and permission storage is central, scoped by `team_id`) owes this guard. The
 * failure it exists to catch is `splicewire/tower` f670bd6: Role and Permission were pinned to the `central`
 * connection with no data migration, so assignments already written into tenant schemas stayed there, and the
 * live gate read an empty central set for those tenants. Nothing reported it, because each table on its own was
 * well-formed. Only a reader that asks "where does the bound model read, and where do the rows sit?" sees it, and
 * only a reader of the live data survives a `migrate:fresh`.
 *
 * ## What it measures
 * Two pivots, each against its bound model: `model_has_roles` against `config('permission.models.role')`, and
 * `model_has_permissions` against `config('permission.models.permission')`.
 *
 * `role_has_permissions` is not read. Spatie reads it from both sides (`Permission::roles()` on the role model's
 * connection, `Role::permissions()` on the permission model's), so it sits where the two pivots' models read only
 * while both models share a connection. A host that pins Role and Permission to different connections leaves part
 * of it unmeasured here.
 *
 * For each context (the central context, then each tenant entered in turn), it resolves two physical relations
 * per pivot: the one the bound model reads (its pinned connection, else the context's default), and the one the
 * context stores into (centrally {@see TenancyConnections::central()}, else the default; in a tenant, the tenant's
 * default). Both are resolved inside the context, because an unpinned model resolves differently in a tenant than
 * centrally. A stored relation that NO context's bound model reads, and that holds rows whose role or permission
 * is on a guard `auth.guards` authenticates, is reported.
 *
 * ## Relation identity
 * "Physical relation" is the point, not the connection NAME: two names can reach one table, and one name reaches
 * a different table in each tenant. An identity names the server, the database and the relation:
 * - Postgres: `inet_server_addr()`/`inet_server_port()` (or the configured host, port and socket when the
 *   connection is a unix socket), `current_database()`, and the `to_regclass()` oid.
 * - MySQL/MariaDB: `@@hostname`, `@@port`, the configured unix socket (two socket-backed servers on one host can
 *   report the same hostname and port), `database()` and the prefixed table.
 * - SQLite: the `realpath()` of the database file and the prefixed table; an in-memory database is its own PDO.
 * - Anything else: the driver, the configured host, port and socket, the database and the prefixed table.
 *
 * Existence is Laravel's `hasTable()`, and on Postgres that asks only `current_schema()`, the FIRST schema on the
 * `search_path` that exists. So in a tenant schema with no copy of a table, the table is "absent" in that context
 * even though an unqualified read would fall through to `public`. Nothing is lost: `public` is measured from the
 * central context, and an unpinned model's fall-through read lands on that same relation.
 *
 * Where an identity errs, it errs toward "different" (two spellings of one server can read as two servers), which
 * can cost a false Warn and never a false Pass. A read/write split connection has no single relation, so it is not
 * guessed at: it makes the measurement incomplete ({@see RoleResidencyUnmeasurable}).
 *
 * ## The guard filter
 * Only rows on a guard in `config('auth.guards')` count, as ADR-0226 words it. That does NOT exclude every other
 * package's vocabulary: lunarphp registers its `staff` guard into `auth.guards` (`register_guard`, on by default and
 * on at the flagship), so a staff-guard ASSIGNMENT in a tenant-schema copy of these tables is reported. That is
 * deliberate: an assignment on an authenticated guard that no bound model reads is exactly what this audit names.
 * A guard no host authenticates is skipped.
 *
 * ## Entering tenants has side effects
 * It writes no rows: every query is a `select`, `hasTable` or `count`. But each tenant is entered with stancl's
 * `initialize()` and left with `end()`, and those run every bootstrapper the host configures. On the flagship that
 * means the Spatie permission cache is forgotten for every tenant (laravel-beam-tenancy's
 * `PermissionsTenancyBootstrapper` flushes on bootstrap and on revert), the config ladder and capability overlay
 * re-sync, and an isolated, customer-supplied or Cloud SQL tenant gets a live connection. The package offers no
 * way to read a tenant's relations without that: a tenant connection built by hand would skip the pooled session
 * marker and any host bootstrapper a bound model depends on, and would measure a context the gate never runs in.
 * It sets no timeout of its own, because the connect timeout is the host's per-connection config (`options`,
 * `connect_timeout`), not something an audit can impose on a connection it does not build. Run it at an operator's
 * moment, not on a request path.
 *
 * ## ⚠️ ADVISORY. This audit must never throw, and must never Fail.
 * Whether a host pins its permission models centrally is a HOST fact (ADR-0226 Decision 7: topology B hosts bind
 * unpinned models), and stray rows are somebody's live data awaiting a data migration. So the worst it emits is
 * a Warn, and it is registered advisory.
 *
 * ## ⚠️ It never passes blind.
 * A Pass means every context was read. When nothing could be read it is inconclusive; when part could not (the
 * central context, the tenant list, a tenant that could not be entered or read, a sweep stopped because a tenant
 * would not end, or a tenancy state after the sweep that differs from the one at entry) it is a Warn that says the
 * measurement was incomplete, flagged inconclusive, whatever it found in the part it did read.
 *
 * ## ⚠️ It never prints a tenant key or an exception message.
 * A failure is reported by its exception class (through {@see TenantHostAudit::printable()}), never by its message:
 * stancl's `TenantDatabaseDoesNotExistException` message is the tenant database name, `tenant_<key>`. Stray tenant
 * relations are reported as a count of distinct tenant relations. Only {@see RoleResidencyUnmeasurable}, whose messages this
 * class writes, is printed by message.
 */
class RoleResidencyAudit implements DoctorAudit
{
    public const CHECK = 'tenancy.role-residency';

    /**
     * Stored relations found so far, keyed by relation identity.
     *
     * @var array<string, array{pivot: string, model: class-string, connection: string, tenant: bool, rows: int, guardKnown: bool}>
     */
    private array $stored = [];

    /** @var array<string, true> Relation identities some context's bound model reads. */
    private array $read = [];

    /** @var array<string, array<string, int>> What could not be measured: kind => reason => count. */
    private array $gaps = [];

    private int $entered = 0;

    private ?int $listed = null;

    /**
     * @return list<Finding>
     */
    public function run(): array
    {
        $this->stored = [];
        $this->read = [];
        $this->gaps = [];
        $this->entered = 0;
        $this->listed = null;

        try {
            return [$this->measure()];
        } catch (Throwable $e) {
            return [Finding::inconclusive(
                self::CHECK,
                'Could not read this host\'s permission assignments, so nothing was measured ('.self::reason($e).').',
            )];
        }
    }

    private function measure(): Finding
    {
        $pivots = $this->pivots();

        if ($pivots === []) {
            return Finding::inconclusive(
                self::CHECK,
                'No Spatie role or permission model is bound (`permission.models.*`), so there is nothing to measure.',
            );
        }

        $guards = array_values(array_map('strval', array_keys((array) config('auth.guards', []))));

        if ($guards === []) {
            return Finding::inconclusive(
                self::CHECK,
                'This host declares no `auth.guards`, so no assignment is on an authenticated guard.',
            );
        }

        $tenancy = function_exists('tenancy') ? tenancy() : null;
        $entry = $this->state($tenancy);

        $this->centrally($tenancy, function () use ($tenancy, $pivots, $guards): void {
            try {
                $this->observe(false, TenancyConnections::central() ?? DB::getDefaultConnection(), $pivots, $guards);
            } catch (Throwable $e) {
                $this->gap('the central context could not be read', $e);
            }

            if ($tenancy === null) {
                return;
            }

            try {
                $model = $tenancy->model();
                $tenants = $tenancy->query()->orderBy($model->getKeyName())->get();
                $this->listed = $tenants->count();
            } catch (Throwable $e) {
                $this->gap('the tenants could not be listed', $e);

                return;
            }

            foreach ($tenants as $tenant) {
                if (! $this->inTenant($tenancy, $tenant, $pivots, $guards)) {
                    $this->gaps['the sweep stopped: a tenant would not end, so no further tenant was entered'] ??= [];

                    break;
                }
            }
        });

        if ($this->state($tenancy) !== $entry) {
            $this->gaps['the tenancy state after the sweep did not match the state at entry'] ??= [];
        }

        $scope = $this->scope();
        $incomplete = $this->incomplete();

        if ($this->read === []) {
            return Finding::inconclusive(
                self::CHECK,
                'No bound model resolves an existing `model_has_roles` or `model_has_permissions` table, so there is '
                    .'nothing to measure'.($incomplete === '' ? '.' : ' in what could be read. '.$incomplete),
            );
        }

        $strays = array_filter(
            $this->stored,
            fn (array $stray, string $relation) => ! isset($this->read[$relation]) && $stray['rows'] > 0,
            ARRAY_FILTER_USE_BOTH,
        );

        if ($strays === []) {
            if ($incomplete !== '') {
                // Warn, flagged inconclusive: part of the host was not read, and the part that was is not the host.
                return new Finding(
                    DoctorStatus::Warn,
                    self::CHECK,
                    'No assignment was found outside where its bound model reads, but this is not a clean result. '
                        .$incomplete.' Measured over '.$scope.'.',
                    conclusive: false,
                );
            }

            // Name only the models that are bound: a host may bind one of the two.
            $kinds = implode(' and ', array_map(
                fn (array $pivot): string => $pivot['model'] === config('permission.models.role') ? 'role' : 'permission',
                $pivots,
            ));

            return Finding::pass(
                self::CHECK,
                'Every '.$kinds.' assignment on an authenticated guard ('.implode(', ', $guards).') sits '
                    .'where its bound model reads it. Measured over '.$scope.'.',
            );
        }

        // Warn, never Fail: see the class docblock. Conclusive only when every context was read.
        return new Finding(
            DoctorStatus::Warn,
            self::CHECK,
            implode(' ', $this->strayLines($strays)).' These are assignments the gate cannot see; a pin that moved '
                .'without a data migration leaves exactly this behind. Measured over '.$scope.'.'
                .($incomplete === '' ? '' : ' '.$incomplete),
            conclusive: $incomplete === '',
        );
    }

    /**
     * One line per pivot and context kind. Tenant relations are aggregated into a count of distinct tenant
     * relations, not of tenants: a schema per tenant is one relation each, tenants pooled into one relation count
     * once, and N identical sentences say less than one with N in it.
     *
     * @param  array<string, array{pivot: string, model: class-string, connection: string, tenant: bool, rows: int, guardKnown: bool}>  $strays
     * @return list<string>
     */
    private function strayLines(array $strays): array
    {
        $groups = [];

        foreach ($strays as $stray) {
            $key = $stray['pivot'].'|'.($stray['tenant'] ? 'tenant' : 'central:'.$stray['connection']);
            $groups[$key] ??= [...$stray, 'rows' => 0, 'relations' => 0, 'guardKnown' => true];
            $groups[$key]['rows'] += $stray['rows'];
            $groups[$key]['relations']++;
            $groups[$key]['guardKnown'] = $groups[$key]['guardKnown'] && $stray['guardKnown'];
        }

        $lines = [];

        foreach ($groups as $group) {
            // The pivot, the connection name and the model class are the host's own config, not stored data.
            $where = $group['tenant']
                ? sprintf(
                    'in %d distinct tenant relation(s) (tenants pooled into one relation count once), each a relation',
                    $group['relations'],
                )
                : sprintf('on connection `%s` in the central context, a relation', $group['connection']);

            $lines[] = sprintf(
                '%d `%s` row(s)%s sit %s the bound `%s` never reads.',
                $group['rows'],
                $group['pivot'],
                $group['guardKnown'] ? ' on an authenticated guard' : ' (guard unknown for some: no definition table beside them)',
                $where,
                $group['model'],
            );
        }

        return $lines;
    }

    private function scope(): string
    {
        $scope = 'the central context';

        if ($this->listed !== null) {
            $scope .= sprintf(' and %d of %d tenant context(s)', $this->entered, $this->listed);
        }

        return $scope;
    }

    /** What could not be measured, as one sentence, or '' when everything was. */
    private function incomplete(): string
    {
        if ($this->gaps === []) {
            return '';
        }

        $parts = [];

        foreach ($this->gaps as $kind => $reasons) {
            $because = [];

            foreach ($reasons as $reason => $count) {
                $because[] = $reason.' x'.$count;
            }

            $count = array_sum($reasons);
            $parts[] = ($count > 0 && str_starts_with($kind, 'tenant') ? $count.' ' : '').$kind
                .($because === [] ? '' : ' ('.implode(', ', $because).')');
        }

        return 'Measurement was INCOMPLETE: '.implode('; ', $parts).'.';
    }

    private function gap(string $kind, Throwable $e): void
    {
        $reason = self::reason($e);
        $this->gaps[$kind][$reason] = ($this->gaps[$kind][$reason] ?? 0) + 1;
    }

    /**
     * A failure as it may be printed: its exception class, and its code where it has one. Never its message, which
     * can carry a tenant database name; the one exception is this audit's own {@see RoleResidencyUnmeasurable}.
     */
    private static function reason(Throwable $e): string
    {
        if ($e instanceof RoleResidencyUnmeasurable) {
            return TenantHostAudit::printable($e->getMessage());
        }

        $class = substr(strrchr('\\'.$e::class, '\\') ?: $e::class, 1);
        $code = $e->getCode();

        return TenantHostAudit::printable($class.((is_int($code) && $code !== 0) || (is_string($code) && $code !== '' && $code !== '0') ? ' '.$code : ''));
    }

    /**
     * The two pivots and their bound models, skipping a model the host does not bind.
     *
     * @return list<array{pivot: string, definitions: string, foreignKey: string, model: class-string}>
     */
    private function pivots(): array
    {
        $tables = (array) config('permission.table_names', []);
        $columns = (array) config('permission.column_names', []);
        $pivots = [];

        $role = config('permission.models.role');

        if (is_string($role) && class_exists($role)) {
            $pivots[] = [
                'pivot' => (string) ($tables['model_has_roles'] ?? 'model_has_roles'),
                'definitions' => (string) ($tables['roles'] ?? 'roles'),
                'foreignKey' => (string) ($columns['role_pivot_key'] ?? 'role_id'),
                'model' => $role,
            ];
        }

        $permission = config('permission.models.permission');

        if (is_string($permission) && class_exists($permission)) {
            $pivots[] = [
                'pivot' => (string) ($tables['model_has_permissions'] ?? 'model_has_permissions'),
                'definitions' => (string) ($tables['permissions'] ?? 'permissions'),
                'foreignKey' => (string) ($columns['permission_pivot_key'] ?? 'permission_id'),
                'model' => $permission,
            ];
        }

        return $pivots;
    }

    /**
     * Inside the current context: record where each bound model reads, and count the rows on authenticated guards
     * in any other relation `$store` resolves.
     *
     * @param  list<array{pivot: string, definitions: string, foreignKey: string, model: class-string}>  $pivots
     * @param  list<string>  $guards
     */
    private function observe(bool $tenant, string $store, array $pivots, array $guards): void
    {
        foreach ($pivots as $pivot) {
            $model = new $pivot['model'];
            $reads = $model->getConnectionName() ?? DB::getDefaultConnection();

            $readRelation = $this->relation($reads, $pivot['pivot']);

            if ($readRelation !== null) {
                $this->read[$readRelation] = true;
            }

            $storedRelation = $this->relation($store, $pivot['pivot']);

            if ($storedRelation === null || $storedRelation === $readRelation || isset($this->stored[$storedRelation])) {
                continue;
            }

            [$rows, $guardKnown] = $this->assignmentsOnGuards($store, $pivot, $model->getKeyName(), $guards);

            $this->stored[$storedRelation] = [
                'pivot' => $pivot['pivot'],
                'model' => $pivot['model'],
                'connection' => $store,
                'tenant' => $tenant,
                'rows' => $rows,
                'guardKnown' => $guardKnown,
            ];
        }
    }

    /**
     * Rows in the pivot on `$connection` whose role or permission is on an authenticated guard. Where no definition
     * table sits beside the pivot the guard cannot be read, so every row counts and the finding says so.
     *
     * @param  array{pivot: string, definitions: string, foreignKey: string, model: class-string}  $pivot
     * @param  list<string>  $guards
     * @return array{0: int, 1: bool}
     */
    private function assignmentsOnGuards(string $connection, array $pivot, string $definitionKey, array $guards): array
    {
        $db = DB::connection($connection);

        if (! $db->getSchemaBuilder()->hasTable($pivot['definitions'])) {
            return [$db->table($pivot['pivot'])->count(), false];
        }

        $rows = $db->table($pivot['pivot'])
            ->join(
                $pivot['definitions'],
                $pivot['pivot'].'.'.$pivot['foreignKey'],
                '=',
                $pivot['definitions'].'.'.$definitionKey,
            )
            ->whereIn($pivot['definitions'].'.guard_name', $guards)
            ->count();

        return [$rows, true];
    }

    /**
     * The identity of the physical relation `$table` resolves to on `$connection`, or null where it does not exist
     * in that context. See "Relation identity" in the class docblock.
     */
    private function relation(string $connection, string $table): ?string
    {
        // Laravel strips `read`/`write` from a split connection's config, so the declared config is what shows it.
        $declared = Config::get("database.connections.{$connection}");

        if (is_array($declared) && (isset($declared['read']) || isset($declared['write']) || is_array($declared['host'] ?? null))) {
            throw new RoleResidencyUnmeasurable(
                'a read/write split connection has no single relation to identify',
            );
        }

        /** @var Connection $db */
        $db = DB::connection($connection);

        if (! $db->getSchemaBuilder()->hasTable($table)) {
            return null;
        }

        $name = $db->getTablePrefix().$table;
        $driver = $db->getDriverName();

        if ($driver === 'pgsql') {
            $row = $db->selectOne(
                'select inet_server_addr()::text as addr, inet_server_port() as port, current_database() as db, '
                    .'to_regclass(?)::oid as oid',
                [$name],
            );

            if ($row?->oid === null) {
                return null;
            }

            // Over a unix socket the server reports no address, so the configured endpoint names it.
            $server = $row->addr !== null ? $row->addr.':'.$row->port : 'socket:'.self::endpoint($db);

            return 'pgsql:'.$server.':'.$row->db.':'.$row->oid;
        }

        if ($driver === 'mysql' || $driver === 'mariadb') {
            $row = $db->selectOne('select @@hostname as host, @@port as port, database() as db');

            // Two servers on one host can share a hostname and a port while listening on different sockets.
            $socket = (string) $db->getConfig('unix_socket');

            return $driver.':'.$row->host.':'.$row->port.':'.$socket.':'.$row->db.':'.$name;
        }

        if ($driver === 'sqlite') {
            $database = (string) $db->getConfig('database');

            if ($database === '' || $database === ':memory:' || str_contains($database, 'mode=memory')) {
                return 'sqlite:memory#'.spl_object_id($db->getPdo()).':'.$name;
            }

            $real = realpath($database);

            return 'sqlite:'.($real !== false ? $real : $database).':'.$name;
        }

        return $driver.':'.self::endpoint($db).':'.(string) $db->getConfig('database').':'.$name;
    }

    /** The configured server endpoint: host, port and unix socket. */
    private static function endpoint(Connection $db): string
    {
        return implode(':', [
            (string) $db->getConfig('host'),
            (string) $db->getConfig('port'),
            (string) $db->getConfig('unix_socket'),
        ]);
    }

    /**
     * Whether tenancy is initialized, on which tenant, and the default connection: what the sweep must leave as it
     * found it.
     *
     * @return array{0: bool, 1: mixed, 2: string}
     */
    private function state(?object $tenancy): array
    {
        $initialized = $tenancy !== null && $tenancy->initialized;

        return [$initialized, $initialized ? $tenancy->tenant?->getTenantKey() : null, DB::getDefaultConnection()];
    }

    /**
     * Run `$callback` in the central context, then put back any tenant that was active and the default connection
     * as it was at entry. A doctor run from inside a tenant must not mistake that tenant for the centre, and must
     * leave it as it found it. stancl's `reconnectToCentral()` sets the default to the central connection, not to
     * the default at entry, so the default is restored explicitly.
     */
    private function centrally(?object $tenancy, Closure $callback): void
    {
        $previous = $tenancy !== null && $tenancy->initialized ? $tenancy->tenant : null;
        $default = DB::getDefaultConnection();

        try {
            if ($previous !== null) {
                $tenancy->end();
            }

            $callback();
        } finally {
            try {
                if ($previous !== null) {
                    $tenancy->initialize($previous);
                }
            } catch (Throwable $e) {
                // Re-entering runs stancl's own end() on a tenant left initialized, and a tenant that would not end
                // usually throws again. Record it and keep what was gathered: the state check after the sweep reports
                // the frame left behind, where run()'s catch-all would discard the whole measurement.
                $this->gap('the tenant active at entry could not be restored', $e);
            } finally {
                DB::setDefaultConnection($default);
            }
        }
    }

    /**
     * Enter `$tenant`, observe it, and always end tenancy afterwards. stancl's own `Tenant::run()` restores only on a
     * normal return (no `finally`). A failure to enter and a failure to read are recorded apart.
     *
     * Returns false when `end()` threw or left tenancy initialized: the sweep must stop then, because entering the
     * next tenant from a half-ended one measures a frame nobody can name.
     *
     * @param  list<array{pivot: string, definitions: string, foreignKey: string, model: class-string}>  $pivots
     * @param  list<string>  $guards
     */
    private function inTenant(object $tenancy, object $tenant, array $pivots, array $guards): bool
    {
        try {
            try {
                $tenancy->initialize($tenant);
            } catch (Throwable $e) {
                $this->gap('tenant(s) could not be entered', $e);

                return true;
            }

            try {
                $this->observe(true, DB::getDefaultConnection(), $pivots, $guards);
                $this->entered++;
            } catch (Throwable $e) {
                $this->gap('tenant(s) were entered but could not be read', $e);
            }

            return true;
        } finally {
            try {
                $tenancy->end();
                $ended = ! $tenancy->initialized;
            } catch (Throwable $e) {
                $this->gap('tenant(s) would not end', $e);
                $ended = false;
            }

            if (! $ended) {
                // A return in `finally` overrides the `true` above: the one way this method reports a stuck tenant.
                return false;
            }
        }
    }
}
