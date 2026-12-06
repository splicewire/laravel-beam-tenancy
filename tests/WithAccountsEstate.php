<?php

namespace Splicewire\Beam\Tenancy\Tests;

use Splicewire\Beam\Accounts\BeamAccountsServiceProvider;
use Splicewire\Beam\Tenancy\BeamTenancyServiceProvider;

/** Opt in only for tests whose host fixture boots beam-accounts and declares its role registry. */
trait WithAccountsEstate
{
    protected function getPackageProviders($app): array
    {
        $providers = parent::getPackageProviders($app);
        $tenancyIndex = array_search(BeamTenancyServiceProvider::class, $providers, true);

        if ($tenancyIndex === false) {
            throw new LogicException('The accounts test estate requires BeamTenancyServiceProvider in the base provider list.');
        }

        array_splice($providers, $tenancyIndex, 0, [BeamAccountsServiceProvider::class]);

        return $providers;
    }
}
