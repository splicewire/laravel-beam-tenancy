<?php

namespace Splicewire\Beam\Tenancy\Config;

use Schemastud\DataSchemas\Attributes\ArrayItems;
use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\Title;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Splicewire\Beam\Config\Attributes\ConfigKey;

/**
 * `beam.tenancy /gcp_cloud_sql` (generated with {@see TenancySection}).
 */
class TenancyGcpCloudSqlConfig extends Data
{
    public function __construct(
        #[Title('Project'), Description('Google Cloud project ID where the Cloud SQL instance is created.'), ConfigKey(env: 'GCP_PROJECT')]
        public string $project,
        #[Title('Region'), Description('Google Cloud region where the Cloud SQL instance is created.'), ConfigKey(env: 'GCP_REGION')]
        public string $region,
        #[Title('Service account email'), Description('The Google service account that provisioning impersonates. The workload identity principal must be allowed to create tokens for it.'), ConfigKey(env: 'GCP_BEAM_PROVISION_SERVICE_ACCOUNT')]
        public string $service_account_email,
        #[Title('Workload identity provider'), Description('Full Workload Identity Federation provider resource name; null until the host provisions the identity pool.'), ConfigKey(env: 'GCP_WORKLOAD_IDENTITY_PROVIDER')]
        public ?string $workload_identity_provider,
        #[Title('Authorized networks'), Description('The IP ranges allowed to connect to each Cloud SQL instance. Connections from anywhere else are refused.'), ConfigKey(env: 'GCP_CLOUD_SQL_AUTHORIZED_NETWORKS'), DataCollectionOf(TenancyAuthorizedNetworkConfig::class)]
        public array $authorized_networks,
        #[Title('Extensions'), Description('Postgres extensions installed in each new Cloud SQL database.'), ConfigKey, ArrayItems('string')]
        public array $extensions,
    ) {
    }
}
