<?php

namespace Splicewire\Beam\Tenancy\Tests\Fixtures\ConfigLadder;

use Splicewire\Beam\Localization\Attributes\Message;
use Splicewire\Beam\Localization\CodedError;
use Splicewire\Beam\Localization\Concerns\IsCodedError;

/** Fixture (config-sections ticket 34): the coded error {@see CheckedLadderSection}'s check refuses with. */
enum CheckedLadderError: string implements CodedError
{
    use IsCodedError;

    #[Message('Set b before turning a on.')]
    case FixtureCode = 'fixture_code';
}
