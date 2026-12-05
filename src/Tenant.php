<?php

namespace Splicewire\Beam\Tenancy;

use DateTimeInterface;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Spatie\Activitylog\Contracts\Activity;
use Splicewire\Beam\Accounts\Concerns\HasMembers;
use Splicewire\Beam\Accounts\Contracts\TeamContract;
use Splicewire\Beam\Accounts\Enums\Role;
use Splicewire\Beam\Accounts\Models\Invitation;
use Splicewire\Beam\Accounts\Roles\RoleDefinition;
use Splicewire\Beam\Data\MessageReferenceData;
use Splicewire\Beam\Enums\LlmTask;
use Splicewire\Beam\Enums\Modality;
use Splicewire\Beam\Models\CentralActivityLog;
use Splicewire\Beam\Models\HasStatuses;
use Splicewire\Beam\Tenancy\Concerns\DesignatedSystemTenant;
use Splicewire\Beam\Tenancy\Config\TenantConfigOverridePublisher;
use Splicewire\Beam\Tenancy\Destinations\ProvisioningDestination;
use Splicewire\Beam\Tenancy\Models\NullBillingAccount;
use Splicewire\Beam\Tenancy\Models\TenantMachineIdentity;
use Splicewire\Beam\Tenancy\Models\TenantUser;
use Splicewire\Beam\Tenancy\Pools\PoolMigrator;
use Splicewire\Beam\Tenancy\Synthetic\SyntheticReporting;
use Splicewire\Beam\Workflows\Display\Concerns\HasStatusChannel;
use Splicewire\Beam\Workflows\Display\State;
use Splicewire\Beam\Workflows\Display\StatusEvent;
use Splicewire\Beam\Workflows\Facades\Status;
use Stancl\Tenancy\Contracts\TenantWithDatabase;
use Stancl\Tenancy\Database\Concerns\HasDatabase;
use Stancl\Tenancy\Database\Concerns\HasDomains;
use Stancl\Tenancy\Database\Models\Tenant as BaseTenant;

/**
 * @property string|null $provisioning_status One of TenantProvisioningStatus values (stored in data column)
 * @property string|null $status_run_id Current provisioning/pack-apply run id — groups one run's ADR-0098 Display status events (stored in data column)
 * @property string|null $status_run_admitted The run id {@see admitOperation()} last admitted: a durable reservation, open until a terminal sets `status_run_closed` to it (stored in data column; owner-review-20261102 ticket 01)
 * @property string|null $status_run_closed The run id the last terminal (markActive/markFailed, pack complete/failed) closed — equal to status_run_id once the current run has ended, so new work opens its own (stored in data column; K-18a)
 * @property string|null $owner_email Email of the tenant owner (stored in data column)
 * @property list<string>|null $scaffold_pack_slugs Scaffold packs to provision (stored in data column)
 * @property string|null $plan_slug Subscription plan slug (stored in data column)
 * @property string|null $suspended_at Suspension timestamp; null = active (stored in data column, orthogonal to provisioning_status)
 * @property bool|null $synthetic Whether this is a Synthetic Tenant — generated, not organically accrued (stored in data column; see ADR-0026)
 * @property bool|null $isolated_database Whether this tenant's Postgres storage is an Isolated Database (a dedicated Laravel Cloud cluster) rather than the default shared-cluster schema (stored in data column; tenant-database-upsell ticket 02 — deliberately not named "tier", a technical storage spec distinct from Plan/Entitlement billing vocabulary)
 * @property string|null $isolated_database_cluster_id The provisioning-destination identifier backing this tenant's Isolated Database, once provisioned — a Laravel Cloud cluster id, or a customer-supplied host:port/database string (stored in data column; tenant-database-upsell ticket 04, generalized ticket 13)
 * @property string|null $isolated_database_destination Which {@see ProvisioningDestination} provisioned this tenant's Isolated Database: `'laravel_cloud'` (frozen, retired for new provisioning — ticket 16), `'gcp_cloud_sql'` (the new managed default — ticket 16), or `'customer_supplied'` (stored in data column; tenant-database-upsell ticket 13 — recorded explicitly rather than inferred, since destination-specific behavior like teardown can't safely stay guessed). Null/unset defaults to `'laravel_cloud'` for tenants that predate this marker (never a live choice for a new tenant).
 * @property string|null $isolated_database_requested_at Timestamp a tenant Owner/Admin requested the upgrade to Isolated Database — presence marks a pending, not-yet-actioned request (stored in data column; tenant-database-upsell ticket 03)
 * @property string|null $write_blocked_at Timestamp writes were blocked for a live isolated-database migration's data-copy phase; null once unblocked (stored in data column; tenant-database-upsell ticket 03/04)
 * @property string|null $pool The pool this tenant's rows live in when its storage is Pooled — the bare pool name, prefixed with `beam.tenancy.pooled.schema_prefix` to make the schema (stored in data column; pooled-storage ticket 04). Null = not pooled. Never read this to decide storage: call {@see storage()}.
 * @property string|null $requested_storage What the creator asked for — `pooled` or `schema` — consumed once by {@see \Splicewire\Beam\Tenancy\Provisioning\DecideStorage} (stored in data column; pooled-storage ticket 04). A request, not a state.
 * @property array<string, string>|null $tenancy_db_session_settings Postgres session settings the pooled connection applies on connect — `['app.tenant_id' => <key>]` — riding stancl's `tenancy_db_*` merge into the tenant connection config as `session_settings` (stored in data column; pooled-storage ticket 04/05)
 * @property string|null $direct_access_role The name of this tenant's direct-access Postgres role (a role per key, ALTER ROLE ... SET-bound to it) — never the password, which is handed out once by `pools:direct-access` and stored nowhere (stored in data column; pooled-storage ticket 10)
 * @property string|null $retired_schema_name The old shared-cluster schema name retained past an isolated-database cutover for the rollback window; null once retired/dropped (stored in data column; tenant-database-upsell ticket 03/04)
 * @property string|null $parent_tenant_id Broker tenant this is a Brokered Tenant of; null = a direct tenant (real column, self-referential; see ADR-0043)
 * @property array{endpoint: string, token?: string|null}|null $provisioning_webhook Broker callback for terminal provisioning status (stored in data column; see ADR-0043)
 * @property string|null $doctrine_publisher_tenant_id The single finality center this subscriber rolls its sign-offs up to; distinct from the many corpus_grants it reads (stored in data column; dealer-network B4)
 * @property array{preferred_model?: string, provider?: string, providers?: array<string, string>, models?: array<string, array<string, mixed>>, roles?: array<string, mixed>, capabilities?: array<string, string>, embedding_space?: array{provider: string, model: string, dimensions: int}}|null $llm_config Per-tenant LLM preference — a chat model or role (and optional Prism provider) that sits in the model-resolution cascade below an explicit Message/Thread/Agent choice and above the platform default, plus an extend-only `models` catalog deep-merged onto the platform floor and a provider-keyed `roles` alias map expanded at the Tenant-hop, all in tenant context (stored in data column; see tenant-llm-pricing PRD + TLC-03/04)
 * @property array{channels?: list<array{id: string, label: string, order: int, color?: string}>}|null $calendar Per-tenant calendar config carrier — the ordered Channel registry every calendar lanes off (slice 05, ADR-0070 / big-calendar-surface PRD §2). Read through CalendarChannels (Splicewire\Tower\Composition\Calendar\CalendarChannels), which falls back to a single `'default'` channel when unset — so this being null is byte-identical to a single-lane calendar, zero migration (stored in data column)
 */
class Tenant extends BaseTenant implements TeamContract, TenantWithDatabase
{
    use DesignatedSystemTenant, HasDatabase, HasDomains, HasMembers, HasStatusChannel, HasStatuses {
        HasMembers::assignMember as assignMemberPivot;
    }

    /**
     * A timestamp as a database hands one back — `2026-10-19 12:00:00`, optionally with fractional seconds and an
     * offset, or ISO 8601's `T` form — captured so {@see domainIsVerified()} can check the date is on the calendar.
     */
    private const VERIFIED_AT = '/^(?<year>\d{4})-(?<month>\d{2})-(?<day>\d{2})[ T](?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d(?:\.\d{1,6})?(?:Z|[+-]\d{2}(?::?\d{2})?)?$/D';

    public $incrementing = false;

    /**
     * The reference (and raw diagnostic) held for the NEXT status emission only (localization 37; R1).
     *
     * @var array{0: MessageReferenceData, 1: ?string}|null
     */
    private ?array $pendingStatusReference = null;

    protected $keyType = 'string';

    /** Activitylog 5 subject hook; Activitylog 4 calls tapActivity instead. */
    public function beforeActivityLogged(Activity $activity, string $event): void
    {
        $this->tapActivity($activity, $event);
    }

    /** Add canonical identity before persistence without replacing status properties. */
    public function tapActivity(Activity $activity, string $event): void
    {
        if ($activity->log_name !== config('beam.workflows.status_log_name', 'status')
            || ! in_array($event, ['running', 'complete'], true)) {
            return;
        }

        $activity->properties = $activity->properties->merge([
            'tenant_name' => $this->name,
            'tenant_slug' => $this->slug,
        ]);
    }

    /**
     * Mint a fresh run id so every Display status event of this attempt (provisioning or pack-apply)
     * groups together. Persisted on the data column so it survives across the pipeline's jobs.
     */
    private function beginStatusRun(): void
    {
        $this->status_run_id = (string) Str::uuid();
    }

    /**
     * Record a provisioning step on the tenant's ADR-0098 Display timeline (emitted centrally, so it
     * is readable outside any tenant boundary) and keep the coarse provisioning_status Control mirror
     * in the `provisioning` state (unless already terminal-active). Entering a fresh provisioning run
     * mints a run id so every event of the attempt groups together.
     *
     * An ACTIVE tenant keeps its status, and its steps (a pool move, a schema promotion, an isolated-
     * database migration — work that closes with markActive()/markFailed()) open a run of their own
     * once the current one has ended. They used to write into the finished provisioning run, which the
     * read now treats as closed ({@see isBusy()}, `StatusStepData::fold`): a run is never written after
     * its terminal event (owner-review-20261102 K-18a).
     */
    /**
     * Run a status marker with a stored message reference attached to its ONE next status emission (localization 37;
     * RULING-04 M7/M13/M14; OWNER-RESOLUTION R1). The marker's own signature and stored English are unchanged; the
     * reference lets the row render for its reader, and `$diagnostic` (raw, e.g. an exception message) is stored for
     * operators and never projected.
     *
     * A host model overriding a marker without calling `parent::` simply writes a legacy row.
     *
     * @internal for the beam family's status producers (tenancy, tower); not a host API
     *
     * @template T
     *
     * @param  callable(): T  $mark
     * @return T
     */
    public function withStatusReference(MessageReferenceData $reference, ?string $diagnostic, callable $mark): mixed
    {
        $this->pendingStatusReference = [$reference, $diagnostic];
        try {
            return $mark();
        } finally {
            $this->pendingStatusReference = null;
        }
    }

    /**
     * One status emission. Without a held reference this is exactly the Status facade call it always was; with one,
     * the same event goes through the facade's `emit` carrying the reference (37b's R1 seam). The held reference is
     * consumed either way.
     */
    private function emitStatus(State $state, ?string $message, ?string $ref = null): void
    {
        $held = $this->pendingStatusReference;
        $this->pendingStatusReference = null;
        if ($held === null) {
            match ($state) {
                State::Running => Status::running($this, $message, ref: $ref, runId: $this->status_run_id),
                State::Complete => Status::complete($this, $message, ref: $ref, runId: $this->status_run_id),
                State::Failed => Status::failed($this, $message, ref: $ref, runId: $this->status_run_id),
                default => Status::emit($this, new StatusEvent($state, $ref, $message), $this->status_run_id),
            };

            return;
        }

        Status::emit($this, (new StatusEvent($state, $ref, $message))->referencing($held[0], $held[1]), $this->status_run_id);
    }

    /** Hold a family-owned constant reference unless a caller already holds its own. */
    private function holdStatusReference(MessageReferenceData $reference): void
    {
        $this->pendingStatusReference ??= [$reference, null];
    }

    public function markProvisioning(string $step, ?string $reason = null): void
    {
        if ($this->provisioning_status !== TenantProvisioningStatus::Active->value) {
            if ($this->provisioning_status !== TenantProvisioningStatus::Provisioning->value) {
                $this->beginStatusRun();
            }
            $this->provisioning_status = TenantProvisioningStatus::Provisioning->value;
            $this->save();
        } elseif ($this->statusRunIsClosed()) {
            $this->beginStatusRun();
            $this->save();
        }

        $this->emitStatus(State::Running, $reason ?? $step, $step);
    }

    /**
     * Terminal success: coarse mirror -> active, emit a terminal `complete` Display event. Terminal
     * events are whole-run (ADR-0098: null ref = the whole run), so they carry no sub-part ref.
     */
    public function markActive(): void
    {
        $this->provisioning_status = TenantProvisioningStatus::Active->value;
        $this->status_run_closed = $this->status_run_id;
        $this->save();

        $this->holdStatusReference(MessageReferenceData::of('beam-tenancy::status.provisioning_complete', 'Provisioning complete.'));
        $this->emitStatus(State::Complete, 'Provisioning complete.');
    }

    /**
     * Terminal failure: coarse mirror -> failed, emit a terminal `failed` Display event with reason.
     */
    public function markFailed(string $reason): void
    {
        $this->provisioning_status = TenantProvisioningStatus::Failed->value;
        $this->status_run_closed = $this->status_run_id;
        $this->save();

        $this->emitStatus(State::Failed, $reason);
    }

    /**
     * Emit an in-progress Display event for a live Scaffold Pack apply. Orthogonal to provisioning —
     * does NOT touch the coarse provisioning_status mirror, so an already-active tenant stays active
     * while a pack is applied. Starts a fresh run so the pack-apply events group on their own.
     */
    public function markPackApplyStarting(string $slug): void
    {
        $this->beginStatusRun();
        $this->save();

        $this->holdStatusReference(MessageReferenceData::of('beam-tenancy::status.pack_applying', "Applying scaffold pack ':slug'", ['slug' => $slug]));
        $this->emitStatus(State::Running, "Applying scaffold pack '{$slug}'", "pack:{$slug}");
    }

    public function markPackApplyComplete(string $slug): void
    {
        $this->status_run_closed = $this->status_run_id;
        $this->save();

        $this->holdStatusReference(MessageReferenceData::of('beam-tenancy::status.pack_applied', "Applied scaffold pack ':slug'", ['slug' => $slug]));
        $this->emitStatus(State::Complete, "Applied scaffold pack '{$slug}'");
    }

    public function markPackApplyFailed(string $reason): void
    {
        $this->status_run_closed = $this->status_run_id;
        $this->save();

        $this->emitStatus(State::Failed, $reason);
    }

    /**
     * The tenant's ADR-0098 Display status timeline as an EAGER-LOADABLE relation — the same rows
     * {@see statusTimelineQuery()} selects, in the same order, reachable from `with('statusEvents')`.
     *
     * This exists so a LIST read can batch. `isBusy()`, `provisioningIsStalled()` and the `statuses`
     * projection all resolve off the newest/whole timeline, and each used to reach it through a fresh
     * query — one per row, per prop, on every tenants list read (particle-contribution-seam ticket 03
     * measured ~2 queries per row against a docblock claiming there was no N+1). Declared as an
     * `includes:` entry on the `tenants` resource, the whole timeline arrives in ONE query for the page
     * and every one of those reads is then free.
     *
     * The `log_name` constraint is what makes this the STATUS timeline rather than the tenant's whole
     * audit trail — the central log is generic and `log_name` names the domain.
     *
     * @return MorphMany<CentralActivityLog, $this>
     */
    public function statusEvents(): MorphMany
    {
        return $this->morphMany(CentralActivityLog::class, 'subject')
            ->where('log_name', config('beam.workflows.status_log_name', 'status'))
            ->orderBy('created_at')
            ->orderBy('id');
    }

    /**
     * The tenant's ADR-0098 Display status timeline — central-scoped so it is readable outside any
     * tenant boundary — oldest-first. `id` breaks same-instant ties from a fast synchronous
     * provisioning pipeline (the retired spatie-status timeline used microsecond timestamps for the
     * same reason; this one orders on the activity log's own key instead).
     *
     * Answers from {@see statusEvents()} when the relation is loaded — that is the whole point of the
     * relation — and re-queries otherwise. It deliberately does NOT memoize by loading the relation on
     * the way past: this model EMITS onto its own timeline (`markProvisioning()` and friends), so a
     * caller that emits and then re-reads on the same instance must see its own event. Eager-loading is
     * the read path's opt-in; it is never something a read quietly turns on for everyone after it.
     *
     * @return Collection<int, CentralActivityLog>
     */
    public function statusTimeline(): Collection
    {
        return $this->relationLoaded('statusEvents')
            ? $this->statusEvents
            : $this->statusEvents()->get();
    }

    /**
     * The newest event on the timeline, or null when there is none.
     *
     * Answers from the loaded relation when there is one — that is the whole point of the relation,
     * and it is what makes `isBusy()`/`provisioningIsStalled()` free on a list read. Falls back to a
     * one-row descending query otherwise, rather than loading a whole timeline to read its last row.
     */
    public function latestStatusEvent(): ?CentralActivityLog
    {
        if ($this->relationLoaded('statusEvents')) {
            return $this->statusEvents->last();
        }

        return $this->statusTimelineQuery()->orderByDesc('created_at')->orderByDesc('id')->first();
    }

    protected function statusTimelineQuery(): Builder
    {
        return CentralActivityLog::query()
            ->where('log_name', config('beam.workflows.status_log_name', 'status'))
            ->where('subject_type', $this->getMorphClass())
            ->where('subject_id', (string) $this->getKey());
    }

    /**
     * Delete the tenant's Display status timeline. The central status rows have no FK to the tenant
     * (the central audit table is deliberately FK-free), so they would orphan on a hard delete.
     *
     * ⚠️ Deliberately still on {@see statusTimelineQuery()} rather than `statusEvents()`. This is a
     * DELETE, and `statusEvents()` carries the timeline's `orderBy` — `DELETE … ORDER BY` is MySQL-only
     * syntax, so routing the purge through the relation would break on Postgres and SQLite. The read
     * side gains the relation; the write side keeps the unordered query.
     */
    public function purgeStatusTimeline(): void
    {
        $this->statusTimelineQuery()->delete();
    }

    /**
     * True while provisioning or pack-apply work is still in flight. Drives the UI's live status
     * subscribe/poll stop condition. Two cases:
     *  - Provisioning lifecycle: queued-but-not-started (pending) or running (provisioning) — the 202
     *    create response lands here, so the UI knows to watch the feed.
     *  - Pack-apply on an already-active tenant: provisioning_status stays active, so fall through to
     *    the Display timeline — busy unless the latest event's state is terminal, or it was logged into a
     *    run that had already ended (a stray; K-18a). No timeline -> not busy.
     */
    public function isBusy(): bool
    {
        if (in_array($this->provisioning_status, [
            TenantProvisioningStatus::Pending->value,
            TenantProvisioningStatus::Provisioning->value,
        ], true)) {
            return true;
        }

        $latest = $this->latestStatusEvent();

        if ($latest === null) {
            return false;
        }

        $state = State::tryFrom((string) $latest->event);

        if ($state === null || $state->isTerminal()) {
            return false;
        }

        // A non-terminal event logged into a run that had already ended is a stray, not work in flight
        // (owner-review-20261102 K-18a): before the fix every `tenants:migrate` wrote one into the tenant's
        // finished provisioning run, and the rows stay. Nothing writes a run after its end any more.
        $runId = $latest->properties[$this->statusRunIdKey()] ?? null;

        return ! (is_string($runId) && $this->statusRunHasEnded($runId, fromLoaded: true));
    }

    /**
     * Admit ONE live operation on this tenant atomically (owner-review-20261102 ticket 01). The status feed
     * models one operation at a time, and `isBusy()` then `mark…()` is check-then-act: two simultaneous
     * requests could both read the tenant idle and both start.
     *
     * The admission takes a row lock on the tenant, re-reads it, and runs `$start` (the caller's
     * `mark…Starting`/`markProvisioning` write) before the lock is released, so a second admission waits
     * and then sees the first one's work. It is refused when, under the lock:
     *  - the fresh row `isBusy()`; or
     *  - the row holds an open reservation: an earlier admission recorded its run in
     *    `status_run_admitted` and no terminal has closed that run yet; or
     *  - the row's status run moved since THIS instance was read: another admission opened a run in
     *    between.
     * The last two are read off the row, not the timeline, because activitylog may buffer the
     * `running` event past the commit, and a freshly loaded tenant would then read idle.
     *
     * `$start` receives the locked, fresh model; this instance takes its attributes afterwards so the
     * caller's response reads what was written. Returns false (nothing started) when refused.
     *
     * @param  \Closure(static): void  $start
     */
    public function admitOperation(\Closure $start): bool
    {
        $seenRun = $this->status_run_id;

        $admitted = $this->getConnection()->transaction(function () use ($start, $seenRun): ?self {
            /** @var static|null $locked */
            $locked = $this->newQuery()->whereKey($this->getKey())->lockForUpdate()->first();

            if ($locked === null || $locked->status_run_id !== $seenRun || $locked->hasOpenAdmission() || $locked->isBusy()) {
                return null;
            }

            $start($locked);

            // The reservation: the run this start opened (or continues), recorded on the row in the same
            // transaction, so it is durable before the lock is released whatever the activity log buffers.
            $locked->status_run_admitted = $locked->status_run_id;
            $locked->save();

            return $locked;
        });

        if ($admitted === null) {
            return false;
        }

        $this->setRawAttributes($admitted->getAttributes(), true);

        return true;
    }

    /**
     * Whether an admitted operation is still open on the row: {@see admitOperation()} recorded the run
     * it admitted, and no terminal (markActive/markFailed, pack complete/failed) has closed that run.
     * A row never admitted through the seam (null) defers to {@see isBusy()} alone.
     */
    private function hasOpenAdmission(): bool
    {
        return $this->status_run_admitted !== null
            && $this->status_run_admitted === $this->status_run_id
            && $this->status_run_closed !== $this->status_run_id;
    }

    /**
     * Whether the tenant's current run is closed, so new work must open its own. Answered from the row
     * first: markActive()/markFailed() and the pack-apply terminals record the run they closed in
     * `status_run_closed` as they save, which holds even when activitylog BUFFERS the terminal event
     * until the job ends (a promotion's markActive() inside an isolated-database migration). A row
     * written before that marker existed falls back to the log.
     */
    private function statusRunIsClosed(): bool
    {
        if ($this->status_run_id === null) {
            return true;
        }

        if ($this->status_run_closed === $this->status_run_id) {
            return true;
        }

        return $this->statusRunHasEnded($this->status_run_id, fromLoaded: false);
    }

    /**
     * Whether a status run reached its whole-run terminal event: `complete` or `failed` with NO ref
     * (ADR-0098: a null ref is the whole run, a ref is a sub-part). A sub-part's terminal and a per-step
     * `skipped` do not end a run. Reads the loaded `statusEvents` relation when asked to and it is
     * loaded (a list read stays query-free); the write path asks the log itself, since a relation
     * loaded earlier on this instance may predate the events it just emitted.
     */
    private function statusRunHasEnded(string $runId, bool $fromLoaded): bool
    {
        $key = $this->statusRunIdKey();
        $ends = [State::Complete->value, State::Failed->value];

        if ($fromLoaded && $this->relationLoaded('statusEvents')) {
            return $this->statusEvents->contains(
                fn (CentralActivityLog $event) => ($event->properties[$key] ?? null) === $runId
                    && ($event->properties['ref'] ?? null) === null
                    && in_array($event->event, $ends, true),
            );
        }

        return $this->statusTimelineQuery()
            ->where("properties->{$key}", $runId)
            ->whereNull('properties->ref')
            ->whereIn('event', $ends)
            ->exists();
    }

    private function statusRunIdKey(): string
    {
        return (string) config('beam.workflows.run_id_key', 'run_id');
    }

    /**
     * How long a provisioning run may sit on a non-terminal Display event before the operator
     * surface treats it as stalled (admin-surface-polish ticket 05). Generous enough not to trip
     * on a legitimately-live pipeline, short enough that a worker that died mid-step surfaces a
     * Retry affordance rather than wedging the tenant in `isBusy` forever.
     */
    private const PROVISIONING_STALL_MINUTES = 10;

    /**
     * A provisioning run that has gone quiet without reaching a terminal status — the wedge case:
     * the coarse mirror is still `pending`/`provisioning` but the newest Display event is a
     * non-terminal `running`/`queued` older than {@see PROVISIONING_STALL_MINUTES} (or there is no
     * event and the row itself hasn't moved). An active/failed tenant, or one with recent progress,
     * is never stalled. Lets the surface offer "provisioning stalled — retry" without a false
     * positive on a genuinely in-flight provision.
     */
    public function provisioningIsStalled(): bool
    {
        if (! in_array($this->provisioning_status, [
            TenantProvisioningStatus::Pending->value,
            TenantProvisioningStatus::Provisioning->value,
        ], true)) {
            return false;
        }

        $threshold = now()->subMinutes(self::PROVISIONING_STALL_MINUTES);
        $latest = $this->latestStatusEvent();

        if ($latest === null) {
            return $this->updated_at === null || $this->updated_at->lt($threshold);
        }

        $state = State::tryFrom((string) $latest->event);
        if ($state !== null && $state->isTerminal()) {
            return false;
        }

        return $latest->created_at !== null && $latest->created_at->lt($threshold);
    }

    public static function getCustomColumns(): array
    {
        return [
            'id',
            'name',
            'slug',
            'parent_tenant_id',
        ];
    }

    /**
     * Compose a Brokered Tenant's globally-unique slug from its broker and the
     * child's local name: `{brokerSlug}-{childSlug}` (ADR-0043 / D11). Parent-prefixed
     * so it can never collide with a future direct tenant of the same child name nor
     * with another broker's child of that name. Dot-free, so it stays schema-name safe
     * on the wildcard host and as a Postgres schema identifier.
     */
    public static function brokeredSlug(string $brokerSlug, string $childSlug): string
    {
        return $brokerSlug.'-'.$childSlug;
    }

    /** True when this tenant is a Brokered Tenant (attributed to a broker). */
    public function isBrokered(): bool
    {
        return $this->parent_tenant_id !== null;
    }

    /** The broker this Brokered Tenant rolls up to; null for a direct tenant. */
    public function broker()
    {
        return $this->belongsTo(self::class, 'parent_tenant_id');
    }

    /** The Brokered Tenants attributed to this broker. */
    public function children()
    {
        return $this->hasMany(self::class, 'parent_tenant_id');
    }

    protected $casts = [
        'settings' => 'json',
        // Isolated Database credentials (tenant-database-upsell ticket 10): encrypted per-key
        // inside stancl's shared `data` JSON blob via VirtualColumn's cast-aware encode/decode —
        // no schema change, no effect on other data->* keys or their SQL-path queries.
        'tenancy_db_host' => 'encrypted',
        'tenancy_db_username' => 'encrypted',
        'tenancy_db_password' => 'encrypted',
    ];

    /**
     * Mark this tenant as a Synthetic Tenant (generated, not organically accrued).
     * Stored in the central `data` column — the shared model-flags `flags` table is
     * tenant-scoped with a uuid morph key, incompatible with the string-keyed
     * central Tenant (see ADR-0026).
     */
    public function markSynthetic(bool $synthetic = true): self
    {
        $this->synthetic = $synthetic;

        return $this;
    }

    public function isSynthetic(): bool
    {
        return (bool) $this->synthetic;
    }

    /** Only Synthetic Tenants. */
    public function scopeSynthetic(Builder $query): void
    {
        $query->where('data->synthetic', true);
    }

    /**
     * Mark this tenant's storage as an Isolated Database (a dedicated Laravel Cloud
     * Postgres cluster) rather than the default shared-cluster schema. Set once the
     * destination is provisioned and the atomic cutover flip lands (tenant-database-
     * upsell ticket 03) — never before, since by construction there must be no window
     * where neither destination is authoritative.
     */
    public function markIsolatedDatabase(bool $isolated = true): self
    {
        $this->isolated_database = $isolated;

        return $this;
    }

    public function isIsolatedDatabase(): bool
    {
        return (bool) $this->isolated_database;
    }

    /**
     * Record which {@see ProvisioningDestination}
     * provisioned this tenant's Isolated Database (ticket 13, point 2) — set together with
     * {@see markIsolatedDatabase()} at cutover, never guessed from other signals afterward.
     */
    public function markIsolatedDatabaseDestination(string $destination): self
    {
        $this->isolated_database_destination = $destination;

        return $this;
    }

    /** Which destination backs this tenant's Isolated Database (`laravel_cloud`/`gcp_cloud_sql`/`customer_supplied`); defaults to `laravel_cloud` for tenants that predate the marker. */
    public function isolatedDatabaseDestination(): string
    {
        return $this->isolated_database_destination ?? 'laravel_cloud';
    }

    /**
     * Mark this tenant's storage as Pooled — its rows live in the named pool's shared schema, kept
     * apart by row-level security (pooled-storage ticket 04). Pass null to clear the marker (the
     * promotion job does, in the same write that clears the connection internals).
     */
    public function markPooled(?string $pool): self
    {
        if ($pool !== null) {
            PoolMigrator::schemaNameFor($pool); // the one grammar; throws on a name that cannot be a schema
        }

        $this->pool = $pool;

        return $this;
    }

    public function isPooled(): bool
    {
        return is_string($this->pool) && $this->pool !== '';
    }

    /** The pool's Postgres schema name (one grammar, one writer: {@see PoolMigrator::schemaNameFor()}), or null when not pooled. */
    public function poolSchema(): ?string
    {
        return $this->isPooled() ? self::poolSchemaFor((string) $this->pool) : null;
    }

    public static function poolSchemaFor(string $pool): string
    {
        return PoolMigrator::schemaNameFor($pool);
    }

    /**
     * The name of this tenant's direct-access Postgres role (pooled-storage ticket 10), or null
     * when it has none. The ONLY thing stored — never the password, which `pools:direct-access`
     * hands out once and keeps nowhere.
     */
    public function markDirectAccessRole(?string $role): self
    {
        $this->direct_access_role = $role;

        return $this;
    }

    public function hasDirectAccessRole(): bool
    {
        return is_string($this->direct_access_role) && $this->direct_access_role !== '';
    }

    /**
     * The tenant's storage state, DERIVED from its markers — the only place the three are compared,
     * so no caller reads `isolated_database` and `pool` side by side and gets the precedence wrong.
     */
    public function storage(): TenantStorage
    {
        if ($this->isIsolatedDatabase()) {
            return TenantStorage::Isolated;
        }

        if ($this->isPooled()) {
            return TenantStorage::Pooled;
        }

        return TenantStorage::Schema;
    }

    /** True while a tenant-facing upgrade request is pending operator action (ticket 03). */
    public function hasPendingIsolatedDatabaseRequest(): bool
    {
        return $this->isolated_database_requested_at !== null;
    }

    /**
     * Exclude Synthetic Tenants, always. Treats absent and false alike as non-synthetic. A
     * financial-truth read wants {@see scopeReportable()} instead, which applies this only while
     * the reporting toggle says so.
     */
    public function scopeNotSynthetic(Builder $query): void
    {
        $query->where(function (Builder $query) {
            $query->whereNull('data->synthetic')
                ->orWhere('data->synthetic', false);
        });
    }

    /**
     * The tenants a financial-truth read counts: every tenant, minus Synthetic Tenants while
     * {@see SyntheticReporting::excludes()} is true. The toggle is read when the query is BUILT,
     * so a flip reaches the next query without a redeploy.
     */
    public function scopeReportable(Builder $query): void
    {
        if (app(SyntheticReporting::class)->excludes()) {
            $this->scopeNotSynthetic($query);
        }
    }

    /**
     * The workspace's default language, or null for none (localization 36; ruling 03 owner resolution (b)). It's an
     * optional supported tag in the existing central `data` JSON (`default_locale`), with no column, migration or
     * `getCustomColumns()` change. A stored value that is no longer supported reads as null.
     */
    public function defaultLocale(): ?string
    {
        return \Splicewire\Beam\Localization\Locales::supportedTag(is_string($this->default_locale ?? null) ? $this->default_locale : null);
    }

    /**
     * Set (or, with null, clear) the workspace's default language: a supported tag only. A model method for owners,
     * seeders and tests. **No route, action or UI writes it** (ruling 03 P1: deferred until the host's existing
     * tenant-settings ability is named and proved). The caller saves.
     */
    public function setDefaultLocale(?string $locale): static
    {
        $tag = $locale === null || trim($locale) === '' ? null : \Splicewire\Beam\Localization\Locales::supportedTag($locale);
        if ($locale !== null && trim($locale) !== '' && $tag === null) {
            throw new \InvalidArgumentException("[{$locale}] is not a supported locale.");
        }
        $this->default_locale = $tag;

        return $this;
    }

    /**
     * Set this tenant's LLM config carrier (stored in the central `data` column): a
     * preferred chat model and optional Prism provider. It sits in the model-resolution
     * cascade below an explicit Message/Thread/Agent choice and above the platform
     * default. Passing both nulls clears the carrier. The preferred model must be a
     * registered chat model — a typo must not silently degrade to the platform default
     * (see tenant-llm-pricing PRD).
     */
    public function setLlmConfig(?string $preferredModel, ?string $provider = null): self
    {
        // Read-modify-write: preferred_model/provider and the models catalog (see setLlmModels)
        // are independent carriers under the same llm_config bag — setting one must not clobber
        // the other.
        $config = $this->llm_config ?? [];

        if ($preferredModel === null && $provider === null) {
            unset($config['preferred_model'], $config['provider']);
            $this->llm_config = $config === [] ? null : $config;

            return $this;
        }

        // preferred_model may be a concrete registered model OR a provider-portable role
        // (fast/reasoning/cheap) that the Tenant-hop expands in tenant context (TLC-04).
        if ($preferredModel !== null
            && ! in_array($preferredModel, self::LLM_ROLES, true)
            && ! array_key_exists($preferredModel, config('app.chat.models', []))) {
            throw new \InvalidArgumentException(
                "Unknown chat model [{$preferredModel}] — not a registered model in app.chat.models nor a role (".implode('/', self::LLM_ROLES).').'
            );
        }

        $this->llm_config = array_merge($config, array_filter([
            'preferred_model' => $preferredModel,
            'provider' => $provider,
        ], fn ($value) => $value !== null));

        return $this;
    }

    /**
     * Declare this tenant's calendar Channel registry (slice 05, big-calendar-surface PRD §2.1) —
     * an ordered list of `{id, label, order, color?}` stored under `data['calendar']['channels']`.
     * One shared tenant-wide vocabulary so the aggregate calendar grid's lanes stay coherent across
     * compositions. Passing null/[] drops the registry, and CalendarChannels (Splicewire\Tower\Composition\Calendar\CalendarChannels)
     * then falls back to the single `'default'` seed — the zero-migration back-compat path.
     *
     * @param  list<array{id: string, label: string, order?: int, color?: string}>|null  $channels
     */
    public function setCalendarChannels(?array $channels): self
    {
        $bag = $this->calendar ?? [];

        if ($channels === null || $channels === []) {
            unset($bag['channels']);
            $this->calendar = $bag === [] ? null : $bag;

            return $this;
        }

        $bag['channels'] = array_values($channels);
        $this->calendar = $bag;

        return $this;
    }

    /** The provider-portable role vocabulary a tenant may pin as its preferred_model (TLC-04). */
    public const LLM_ROLES = ['fast', 'reasoning', 'cheap'];

    /**
     * Declare this tenant's role → model aliases (TLC-04), keyed by **provider** so a role
     * re-points automatically when the tenant swaps providers: `roles[<provider>][<role>]`.
     * A role lives only here; it is expanded to a concrete model at the single Tenant-hop
     * transform ({@see TenantRoleAlias}) in tenant context, so it always
     * resolves against the tenant's *current* provider — never frozen into a Message/Chat slot.
     * Passing null/[] drops the map. Structural validation is loud here; the "resolves to a real
     * catalog model" check is loud at expansion (only there is the merged catalog available).
     *
     * Two accepted shapes (ticket 07): the legacy FLAT `roles[<provider>][<role>]` is the TEXT
     * modality (validated against the text role vocab, byte-identical to TLC-04); or a NESTED
     * `roles[<modality>][<provider>][<role>]` when every top-level key is a {@see Modality} value —
     * each modality validated against its own role vocab (text `fast|reasoning|cheap`, image
     * `standard|hi_res`, embedding `standard|high`). Passing null/[] drops the map.
     *
     * @param  array<string, array<string, string>>|array<string, array<string, array<string, string>>>|null  $roles
     */
    public function setLlmRoles(?array $roles): self
    {
        $config = $this->llm_config ?? [];

        if ($roles === null || $roles === []) {
            unset($config['roles']);
            $this->llm_config = $config === [] ? null : $config;

            return $this;
        }

        if ($this->rolesAreNestedByModality($roles)) {
            foreach ($roles as $modalityValue => $providerMap) {
                $vocab = Modality::from($modalityValue)->roles();

                if (! is_array($providerMap) || $providerMap === []) {
                    throw new \InvalidArgumentException("Tenant role map for modality [{$modalityValue}] must be a non-empty {provider: {role: model}} map.");
                }
                foreach ($providerMap as $provider => $map) {
                    $this->assertProviderRoleMap($provider, $map, $vocab, $modalityValue);
                }
            }
        } else {
            foreach ($roles as $provider => $map) {
                $this->assertProviderRoleMap($provider, $map, self::LLM_ROLES, Modality::Text->value);
            }
        }

        $config['roles'] = $roles;
        $this->llm_config = $config;

        return $this;
    }

    /** True when every top-level key is a {@see Modality} value — the nested per-modality shape. */
    protected function rolesAreNestedByModality(array $roles): bool
    {
        $modalities = array_column(Modality::cases(), 'value');

        foreach (array_keys($roles) as $key) {
            if (! in_array($key, $modalities, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  string[]  $vocab  the accepted role names for the modality
     */
    protected function assertProviderRoleMap(mixed $provider, mixed $map, array $vocab, string $modality): void
    {
        if (! is_string($provider) || $provider === '' || ! is_array($map) || $map === []) {
            throw new \InvalidArgumentException("Tenant role map for provider [{$provider}] must be a non-empty {role: model} map.");
        }
        foreach ($map as $role => $model) {
            if (! in_array($role, $vocab, true)) {
                throw new \InvalidArgumentException("Unknown role [{$role}] for modality [{$modality}] — roles are: ".implode(', ', $vocab).'.');
            }
            if (! is_string($model) || $model === '') {
                throw new \InvalidArgumentException("Role [{$role}] for provider [{$provider}] must map to a model name.");
            }
        }
    }

    /**
     * Declare this tenant's Prism provider per completion modality (ticket 07):
     * `providers[text|image|embedding]` — e.g. text:anthropic, image:gemini, embedding:openai — so
     * an image model (Gemini) can coexist with a text model on a provider that has none. The legacy
     * single `provider` (set via {@see setLlmConfig()}) remains the TEXT provider for back-compat;
     * an entry here overrides it for its modality. Passing null/[] drops the map.
     *
     * @param  array<string, string>|null  $providers
     */
    public function setLlmProviders(?array $providers): self
    {
        $config = $this->llm_config ?? [];

        if ($providers === null || $providers === []) {
            unset($config['providers']);
            $this->llm_config = $config === [] ? null : $config;

            return $this;
        }

        $modalities = array_column(Modality::cases(), 'value');

        foreach ($providers as $modality => $provider) {
            if (! is_string($modality) || ! in_array($modality, $modalities, true)) {
                throw new \InvalidArgumentException("Unknown modality [{$modality}] — modalities are: ".implode(', ', $modalities).'.');
            }
            if (! is_string($provider) || $provider === '') {
                throw new \InvalidArgumentException("Provider for modality [{$modality}] must be a non-empty string.");
            }
        }

        $config['providers'] = $providers;
        $this->llm_config = $config;

        return $this;
    }

    /**
     * Resolve a role to its concrete model for this tenant's current provider, or null when the
     * tenant declares no provider or no alias for that role. The single expansion primitive the
     * Tenant-hop feature calls in tenant context.
     */
    public function llmRoleModel(string $role): ?string
    {
        return $this->llmRoleModelFor(Modality::Text, $role);
    }

    /**
     * This tenant's Prism provider for a completion modality (ticket 07). Reads
     * `providers[<modality>]`; for text it falls back to the resolved `app.chat.default_provider` inside this
     * tenant's own hop once it has cut over for `app.chat`, and otherwise to the legacy single `provider`, so
     * pre-ticket-07 config resolves unchanged. Null when the tenant declares no provider for the modality.
     */
    public function llmProviderFor(Modality $modality): ?string
    {
        $providers = $this->llm_config['providers'] ?? null;

        if (is_array($providers) && is_string($providers[$modality->value] ?? null) && $providers[$modality->value] !== '') {
            return $providers[$modality->value];
        }

        if ($modality !== Modality::Text) {
            return null;
        }

        // config-sections ticket 16 moved the operator's provider write onto the `app.chat` ladder, so once THIS tenant
        // has cut over for app.chat its legacy `llm_config.provider` may be stale. Inside this tenant's own hop the text
        // provider is then the RESOLVED app.chat.default_provider (its pin, else the floor): the provider the chat call
        // is sent to, as TenantRoleAlias::modelFor already reads it. Outside a hop, in another tenant's hop, or before
        // the cutover, the legacy single provider IS the text provider, as before. The check reads only loaded attributes.
        // A cut-over tenant whose ladder resolves no provider (a host that does not project one) keeps the legacy
        // provider, in the same order TenantRoleAlias::modelFor reads it.
        if ($this->resolvesChatFromLadder()) {
            $provider = config('app.chat.default_provider');

            if (is_string($provider) && $provider !== '') {
                return $provider;
            }
        }

        return $this->llmProvider();
    }

    /** True inside this tenant's own hop once it has cut over for `app.chat` (whole-tenant import or that root alone). */
    protected function resolvesChatFromLadder(): bool
    {
        $current = tenancy()->initialized ? tenancy()->tenant : null;

        if ($current === null || $current->getTenantKey() !== $this->getTenantKey()) {
            return false;
        }

        return TenantDataOverrideSource::imported($this)
            || TenantDataOverrideSource::importedRoot($this, TenantConfigOverridePublisher::ROOT);
    }

    /**
     * Resolve a role to its concrete model for a modality's current provider, or null when the
     * tenant declares no provider or no alias. Reads the nested `roles[<modality>][<provider>][<role>]`
     * shape, falling back to the legacy flat `roles[<provider>][<role>]` for the text modality.
     */
    public function llmRoleModelFor(Modality $modality, string $role): ?string
    {
        $provider = $this->llmProviderFor($modality);

        if ($provider === null) {
            return null;
        }

        $roles = $this->llm_config['roles'] ?? [];

        if (isset($roles[$modality->value]) && is_array($roles[$modality->value])) {
            $model = $roles[$modality->value][$provider][$role] ?? null;
        } elseif ($modality === Modality::Text) {
            $model = $roles[$provider][$role] ?? null;
        } else {
            $model = null;
        }

        return is_string($model) && $model !== '' ? $model : null;
    }

    /**
     * Curate this tenant's model catalog (TLC-03) — a map keyed like `app.chat.models` entries
     * that {@see TenantModelCatalog} deep-merges onto the platform floor in
     * tenant context (extend-only: it can add models, never hide the floor). Passing null/[] drops
     * the catalog. Each entry must resolve to a usable model or it fails loudly here — a broken
     * catalog never reaches the merge.
     *
     * @param  array<string, array<string, mixed>>|null  $models
     */
    public function setLlmModels(?array $models): self
    {
        $config = $this->llm_config ?? [];

        if ($models === null || $models === []) {
            unset($config['models']);
            $this->llm_config = $config === [] ? null : $config;

            return $this;
        }

        foreach ($models as $key => $entry) {
            $this->assertUsableModelEntry((string) $key, $entry);
        }

        $config['models'] = $models;
        $this->llm_config = $config;

        return $this;
    }

    /**
     * Register this tenant's own billing meters (ADR-0129 model promotion) — a `{meter: {label,
     * unit}}` map merged UNDER the platform meter floor (a flat, floor-wins merge) by MeterRegistry (Splicewire\Beam\Commerce\Billing\MeterRegistry)
     * (extend-only: it can add a `{provider}.tokens` meter for a newly-adopted provider, never
     * redefine a platform meter). Promotion writes here so a promoted model is never silently
     * unmetered. Passing null/[] drops the overlay. Each entry must carry a non-empty `unit` or it
     * fails loudly here — a half-registered meter never reaches the rollup.
     *
     * @param  array<string, array<string, mixed>>|null  $meters
     */
    public function setLlmMeters(?array $meters): self
    {
        $config = $this->llm_config ?? [];

        if ($meters === null || $meters === []) {
            unset($config['meters']);
            $this->llm_config = $config === [] ? null : $config;

            return $this;
        }

        foreach ($meters as $key => $entry) {
            if ((string) $key === '' || ! is_array($entry) || ! is_string($entry['unit'] ?? null) || $entry['unit'] === '') {
                throw new \InvalidArgumentException("Tenant meter [{$key}] must carry a non-empty `unit`.");
            }
        }

        $config['meters'] = $meters;
        $this->llm_config = $config;

        return $this;
    }

    /**
     * A tenant catalog entry is usable only if it names a `provider` service that actually
     * dispatches chat completions — the same contract the platform-floor entries name. This is the
     * loud-fail guard: a typo'd class or a bare stub is rejected before it can be offered as a model.
     */
    protected function assertUsableModelEntry(string $key, mixed $entry): void
    {
        if ($key === '' || ! is_array($entry) || $entry === []) {
            throw new \InvalidArgumentException("Tenant model catalog entry [{$key}] is not a usable model definition.");
        }

        $provider = $entry['provider'] ?? null;

        if (! is_string($provider) || ! class_exists($provider)) {
            throw new \InvalidArgumentException(
                "Tenant model catalog entry [{$key}] must name a `provider` class that exists."
            );
        }

        // The completions contract is owned upward (tower's ProvidesChatCompletions) — late-bind by
        // string so beam-tenancy needn't import it, and read the FQN from config so a relocation is a
        // config edit rather than a dead guard. It WAS hardcoded to `App\Contracts\...`, which stopped
        // existing when the contract moved into tower: class_exists() went false, so every catalog
        // entry failed this check and no tenant could name a model at all.
        //
        // A contract class that isn't installed means there is nothing to check against — the
        // provider-exists check above still stands, but the interface half is skipped rather than
        // failing everything, which is the failure mode this replaces.
        $contract = config('beam.tenancy.model_provider_contract');

        if (is_string($contract) && $contract !== '' && interface_exists($contract) && ! is_a($provider, $contract, true)) {
            throw new \InvalidArgumentException(
                "Tenant model catalog entry [{$key}] must name a `provider` implementing ".class_basename($contract).'.'
            );
        }
    }

    /**
     * Steer distinct LLM capabilities (title, quick_prompt, extraction, …) to different models
     * (TLC-05). Stored under `llm_config['capabilities']` as a `{capability: model|role}` map:
     * each key must be a valid {@see LlmTask} value; each value a non-empty string — a
     * concrete model OR a provider-portable role in {@see LLM_ROLES}. An unset capability degrades
     * to the `chat` entry, then to the platform default (resolved at {@see ThreadService::defaultModel()}).
     * Passing null/[] drops the map. Structural validation is loud here; the "resolves to a real
     * catalog model" check is loud at defaultModel() call time, where the merged catalog exists.
     *
     * @param  array<string, string>|null  $map
     */
    public function setLlmCapabilities(?array $map): self
    {
        $config = $this->llm_config ?? [];

        if ($map === null || $map === []) {
            unset($config['capabilities']);
            $this->llm_config = $config === [] ? null : $config;

            return $this;
        }

        foreach ($map as $capability => $model) {
            if (! is_string($capability) || LlmTask::tryFrom($capability) === null) {
                throw new \InvalidArgumentException("Unknown LLM capability [{$capability}] — capabilities are: ".implode(', ', array_column(LlmTask::cases(), 'value')).'.');
            }
            if (! is_string($model) || $model === '') {
                throw new \InvalidArgumentException("Capability [{$capability}] must map to a non-empty model or role name.");
            }
        }

        $config['capabilities'] = $map;
        $this->llm_config = $config;

        return $this;
    }

    /**
     * Point reads at a versioned embedding space (system-models ticket 06). Stored under
     * `llm_config['embedding_space']` as a `{provider, model, dimensions}` pointer. Its PRESENCE
     * opts the tenant into active-space read filtering; absence (null/[]) is legacy single-space
     * mode, byte-identical to pre-ticket-06. The switch orchestrator flips this only once a backfill
     * into the target space completes, so reads never straddle two spaces.
     *
     * @param  array{provider?: string, model?: string, dimensions?: int}|null  $space
     */
    public function setEmbeddingSpace(?array $space): self
    {
        $config = $this->llm_config ?? [];

        if ($space === null || $space === []) {
            unset($config['embedding_space']);
            $this->llm_config = $config === [] ? null : $config;

            return $this;
        }

        $model = $space['model'] ?? null;
        if (! is_string($model) || $model === '') {
            throw new \InvalidArgumentException('Embedding space pointer must name a non-empty model.');
        }

        $config['embedding_space'] = [
            'provider' => is_string($space['provider'] ?? null) && $space['provider'] !== '' ? $space['provider'] : 'openai',
            'model' => $model,
            'dimensions' => (int) ($space['dimensions'] ?? 1536),
        ];
        $this->llm_config = $config;

        return $this;
    }

    /** This tenant's preferred chat model, or null when it defers to the platform default. */
    public function preferredModel(): ?string
    {
        return $this->llm_config['preferred_model'] ?? null;
    }

    /** This tenant's preferred Prism provider, or null when it defers to the model-map / platform default. */
    public function llmProvider(): ?string
    {
        return $this->llm_config['provider'] ?? null;
    }

    /**
     * Point this subscriber's finality at a doctrine publisher (e.g. a Location rolling
     * up to Corporate). Stored in the central `data` column — the single finality
     * center it rolls sign-offs up to, deliberately distinct from the many
     * `corpus_grants` it reads by reference (dealer-network B4).
     */
    public function setDoctrinePublisher(?string $publisherTenantId): self
    {
        $this->doctrine_publisher_tenant_id = $publisherTenantId;

        return $this;
    }

    /** The doctrine publisher this subscriber rolls finality up to, or null. */
    public function doctrinePublisherId(): ?string
    {
        return $this->doctrine_publisher_tenant_id;
    }

    /** Only subscribers whose finality rolls up to the given publisher. */
    public function scopeRollsUpTo(Builder $query, string $publisherTenantId): void
    {
        $query->where('data->doctrine_publisher_tenant_id', $publisherTenantId);
    }

    /**
     * The absolute, fully-qualified host a tenant is reached at — its Tenant Host
     * (see CONTEXT.md). This is the single authority for linking to a tenant —
     * consumers receive it ready-made and never reconstruct it from request context.
     *
     * It is what the workspace hop sends the user's session token to, so it is BUILT
     * ({@see TenantHost}), never copied out of a stored string, and it never throws:
     * it is read inside projections of a member's whole workspace list, where one
     * malformed legacy row must not fail the rest. A tenant with no safe host answers
     * {@see TenantHost::UNROUTABLE}, which resolves nowhere; call {@see routableHost()}
     * to tell that case apart.
     */
    public function primaryHost(): string
    {
        return $this->routableHost(TenantDomainPurpose::App) ?? TenantHost::UNROUTABLE;
    }

    /** The Hosted site's public host, or null when no safe Site Host can be built. */
    public function siteHost(): ?string
    {
        return $this->routableHost(TenantDomainPurpose::Site);
    }

    /**
     * The Tenant Host, or null when none can be built safely. In order:
     *
     *  1. the primary binding, when it is a CUSTOM domain (it has a dot) that has been VERIFIED — the binding
     *     carries a `verified_at` that is a real timestamp ({@see domainIsVerified()}). That stamp belongs to whatever proves the customer controls the name
     *     (the ADR-0025 DNS port reporting Active for a vanity host). No install carries the column yet, so today
     *     no custom domain is honoured anywhere; an unverified one is skipped, never linked.
     *  2. the primary binding, when it is a single label, as `{label}.{central domain}`;
     *  3. the slug, as `{slug}.{central domain}`.
     *
     * A dotted SLUG is never a custom domain. That was the defect this replaces: `CreateTenantDomain` binds the
     * slug itself, and this method used any binding containing a dot as-is — so a broker-chosen slug
     * `brk-x.evil.example` linked to that host, and `brk-x@evil.example` to `evil.example`.
     */
    public function routableHost(TenantDomainPurpose $purpose = TenantDomainPurpose::App): ?string
    {
        $forPurpose = $this->domains->filter(fn (Model $domain): bool =>
            // Rows from before domain purposes were introduced are app domains.
            (($domain->getAttributes()['purpose'] ?? TenantDomainPurpose::App->value) === $purpose->value)
        );

        $binding = $forPurpose->firstWhere('is_primary', true) ?? $forPurpose->first();

        $declared = $binding === null ? '' : (string) $binding->domain;

        if (str_contains($declared, '.')) {
            // Site bindings are stored as their complete wildcard host (for example
            // acme.site.example.com), not as the app wildcard's tenant label. This keeps the
            // globally-unique domains.domain key while allowing the same tenant label on both
            // surfaces. Only the configured Site Host wildcard is trusted without a vanity
            // domain verification stamp.
            if ($purpose === TenantDomainPurpose::Site) {
                $siteCentral = $this->siteCentralDomain();
                $siteSuffix = '.'.$siteCentral;
                $siteLabel = str_ends_with(strtolower($declared), $siteSuffix)
                    ? substr($declared, 0, -strlen($siteSuffix))
                    : '';

                if (TenantHost::isLabel($siteLabel)) {
                    return strtolower($declared);
                }
            }

            if ($this->domainIsVerified($binding) && ($custom = TenantHost::customDomain($declared)) !== null) {
                return $custom;
            }

            $declared = '';
        }

        $central = $purpose === TenantDomainPurpose::Site ? $this->siteCentralDomain() : $this->centralDomain();

        foreach ([$declared, (string) $this->slug] as $label) {
            if ($label !== '' && ($host = TenantHost::subdomain($label, $central)) !== null) {
                return $host;
            }
        }

        return null;
    }

    /** The Site Host's wildcard sibling to the app wildcard (`site.example.com`). */
    protected function siteCentralDomain(): string
    {
        $appDomain = $this->centralDomain();
        $root = str_starts_with($appDomain, 'app.') ? substr($appDomain, 4) : $appDomain;

        return 'site.'.$root;
    }

    /**
     * Whether a binding carries a verification stamp — a REAL moment, not merely a value that is not null. Read off
     * the raw attributes, so an install whose `domains` table has no `verified_at` column (all of them, today)
     * answers "unverified" rather than tripping a missing-attribute guard.
     *
     * Accepted: a {@see DateTimeInterface}, or a timestamp as a database hands one back (`2026-10-19 12:00:00`, with
     * optional fractional seconds and an offset, or the ISO 8601 `T` form) that is a date on the calendar. Everything
     * else is unverified — `''`, `0`, `'0'`, `false`, `'yes'`, `'now'` (which `strtotime` would read as a moment),
     * MySQL's `0000-00-00 00:00:00` — because this answer decides whether a customer-supplied name is linked, and the
     * session token travels to it. A truthy-looking placeholder must not be able to stand in for proof.
     */
    public function domainIsVerified(Model $binding): bool
    {
        $stamp = $binding->getAttributes()['verified_at'] ?? null;

        if ($stamp instanceof DateTimeInterface) {
            return true;
        }

        return is_string($stamp)
            && preg_match(self::VERIFIED_AT, $stamp, $moment) === 1
            && checkdate((int) $moment['month'], (int) $moment['day'], (int) $moment['year']);
    }

    /**
     * The central domain matching the current environment — the one a subdomain
     * label is expanded against. Picks the configured central domain that the app
     * URL's host ends with; falls back to the first configured central domain.
     */
    protected function centralDomain(): string
    {
        $domains = config('tenancy.central_domains', []);
        $appHost = parse_url((string) config('app.url'), PHP_URL_HOST) ?? '';

        foreach ($domains as $domain) {
            if (str_ends_with($appHost, $domain)) {
                return $domain;
            }
        }

        return $domains[0] ?? $appHost;
    }

    /**
     * The email Stripe attaches to this tenant's customer — the billing owner, so invoices
     * (which Stripe requires an email to send) reach a real person. Falls back to null when
     * unset; BrokerInvoicer guards against issuing an invoice without one.
     */
    public function stripeEmail(): ?string
    {
        return $this->owner_email;
    }

    /** The tenant name Stripe shows on the customer and its invoices. */
    public function stripeName(): ?string
    {
        return $this->name;
    }

    /**
     * This tenant's optional billing account — the polymorphic `beam_billable` row a billing
     * engine (in practice laravel-beam-commerce) owns.
     *
     * The related model is resolved through the `beam.tenancy.billing_account_model` seam rather
     * than named here, and that indirection is structural, not stylistic: laravel-beam-commerce
     * REQUIRES laravel-beam-tenancy, so any commerce symbol in this package — import, class
     * constant, or FQCN string — is a dependency cycle expressed in source. The seam is the only
     * way the relation can reach a model this package must never declare.
     *
     * Unbound, it degrades to no billing account WITHOUT querying — {@see NullBillingAccount}
     * carries that guarantee itself, so it holds for eager loading as much as for a lazy read.
     * That matters because a host with no billing engine has no `beam_billable` table: "returns
     * nothing" has to mean "never asks". A configured class that isn't installed degrades
     * identically rather than fataling, since the two states are indistinguishable to a caller and
     * both mean the same thing — this deployment does not bill.
     *
     * @see NullBillingAccount
     */
    public function billingAccount(): MorphOne
    {
        $model = config('beam.tenancy.billing_account_model');

        if (! is_string($model) || ! class_exists($model)) {
            return $this->morphOne(NullBillingAccount::class, 'billable');
        }

        return $this->morphOne($model, 'billable');
    }

    public function users()
    {
        // User is app-owned (T22): resolve the configured central user model.
        return $this->belongsToMany(config('auth.providers.users.model'), 'tenant_users')
            ->withPivot('role', 'invited_at', 'accepted_at', 'removed_at')
            ->withTimestamps();
    }

    /**
     * The MACHINE identities granted entry to this tenant — sync daemons, brokers, engine consumers.
     *
     * The deliberate counterpart to {@see users()}, and the two must not be conflated. `users()` is
     * the HUMAN membership pivot, whose `role` is `owner|admin|member`
     * ({@see \Splicewire\Beam\Accounts\Enums\Role}); this is the machine axis that had been squatting
     * in that column as `role = 'service'`. A machine is not a seat: it is never invited, never
     * accepts, and must never be billed as one — which is why
     * `tenant_machine_identities` has no `accepted_at` for a per-seat meter to find.
     *
     * A `hasMany` rather than a `belongsToMany`, and that is the point: the grant is a first-class
     * row with its own surrogate key and its own model, not an unaddressable pivot. See
     * {@see TenantMachineIdentity} for why `tenant_users` having no model is the underlying defect.
     */
    public function machineIdentities(): HasMany
    {
        return $this->hasMany(TenantMachineIdentity::class, 'tenant_id');
    }

    /**
     * This tenant's live machine identity of a given kind, or null.
     *
     * The lookup that replaces `wherePivot('role', 'broker')->first()` and its siblings — the
     * pattern that only ever worked because the machine axis was borrowed into the role column.
     * Reading a kind here is reading a first-class grant, not decoding a role string.
     *
     * Revoked grants are excluded: a revoked identity is not an identity, and every caller of this
     * is asking "may this machine act", never "did it ever exist".
     *
     * ⚠️ `$kind` is NOT validated against
     * {@see \Splicewire\Beam\Tenancy\MachineIdentity\MachineIdentityKindRegistry} here, on purpose.
     * An unregistered kind simply has no rows, which is the same answer as a registered kind with no
     * grant — whereas throwing would make a lookup's success depend on provider boot order, and
     * would break exactly the cross-host case the registry is open for.
     */
    public function machineIdentityFor(string $kind): ?TenantMachineIdentity
    {
        return $this->machineIdentities()
            ->where('kind', $kind)
            ->whereNull('revoked_at')
            ->first();
    }

    // --- beam-accounts TeamContract over the app's own tables (FC-12) ------
    //
    // The platform tenant is a team over the central `tenant_users` pivot — the same
    // engine primitive as beam's `Team`, backed by the app's own UUID-keyed,
    // `removed_at`-soft-deleted table instead of beam's `memberships`. HasMembers
    // supplies members()/hasMember()/memberRole()/assignMember()/removeMember() in
    // terms of the relation + pivot columns named below; teamKey() and invitations()
    // are the tenant-specific bits. Provisioning + Syncable stay the app's private seam.

    /**
     * Seat a member: the central pivot at `$role` (HasMembers), then the tenant half, the mirror and exactly that tier's
     * role ({@see Seats\WorkspaceSeats}, launch row qitem-20261021011058-9fa6ba0e). Provisioning paths (the demo seeder,
     * a host's own) used to write only the pivot, which left the member with no tenant role.
     */
    public function assignMember(Authenticatable $user, RoleDefinition $role): void
    {
        $this->assignMemberPivot($user, $role);

        if ($user instanceof Model) {
            app(Seats\WorkspaceSeats::class)->seat($this, $user, $role->key);
        }
    }

    /** Point HasMembers at the `users` belongsToMany (not the default `members`). */
    protected function membersRelation(): string
    {
        return 'users';
    }

    /** The `tenant_users` pivot soft-marks a removed seat with `removed_at`. */
    protected function memberRemovedColumn(): ?string
    {
        return 'removed_at';
    }

    /**
     * A seat's "joined" moment is `tenant_users.accepted_at` — the stamp
     * {@see \Splicewire\Tower\Tenancy\Invitations\AcceptTenantInvitation} writes when an invitee
     * redeems their link — not the pivot row's `created_at`, which {@see HasMembers} defaults to and
     * which `users()` does not even carry in its `withPivot()` list.
     */
    public function memberJoinedColumn(): string
    {
        return 'accepted_at';
    }

    public function teamKey(): int|string
    {
        return $this->getKey();
    }

    /** Pending (unaccepted) invitations for this tenant. */
    public function invitations()
    {
        // beam-accounts' own `Invitation`, on the explicit `team_id` foreign key. There is no
        // `TenantInvitation` any more: that model existed only because `beam_invitations.team_id` was a
        // bigint FK into `beam_teams`, so a string-keyed `Tenant` could implement `TeamContract` and
        // still not be nameable by an invitation. The column is a `TeamContract` key now, so the
        // packaged model serves this case and the fork is gone.
        //
        // ⚠️ The FK went with it — a foreign key names one parent table and this column's parent is
        // whatever the host resolved. Cascade-on-tenant-delete is therefore this model's job, not the
        // database's; see the `deleting` hook.
        return $this->hasMany(Invitation::class, 'team_id')->whereNull('accepted_at');
    }

    /**
     * Replace the `tenant_invitations.tenant_id` cascade the retired table used to carry.
     *
     * ⚠️ This is the one thing lost by making `beam_invitations.team_id` a `TeamContract` key instead
     * of a foreign key, and it is replaced deliberately rather than dropped: a deleted tenant that
     * leaves pending invitations behind leaves live bearer tokens naming a workspace that no longer
     * exists. Every OTHER read is already safe — `invitations()` and the resource `scope` both filter
     * by the current team — so this is about the rows, not about the reads.
     *
     * Unfiltered by `accepted_at` on purpose, unlike the relation above: the accepted ones are the
     * historical rows, and the FK deleted those too.
     */
    protected static function booted(): void
    {
        static::deleting(function (self $tenant): void {
            Invitation::query()->where('team_id', (string) $tenant->getKey())->delete();
        });
    }

    /**
     * Attach (or re-attach) a central user as this tenant's owner: update the
     * owner_email, attach the `owner` pivot, and upsert the in-schema TenantUser
     * with the Admin role. Idempotent. Shared by the SyncOwner provisioning job
     * and the admin "assign owner" endpoint.
     */
    public function assignOwner(Authenticatable $owner): void
    {
        $this->owner_email = $owner->email;
        $this->save();

        $this->users()->syncWithoutDetaching([
            $owner->id => [
                'role' => Role::Owner->value,
                'accepted_at' => now(),
            ],
        ]);

        $this->run(function () use ($owner) {
            $tenantUser = TenantUser::updateOrCreate(
                ['id' => $owner->id],
                [
                    'name' => $owner->name,
                    'email' => $owner->email,
                    'password' => $owner->password,
                ]
            );

            $tenantUser->assignRole('Admin');
            // The tier role's default permissions (analytics-area 16): Admin holds analytics.view on every host.
            app(Seats\SeatRolePermissions::class)->ensure('Admin');
        });
    }
}
