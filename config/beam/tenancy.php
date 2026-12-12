<?php

// Fail loud on the retired name; it is never a fallback for the new topology owner.
if (Illuminate\Support\Env::getRepository()->has('TOWER_TENANCY_TOPOLOGY')) {
    throw new InvalidArgumentException('Please rename TOWER_TENANCY_TOPOLOGY to BEAM_TENANCY_TOPOLOGY and rebuild the config cache before booting.');
}

return [
    // One install names its tenant one way; validated at boot by TenantTopology.
    'topology' => env('BEAM_TENANCY_TOPOLOGY', 'host'),

    /*
     * Bind `tenancy.tenant_model` to beam-tenancy's own Tenant when the host has not chosen one.
     *
     * beam-tenancy publishes a RICH `tenants` schema — `create_tenants_table.php.stub` declares a
     * NOT NULL `name`, a unique `slug` and `parent_tenant_id` — and ONLY this package's Tenant
     * lists those in `getCustomColumns()`. Stancl's model lists `['id']` alone, so its
     * `HasDataColumn` trait silently redirects every other attribute into the `data` JSON and the
     * NOT NULL `name` column is never written:
     *
     *   insert into "tenants" ("id", "data", …) values (beam_demo, {"name":"Beam Demo",…})
     *   → SQLSTATE[23502]: null value in column "name" violates not-null constraint
     *
     * That is this package's OWN DemoTenantSeeder failing against this package's OWN migration —
     * measured 2026-08-30 at `~/Herd/tower`, where it had been failing on every seed run behind
     * `beam:seed`'s then-unconditional exit 0. Of the three hosts installing beam-tenancy, the only
     * one that worked was the one that had hand-written the binding.
     *
     * Applied in `packageBooted()` and ONLY when the value is still stancl's own default — a host
     * that names any other model keeps it, last-writer-wins, exactly like the morph alias below.
     * Set false to opt out entirely and own the binding yourself.
     */
    'bind_tenant_model' => env('BEAM_TENANCY_BIND_TENANT_MODEL', true),

    /*
     * The tenant role each workspace membership tier holds (Seats\WorkspaceSeats): seating a member, on invitation
     * acceptance or a tier change, gives their tenant mirror exactly this role and removes the other mapped ones. A tier
     * not named here (`service`, machine identities) is never touched. Defaults to the flagship's map.
     */
    'seat_roles' => [
        'owner' => 'Admin',
        'admin' => 'Admin',
        'member' => 'User',
    ],

    /*
     * The permissions each tier role holds by default (Seats\SeatRolePermissions; analytics-area 16, owner ruling
     * 2026-11-10): a workspace's owner and admin seats hold the tenant `Admin` role, and Admin holds `analytics.view`, so
     * they open the Analytics section on every host. The role stays the host's; this only adds a missing grant, when
     * tenancy seats into the role and through the shared back-fill migration. Add-only. Set [] to opt out.
     * Admin also holds `billing.view` (launch ticket 41, owner ruling 2026-11-12: "in the tenant realm an owner basically is
     * an admin accessing that space"): a workspace's owner and admin seats open billing. TENANT realm only: this map names
     * the tenant tier role, and no operator/central role is granted here. billing.view has NO back-fill migration: seats
     * carry it from seating on; roles that already hold seats get it from a later seed run of this map.
     */
    'seat_role_permissions' => [
        'Admin' => ['analytics.view', 'billing.view'],
    ],

    /*
     * End tenancy when a web request terminates, so the next request in the same process starts in
     * central context.
     *
     * ⚠️ Turning this OFF is only safe under request-per-process PHP, where the process dies with the
     * request and takes the connection with it. Under Octane/FrankenPHP the worker's connection
     * outlives the request, and the next request inherits the previous tenant's `search_path` —
     * resolving SILENTLY against another tenant's rows, because the schema manager sets
     * `search_path = "$tenant,public"` and the wrong schema still satisfies every query.
     *
     * A host that manages the lifecycle itself may set this false; a host running a persistent worker
     * must not.
     */
    'end_on_terminate' => env('BEAM_TENANCY_END_ON_TERMINATE', true),

    /*
     * SYNTHETIC TENANTS IN REPORTING — the toggle `Tenant::reportable()` reads.
     *
     * A Synthetic Tenant (`Tenant::markSynthetic()`) is included everywhere by default, so a demo or pre-launch install
     * reads like one with customers. Financial-truth reads go through `Tenant::reportable()`, which drops synthetic
     * tenants only while `SyntheticReporting::excludes()` is true.
     *
     * `exclude_from_reporting` is the deploy-time answer. An operator overrides it at runtime, with no redeploy, on the
     * OPERATOR tier of beam's Override Ladder (config-sections 09: a live key of the `beam.tenancy.synthetic` section):
     * through the Config area, the `tenants/synthetic-reporting` operation or `splicewire:beam:tenancy:synthetic-reporting`.
     * Every flip, from any of them, is logged to the central activity trail. Clearing the override puts this default back.
     *
     * `cache_store` names the store the RETIRED cache override lived in (null: the default store). A value an older
     * release left there is honoured read-only until the first operator-tier publish of the section, which removes it.
     *
     * The env name matches the flagship's older `config/synthetic.php`, so a host that already sets it keeps its value.
     */
    'synthetic' => [
        'exclude_from_reporting' => (bool) env('SYNTHETIC_EXCLUDE_FROM_REPORTING', false),
        'cache_store' => env('BEAM_TENANCY_SYNTHETIC_CACHE_STORE'),
    ],

    /*
     * CONFIG OVERRIDES: the tenant tier's CUTOVER from legacy `tenants.data` (config-sections ticket 09).
     *
     * `legacy_data` names the tenant data a host used to map into config (stancl's `TenantConfig`, beam-tenancy's
     * `TenantModelCatalog`): a `tenants.data` path (dot notation) => ['root' => <a registered config section root>,
     * 'pointer' => <a JSON pointer in it>], with 'entries' => true for a map whose entries each become an override. A
     * map declared `merge: Extend` (a catalog) needs 'entries' => true: one `set` of the whole map collides with the
     * platform's entries and is always dropped.
     * Until `splicewire:beam:tenancy:import-config-overrides` copies them into tenant-tier rows and marks the tenant
     * imported, TenantDataOverrideSource lays them in the tenant hop wherever the tenant has no published entry; from
     * then on it lays nothing for that tenant. Empty: no cutover.
     * The IMPORTED marker is per TENANT, not per key (review S-b): a key added here later is laid for no tenant the import
     * already marked. Any change to `legacy_data` needs an import run when the host's cutover plan says so; a host whose
     * legacy writers still write `tenants.data` must move them to tenant-tier rows first (an imported tenant ignores
     * `tenants.data`).
     */
    'config_overrides' => [
        'legacy_data' => [],
    ],

    'system_tenant' => [
        'slug' => env('SPLICEWIRE_SYSTEM_TENANT_SLUG', 'system'),
        'name' => 'System',
        'role' => 'system',
    ],

    /*
     * MACHINE IDENTITIES — the axis that used to squat in `tenant_users.role` as `service`.
     *
     * A machine (a sync daemon, a broker, an engine consumer) is not a team member. It is never
     * invited, never accepts, and must never be billed as a seat. `tenant_users.role` is a HUMAN
     * vocabulary — `owner|admin|member`, `Splicewire\Beam\Accounts\Enums\Role` — so a `service` value
     * sitting in it was a category error with real consequences: `Tenant::memberRole()` raises a
     * ValueError on it, and nothing anywhere could tell a program's grant from a person's seat.
     *
     * Machines now get their own relation, `tenant_machine_identities`, which deliberately carries no
     * `role` and no `accepted_at`. That second absence is load-bearing: beam-commerce's per-seat
     * meter counts seats by filtering on `accepted_at`, so a table without the column cannot be
     * billed by it. Billing exclusion is structural rather than a filter someone has to remember.
     */
    'machine_identity' => [
        /*
         * The HOST's own machine-identity kinds, merged into
         * `MachineIdentityKindRegistry` (root `beam.tenancy.machine-identity.kinds`) by a popcorn
         * ConfigRegistrar at boot.
         *
         * An OPEN registry rather than an enum, because a closed vocabulary here would rebuild the
         * exact ceiling this whole change removes — tower could not add `broker` without editing this
         * package, and a host could not add its own kind at all. So the tiers that own kinds ship
         * them: beam-tenancy registers `sync` and `system` from its provider, tower registers
         * `broker` from its, and a host declares whatever it runs right here.
         *
         * Keys are bare (`courier`, `warehouse-feed`); values are
         * `Splicewire\Beam\Tenancy\MachineIdentity\MachineIdentityKind` instances. A key declared
         * here SUPERSEDES a package's registration of the same key, which is the correct precedence:
         * the host is the last writer and wins.
         *
         * EMPTY is the normal default, not an unconfigured state — a host that runs no machines of
         * its own declares nothing and the registry holds only the two beam-tenancy ships.
         *
         * ⚠️ A `MachineIdentityKind` carries an `abilities` slot that is currently EMPTY on every
         * kind this package ships, pending a measurement pass. Empty means UNMEASURED, not
         * "denies everything", and nothing reads it yet. Do not populate it with guessed ability
         * strings — an invented value that nothing enforces reads as a decision and will be trusted.
         */
        'kinds' => [],
    ],

    /*
     * The demo TENANT — the tenancy-side counterpart to beam-accounts' demo TEAM.
     *
     * beam-accounts seats its role-differentiated demo roster (demo-owner / demo-admin /
     * demo-member) on a beam-accounts `Team`. Nothing seats them on a *tenant*, so an estate
     * with a full demo roster still had zero role-differentiated `tenant_users` seats — every
     * seat belonged to a root account, and no test could obtain "an ordinary tenant member
     * holding no central permissions". `DemoTenantSeeder` closes that: it reaches DOWN into
     * beam-accounts' roster (beam-tenancy requires beam-accounts, never the reverse) and seats
     * it on a tenant of its own.
     *
     * The seeder's step is a `demo` step: which environment runs it is the Seeding Scenario's
     * choice (beam's config/beam/seed.php). `local` includes demo; an environment without a
     * scenario of its name gets `baseline`, which does not. `seed_tenant` is only the host's
     * opt-out, as `beam.accounts.demo.seed_users` is: false keeps the step off under every
     * scenario; null (the default) and true leave it to the scenario.
     *
     * The tenant is DEDICATED (its own id/slug), not an existing one. Two reasons, both
     * measured: an existing tenant may already carry seats whose `role` is outside the
     * `Role` enum (`service` rows exist in the wild, and `memberRole()` raises a `ValueError`
     * on them), and hosts keep some tenants' role grants in a per-tenant `model_has_roles`
     * that nothing reads. A tenant this seeder owns end-to-end has neither problem.
     */
    'demo' => [
        'seed_tenant' => env('BEAM_TENANCY_SEED_DEMO_TENANT'),

        'tenant' => [
            // NOT `demo` — that slug is already taken by hand-made tenants in the estate, and
            // the point of this one is that the seeder owns every seat on it.
            //
            // UNDERSCORE, not a hyphen. The tenant id is not just an id: stancl derives the
            // tenant's storage name from it (`tenancy.database.prefix` . id), so this slug
            // becomes a Postgres SCHEMA name — and it is spliced into a `search_path`, a
            // Redis `prefix_base`, and a search-index name besides. `tenant_beam-demo` is not
            // a legal bare Postgres identifier and survives only as long as every consumer
            // remembers to quote it; `tenant_beam_demo` needs nobody to remember anything, and
            // matches every id already in the estate (`system`, `demo`, `entreport`), all of
            // which are single bare words. {@see DemoTenantSeeder::slug()} rejects anything
            // outside `[a-z0-9_]` rather than let a hyphen back in through env.
            'slug' => env('BEAM_TENANCY_DEMO_TENANT_SLUG', 'beam_demo'),
            'name' => 'Beam Demo',

            /*
             * Whether the seeder PROVISIONS the tenant's storage (create the schema, migrate it)
             * rather than leaving a central row pointing at a database that does not exist.
             *
             * On by default, and it is the fix for a real defect: the first cut of this seeder
             * created the tenant row and stopped. At the flagship the host's own `TenantCreated`
             * pipeline is `shouldBeQueued(true)` against a redis queue with no worker running, so
             * nothing provisioned it — the row landed with no `tenancy_db_name` and no schema, and
             * `$tenant->run(...)` threw `Database tenant_beam-demo does not exist.` A tenant that
             * throws on connect is a landmine for every `Tenant::all()` sweep in the estate: the
             * loop ABORTS on it, and the partial list it leaves behind reads like a complete one.
             *
             * Set false only on a host that provisions demo tenants some other way and wants the
             * seeder to stop at central seats. It is not a way to opt out of the storage — it is a
             * statement that something else owns it.
             */
            'provision' => env('BEAM_TENANCY_DEMO_TENANT_PROVISION', true),
        ],
    ],

    /*
     * The package's CENTRAL tenancy substrate migrations
     * (tenants/domains/tenant_users + tenant-row ALTERs) are
     * PUBLISH-ONLY .stub files, registered via spatie/laravel-package-tools'
     * `->hasMigrations([...])` under the `beam-tenancy-migrations` tag
     * (`vendor:publish --tag=beam-tenancy-migrations`), which re-stamps them to the
     * install moment; the host's `migrate` pass then runs the copies. No
     * `register_migrations` knob — a host that owns the substrate itself simply
     * doesn't publish the tag.
     */

    /*
     * The model `Tenant::billingAccount()` resolves its polymorphic `beam_billable` row from —
     * in practice `laravel-beam-commerce`'s billing-account model, which this package cannot
     * name. beam-commerce REQUIRES beam-tenancy, so a tenancy-side reference to a commerce class
     * closes a dependency cycle; the seam is how the relation reaches a model it must never
     * declare. Mirrors `beam.accounts.tokens.model`.
     *
     * Null (the default) is a real, supported state, not an unconfigured one: multi-tenancy is
     * optional to billing and billing is optional to multi-tenancy, so a host with no billing
     * engine leaves this unbound and the relation degrades to no billing account. It never runs
     * SQL in that state — see NullBillingAccount — because such a host has no `beam_billable`
     * table to query. A class name that isn't installed degrades the same way.
     */
    'billing_account_model' => null,

    /*
     * The contract a tenant model-catalog entry's `provider` must implement to be offered as a
     * usable model (see `Tenant::assertUsableModelEntry()`). Owned upward — today tower's
     * `ProvidesChatCompletions` — so it is named by STRING here rather than imported: a default
     * value is not a dependency, and beam-tenancy still requires nothing from tower.
     *
     * This is a seam because the FQN moves. It was previously hardcoded to
     * `App\Contracts\ProvidesChatCompletions`; when the contract moved into tower, `class_exists()`
     * went false and the guard rejected EVERY catalog entry instead of validating them. A config key
     * makes the next relocation a one-line edit in a host that has already moved.
     *
     * When the named interface isn't installed at all, the guard skips the interface check (there is
     * nothing to check against) but still requires `provider` to name a class that exists.
     */
    'model_provider_contract' => 'Splicewire\\Tower\\Contracts\\ProvidesChatCompletions',

    /*
     * The Isolated Database provisioning destination (tenant-database-upsell ticket 02/04):
     * a dedicated Laravel Cloud Serverless Postgres cluster per tenant, used purely as an
     * external managed-Postgres vendor. The API token is org-scoped, not app-specific — it's
     * shared with `rushing/splicewire-beam-runbook`'s laravel-cloud-provisioning app-deploy
     * pilot (ticket 05's decision; revisit splitting into a dedicated token before production).
     */
    'isolated_database' => [
        'cloud_binary' => env('LARAVEL_CLOUD_CLI_BIN', 'cloud'),
        // Live migration's data-copy step (ticket 04) shells out to these directly — not on
        // PATH on every box (this dev machine only ships `psql` on PATH via Herd).
        'pg_dump_bin' => env('PG_DUMP_BIN', 'pg_dump'),
        'psql_bin' => env('PSQL_BIN', 'psql'),
        'api_token' => env('LARAVEL_CLOUD_API_TOKEN'),
        'region' => env('LARAVEL_CLOUD_DB_REGION', 'us-east-1'),
        'cluster_type' => env('LARAVEL_CLOUD_DB_TYPE', 'neon_serverless_postgres_18'),
        // Extensions today's schema tenants borrow from `public` via search_path (ticket 01's
        // finding) that a fresh isolated database needs installed directly.
        'extensions' => ['vector', 'fuzzystrmatch'],
        // A dedicated HOME so the CLI's own config-file auth (its only auth path) never
        // touches a real developer's `~/.config/cloud/config.json`.
        'cli_home' => storage_path('app/laravel-cloud-cli'),
    ],

    /*
     * The replacement managed provisioning destination (tenant-database-upsell ticket 16):
     * Laravel Cloud is retired for new provisioning (`isolated_database` above stays frozen,
     * entreport only) — a public-IP, Authorized-Networks-allowlisted GCP Cloud SQL instance
     * is the new default. Driven through laravel-beam-provision's real TofuApplyDispatcher
     * apply pipeline, with a keyless Workload Identity Federation credential (no static GCP
     * key anywhere — see GcpCloudSqlDestination's own docblock).
     */
    'gcp_cloud_sql' => [
        'project' => env('GCP_PROJECT', 'splicewire'),
        'region' => env('GCP_REGION', 'us-central1'),

        // The SA GcpCloudSqlDestination impersonates via Workload Identity Federation — must
        // grant the WIF principal `roles/iam.serviceAccountTokenCreator` (ticket 16 task 5).
        // Reuses the SAME `beam-provision` SA the sibling CloudRunDestination already
        // impersonates (gcp-cloud-run-provisioning ticket 02) — one identity, least-privilege
        // roles for both consumers, not a second SA to provision and track.
        'service_account_email' => env('GCP_BEAM_PROVISION_SERVICE_ACCOUNT', 'beam-provision@splicewire.iam.gserviceaccount.com'),

        // The full Workload Identity Federation provider resource name
        // (//iam.googleapis.com/projects/{num}/locations/global/workloadIdentityPools/{pool}/providers/{provider}) —
        // null until ticket 16 tasks 3/4 actually provision the pool (blocked on splicewire-app
        // going live on a real public domain the provider's issuer check can reach).
        'workload_identity_provider' => env('GCP_WORKLOAD_IDENTITY_PROVIDER'),

        // Cloud SQL's Authorized Networks IP allowlist — the network-boundary replacement for
        // private-IP isolation (ticket 09's flagged gap: Laravel Cloud had no IP-allowlist
        // option at any tier; this is a strictly stronger posture). Empty by default —
        // reachable from nowhere until an entry is added, never open-by-default. JSON-encoded
        // list of {name, cidr} via env, e.g. '[{"name":"plesk2","cidr":"203.0.113.5/32"}]'.
        'authorized_networks' => json_decode((string) env('GCP_CLOUD_SQL_AUTHORIZED_NETWORKS', '[]'), true) ?: [],

        // Same extension list every destination installs (ticket 01's finding) — kept
        // independently configurable per destination rather than shared with
        // `isolated_database` above, matching that block's own precedent.
        'extensions' => ['vector', 'fuzzystrmatch'],
    ],

    /*
     * POOLED STORAGE (pooled-storage ticket 04) — the third storage state, below schema-per-tenant:
     * many tenants in one shared schema, rows kept apart by Postgres row-level security keyed on a
     * session setting the connection applies on connect. The tenant's rows carry a discriminator
     * column the DATABASE fills (`DEFAULT current_setting(...)`) — package models never name it.
     * `Tenant::storage()` derives the state from the tenant's markers; nothing here is read for that.
     * The privilege boundary is a dedicated non-owner role, not a setting (prior art: stancl/tenancy
     * v4's Postgres RLS). Readers: `Provisioning\DecideStorage` (this ticket) and the hybrid
     * manager's pooled branch plus `pools:migrate` (ticket 05).
     */
    'pooled' => [
        // `schema_prefix` . the tenant's `pool` marker = the pool's schema name (`pool_default`).
        'schema_prefix' => env('BEAM_TENANCY_POOL_PREFIX', 'pool_'),

        // The pool a new pooled tenant lands in when nothing names another.
        'default_pool' => env('BEAM_TENANCY_DEFAULT_POOL', 'default'),

        // A tenant with no `requested_storage` and no resolver answer: pooled (true) or its own schema
        // (false — the historical default, kept so upgrading this package changes nobody's
        // provisioning). The flagship's own choice is an ADR there, not a default here.
        'default_for_new_tenants' => (bool) env('BEAM_TENANCY_POOL_NEW_TENANTS', false),

        // Class-string implementing `Contracts\ResolvesTenantStorage`, or null. The commerce-facing
        // seam: a tier that knows plans binds one; this package cannot name a Plan (beam-commerce
        // requires beam-tenancy — the same cycle `billing_account_model` above avoids).
        'storage_resolver' => null,

        // The dedicated NON-OWNER Postgres role pooled tenant connections authenticate as. The owner
        // role runs pool migrations and is not subject to the policy unless `force_rls` is on. Null
        // until a host provisions the role (ticket 07); the hybrid manager fails loud rather than
        // connect a pooled tenant as the owner.
        'rls_user' => [
            'username' => env('BEAM_TENANCY_RLS_USERNAME'),
            'password' => env('BEAM_TENANCY_RLS_PASSWORD'),
        ],

        // `FORCE ROW LEVEL SECURITY` — makes the OWNER subject to the policy too, so the owner then
        // needs `BYPASSRLS` to migrate. Managed Postgres (Cloud SQL) grants no superuser and so cannot
        // grant it; off by default for that reason, on where the owner can hold it.
        'force_rls' => (bool) env('BEAM_TENANCY_FORCE_RLS', false),

        // Grant the non-owner role the same DML on the central `public` schema that a schema tenant's
        // connection already has (it authenticates as the owner). A tenant frame reaches central-only tables
        // through the `"<schema>,public"` search_path — `tenant_users`, `plans`, `lunar_products` — and
        // without this every such read in a POOLED frame is `permission denied` (measured 2026-09-13). RLS
        // scopes the pool's rows; it never scoped central tables for any tenant. Applied by pools:migrate on
        // the central server only (a pool on another server has no central `public` behind it).
        'central_access' => (bool) env('BEAM_TENANCY_POOL_CENTRAL_ACCESS', true),

        // The namespaced Postgres setting the policy keys on. Must carry a dot.
        'session_setting' => env('BEAM_TENANCY_RLS_SETTING', 'app.tenant_id'),

        // Pools on other database servers (pooled-storage ticket 13). A pool not listed here lives on the
        // central connection. `connection` names a pgsql connection in `database.connections` — the OWNER
        // for that server (runs pool migrations and grants); `rls_user` optionally overrides the non-owner
        // role above for that pool. Tenants store only the connection name (`tenancy_db_connection`),
        // never credentials. Move a tenant between pools with `pools:move`.
        //   'eu1' => ['connection' => 'pool_eu1', 'rls_user' => ['username' => env('POOL_EU1_RLS_USERNAME'), 'password' => env('POOL_EU1_RLS_PASSWORD')]],
        'pools' => [],

        // Opt-in (pooled-storage ticket 10): whether `pools:direct-access` may issue or revoke a
        // per-tenant login role at all — a role whose OWN `ALTER ROLE ... SET` binds the session
        // setting, so a direct connection (a BI tool, psql) as it sees exactly that tenant's rows
        // with no application in the path. Off by default: a role per pooled tenant is a real
        // credential surface a host opts into, not a default every pooled tenant carries.
        'direct_access_roles' => (bool) env('BEAM_TENANCY_DIRECT_ACCESS_ROLES', false),
    ],

    // ── Host wiring this package ships by default (host-binding-seam ticket 02, ADR-0003) ────────
    // Before these, the stancl event map and tenant-route mounting existed only as a 299-line
    // hand-copy in the flagship's TenancyServiceProvider — so a fresh starter's tenants had no
    // provisioning pipeline subscriber at all. Both keys are escape hatches for a host that
    // hand-wires its own copy (standwell does, with app-local step classes): set false there
    // instead of double-dispatching. The package harness also sets both false — a testbench app is
    // not a stancl host.
    'wire_stancl_events' => (bool) env('BEAM_TENANCY_WIRE_STANCL_EVENTS', true),
    'wire_host_routing' => (bool) env('BEAM_TENANCY_WIRE_HOST_ROUTING', true),

    // The provisioning pipeline name the TenantCreated listener resolves from the step registry —
    // AT FIRE TIME, so tower's boot-phase registration and any Supersede override are always seen.
    // No pipeline registered under this name → the listener no-ops (this package ships no default
    // pipeline; the tier that owns the step classes registers them).
    'provisioning' => [
        'pipeline' => env('BEAM_TENANCY_PROVISIONING_PIPELINE', 'default'),
    ],

    // The saloon-kernel tenancy bridge (ADR-0004): where the kernel transport contract is loaded,
    // this package plain-binds its TenancyContextBridge over the transport's Null default — dropping
    // tenant context across a nested kernel dispatch is a defect, not a default, on a tenancy host.
    // Set false to get the Null behavior back.
    'bind_kernel_context_bridge' => (bool) env('BEAM_TENANCY_BIND_KERNEL_CONTEXT_BRIDGE', true),
];
