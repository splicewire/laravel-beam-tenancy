<?php

namespace Splicewire\Beam\Tenancy\Config;

use Splicewire\Beam\Config\Attributes\ConfigKey;
use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\Title;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Optional;

/** One legacy tenant-data path mapped into the Override Ladder during cutover. */
class TenancyLegacyDataEntry extends Data
{
    public function __construct(
        #[Title('Section root'), Description('Registered Config Section root receiving the imported tenant value.'), ConfigKey]
        public string $root,
        #[Title('JSON pointer'), Description('Pointer within the registered section root receiving the imported tenant value.'), ConfigKey]
        public string $pointer,
        #[Title('Map entries'), Description('When true, import each map entry as its own override.'), ConfigKey]
        public bool|Optional $entries,
    ) {
    }
}
