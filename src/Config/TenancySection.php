<?php

namespace Splicewire\Beam\Tenancy\Config;

use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\Title;
use Splicewire\Beam\Config\Attributes\ConfigKey;
use Splicewire\Beam\Config\Attributes\ConfigRoot;
use Splicewire\Beam\Config\ConfigSection;

/**
 * The Config Section for the beam-tenancy package's published settings.
 */
#[ConfigRoot(root: 'beam.tenancy', title: 'Tenancy', description: 'Controls tenant identity, seat roles, storage, provisioning, and tenant lifecycle behavior.')]
class TenancySection extends ConfigSection
{
    public function __construct(
        #[Title('Workspace addressing'), Description('How a request names its workspace: host (each workspace has its own subdomain; the default), path (/w/{workspace} in the address, for sites without wildcard DNS) or sole (this installation has exactly one workspace).'), ConfigKey(env: 'BEAM_TENANCY_TOPOLOGY')]
        public string $topology,
        #[Title('Bind tenant model'), Description('Use the package\'s own Tenant model for tenancy when the host has not configured one.'), ConfigKey(env: 'BEAM_TENANCY_BIND_TENANT_MODEL')]
        public bool|string $bind_tenant_model,
        #[Title('Seat roles'), Description('Which tenant role each workspace membership tier receives. Seating a member grants this role and removes the other mapped roles.'), ConfigKey]
        public TenancySeatRolesConfig $seat_roles,
        #[Title('Seat role permissions'), Description('The permissions each tier role grants by default, such as Admin granting access to the Analytics section.'), ConfigKey]
        public TenancySeatRolePermissionsConfig $seat_role_permissions,
        #[Title('End on terminate'), Description('Leave tenant context after each web request finishes, so the next request in the same worker starts in central context.'), ConfigKey(env: 'BEAM_TENANCY_END_ON_TERMINATE')]
        public bool|string $end_on_terminate,
        #[Title('Config overrides'), Description('Maps legacy tenant data onto config section overrides until each tenant is imported into tenant-tier overrides.'), ConfigKey]
        public TenancyConfigOverridesConfig $config_overrides,
        #[Title('System tenant'), Description('Identity and role assigned to the package-managed system tenant.'), ConfigKey]
        public TenancySystemTenantConfig $system_tenant,
        #[Title('Machine identity'), Description('Programs that act inside a tenant, such as sync daemons. They are kept apart from members, so they hold no seat and are never billed as one.'), ConfigKey]
        public TenancyMachineIdentityConfig $machine_identity,
        #[Title('Demo'), Description('The demo tenant that the seeder creates and owns for demonstrations.'), ConfigKey]
        public TenancyDemoConfig $demo,
        #[Title('Billing account model'), Description('Optional class implementing the tenant billing-account model seam; null leaves billing account lookup unbound.'), ConfigKey]
        public ?string $billing_account_model,
        #[Title('Model provider contract'), Description('The interface a model catalog entry\'s provider must implement before tenants can use that model.'), ConfigKey]
        public string $model_provider_contract,
        #[Title('Isolated database'), Description('The Laravel Cloud destination that gives a tenant its own managed Postgres database. Kept for existing tenants only.'), ConfigKey]
        public TenancyIsolatedDatabaseConfig $isolated_database,
        #[Title('GCP Cloud SQL'), Description('The default managed destination for tenants on their own database: a Cloud SQL instance reachable only from allowlisted networks.'), ConfigKey]
        public TenancyGcpCloudSqlConfig $gcp_cloud_sql,
        #[Title('Pooled'), Description('Pooled storage, where many tenants share one schema and Postgres row-level security keeps their rows apart.'), ConfigKey]
        public TenancyPooledConfig $pooled,
        #[Title('Wire stancl events'), Description('Whether this package wires stancl tenancy lifecycle events; disable when the host provides its own wiring.'), ConfigKey(env: 'BEAM_TENANCY_WIRE_STANCL_EVENTS')]
        public bool $wire_stancl_events,
        #[Title('Wire host routing'), Description('Whether this package mounts its tenant-aware host routes; disable when the host provides its own routing.'), ConfigKey(env: 'BEAM_TENANCY_WIRE_HOST_ROUTING')]
        public bool $wire_host_routing,
        #[Title('Provisioning'), Description('Which provisioning pipeline runs when a tenant is created. The name is resolved when the pipeline runs, so later registrations and overrides apply.'), ConfigKey]
        public TenancyProvisioningConfig $provisioning,
        #[Title('Bind kernel context bridge'), Description('Whether to bind the tenancy context bridge for nested kernel dispatches; false restores the transport null bridge.'), ConfigKey(env: 'BEAM_TENANCY_BIND_KERNEL_CONTEXT_BRIDGE')]
        public bool $bind_kernel_context_bridge,
    ) {
    }
}
