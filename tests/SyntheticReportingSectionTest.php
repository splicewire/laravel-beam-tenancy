<?php

use Schemastud\DataSchemas\Migration\AcceptanceGate;
use Splicewire\Beam\Config\ConfigSectionCoverage;
use Splicewire\Beam\Config\ConfigSectionDeclarations;
use Splicewire\Beam\Config\ConfigSectionRegistry;
use Splicewire\Beam\Config\ConfigSectionSchema;
use Splicewire\Beam\Tenancy\Synthetic\SyntheticReportingSection;

/*
 * The `beam.tenancy.synthetic` Config Section (config-sections tickets 09, 13): registered for its root, covering both
 * keys config/beam/tenancy.php ships under `synthetic` with no drafts (every key carries its Title and Description), and
 * the shipped defaults pass the acceptance gate. The section has no map, so there is no populated-map case, and no key
 * is a credential, so none is declared secret.
 *
 * The values checked are the shipped file's own: the section is registered without a package file, so it is read here.
 */

/** @return array<string, mixed> the values config/beam/tenancy.php ships under `synthetic` */
function shippedSyntheticConfig(): array
{
    return (require __DIR__.'/../config/beam/tenancy.php')['synthetic'];
}

it('is registered for its root, owned by beam-tenancy', function () {
    $registered = app(ConfigSectionRegistry::class)->get('beam.tenancy.synthetic');

    expect($registered)->not->toBeNull()
        ->and($registered->section)->toBe(SyntheticReportingSection::class)
        ->and($registered->owner)->toBe('splicewire/laravel-beam-tenancy');
});

it('covers every shipped key, with no drafts', function () {
    expect(array_keys(shippedSyntheticConfig()))->toBe(['exclude_from_reporting', 'cache_store'])
        ->and(ConfigSectionCoverage::uncovered(SyntheticReportingSection::class, shippedSyntheticConfig()))->toBe([])
        ->and(ConfigSectionCoverage::drafts(SyntheticReportingSection::class))->toBe([])
        ->and(ConfigSectionDeclarations::findings(SyntheticReportingSection::class))->toBe([]);
});

it('passes the acceptance gate with the shipped defaults', function () {
    $schema = app(ConfigSectionSchema::class)->for(SyntheticReportingSection::class);

    expect($schema)->not->toBeEmpty()
        ->and(app(AcceptanceGate::class)->accepts(shippedSyntheticConfig(), $schema))->toBeTrue();
});
