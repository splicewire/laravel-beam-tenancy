<?php

use Schemastud\DataSchemas\Migration\AcceptanceGate;
use Splicewire\Beam\Config\ConfigFileScanner;
use Splicewire\Beam\Config\ConfigSectionCoverage;
use Splicewire\Beam\Config\ConfigSectionDeclarations;
use Splicewire\Beam\Config\ConfigSectionReader;
use Splicewire\Beam\Config\ConfigSectionRegistry;
use Splicewire\Beam\Config\ConfigSectionSchema;
use Splicewire\Beam\Data\Config\ConfigPinsData;
use Splicewire\Beam\Enums\ConfigEffect;
use Splicewire\Beam\Enums\ConfigTier;
use Splicewire\Beam\Tenancy\Config\TenancySection;
use Splicewire\Beam\Tenancy\Synthetic\SyntheticReportingSection;

/** @return array<string, mixed> values shipped under beam.tenancy */
function shippedTenancySection(): array
{
    return require __DIR__.'/../../config/beam/tenancy.php';
}

it('registers the tenancy section for its package root', function () {
    $registered = app(ConfigSectionRegistry::class)->get('beam.tenancy');

    expect($registered)->not->toBeNull()
        ->and($registered->section)->toBe(TenancySection::class)
        ->and($registered->owner)->toBe('splicewire/laravel-beam-tenancy');
});

it('covers every shipped key without drafts', function () {
    // The child root beam.tenancy.synthetic owns its own subtree; core strips it from the parent's defaults the same
    // way the coverage audit does (config-sections 13 unit 2).
    $parentOnly = app(ConfigSectionRegistry::class)->withoutRootsBelow('beam.tenancy', shippedTenancySection());

    expect($parentOnly)->not->toHaveKey('synthetic')
        ->and(ConfigSectionCoverage::uncovered(TenancySection::class, $parentOnly))->toBe([])
        ->and(ConfigSectionCoverage::drafts(TenancySection::class))->toBe([]);
});

it('leaves the synthetic subtree to its own root', function () {
    $registry = app(ConfigSectionRegistry::class);

    expect($registry->rootsBelow('beam.tenancy'))->toBe(['beam.tenancy.synthetic'])
        ->and($registry->get('beam.tenancy.synthetic')?->section)->toBe(SyntheticReportingSection::class)
        ->and(array_map(
            fn (ReflectionParameter $p): string => $p->getName(),
            (new ReflectionMethod(TenancySection::class, '__construct'))->getParameters(),
        ))->not->toContain('synthetic');
});

it('passes the nested-root declaration check: no key above host and no map shape', function () {
    $below = app(ConfigSectionRegistry::class)->rootsBelow('beam.tenancy');

    expect(ConfigSectionDeclarations::findings(TenancySection::class, $below))->toBe([]);
});

it('reads the parent row without the child subtree or its values', function () {
    $shipped = shippedTenancySection();
    $shipped['synthetic']['exclude_from_reporting'] = true;
    config()->set('beam.tenancy', $shipped);

    $row = (new TenancyConfigSectionTestReader(
        app('config'),
        app(ConfigFileScanner::class),
        app(ConfigSectionSchema::class),
    ))->read(app(ConfigSectionRegistry::class)->get('beam.tenancy'));

    expect($row->values)->not->toHaveKey('synthetic')
        ->and($row->values)->toHaveKey('end_on_terminate');
});

it('accepts the shipped config and a host override unchanged in shape', function () {
    $schema = app(ConfigSectionSchema::class)->for(TenancySection::class);
    $shipped = shippedTenancySection();
    $host = $shipped;
    $host['end_on_terminate'] = false;

    expect($schema)->not->toBeEmpty()
        ->and(app(AcceptanceGate::class)->accepts($shipped, $schema))->toBeTrue()
        ->and(app(AcceptanceGate::class)->accepts($host, $schema))->toBeTrue();
});

it('keeps package keys host-tier deploy-only and marks credentials secret', function () {
    $ordinary = [
        ['topology'],
        ['bind_tenant_model'],
        ['config_overrides', 'legacy_data'],
        ['machine_identity', 'kinds'],
        ['billing_account_model'],
        ['gcp_cloud_sql', 'workload_identity_provider'],
        ['gcp_cloud_sql', 'authorized_networks'],
        ['pooled', 'storage_resolver'],
        ['pooled', 'rls_user', 'username'],
        ['pooled', 'pools', 'example', 'connection'],
    ];

    foreach ($ordinary as $path) {
        $key = TenancySection::keyDeclaration($path);
        expect($key->ceiling)->toBe(ConfigTier::Host)
            ->and($key->effect)->toBe(ConfigEffect::Deploy)
            ->and($key->secret)->toBeFalse('expected non-secret: '.implode('.', $path));
    }

    foreach ([
        ['isolated_database', 'api_token'],
        ['pooled', 'rls_user', 'password'],
        ['pooled', 'pools', 'example', 'rls_user', 'password'],
    ] as $path) {
        $key = TenancySection::keyDeclaration($path);
        expect($key->ceiling)->toBe(ConfigTier::Host)
            ->and($key->effect)->toBe(ConfigEffect::Deploy)
            ->and($key->secret)->toBeTrue();
    }
});

it('redacts configured credentials from the section reader', function () {
    $shipped = shippedTenancySection();
    $shipped['isolated_database']['api_token'] = 'fake-tenancy-cloud-token';
    $shipped['pooled']['rls_user']['username'] = 'fake-tenancy-role';
    $shipped['pooled']['rls_user']['password'] = 'fake-tenancy-role-password';
    $shipped['pooled']['pools']['example'] = [
        'connection' => 'pool_example',
        'rls_user' => ['username' => 'fake-pool-role', 'password' => 'fake-pool-role-password'],
    ];
    config()->set('beam.tenancy', $shipped);

    $registered = app(ConfigSectionRegistry::class)->get('beam.tenancy');
    $reader = new TenancyConfigSectionTestReader(
        app('config'),
        app(ConfigFileScanner::class),
        app(ConfigSectionSchema::class),
    );
    $row = $reader->read($registered);
    $wire = json_encode($row->toArray(), JSON_THROW_ON_ERROR);

    foreach (['fake-tenancy-cloud-token', 'fake-tenancy-role-password', 'fake-pool-role-password'] as $secret) {
        expect($wire)->not->toContain($secret);
    }

    expect($row->values['isolated_database']['api_token'])->toBeNull()
        ->and($row->values['pooled']['rls_user']['password'])->toBeNull()
        ->and($row->values['pooled']['pools']['example']['rls_user']['password'])->toBeNull();
});

/** Exercise the reader's redaction path without requiring override-store tables. */
class TenancyConfigSectionTestReader extends ConfigSectionReader
{
    protected function tierRows(ConfigTier $tier, string $section, string $root, array $observed = []): array
    {
        return [[], [], new ConfigPinsData(draft: null, published: null, draftPending: false)];
    }

    protected function locks(string $root): array
    {
        return [];
    }
}
