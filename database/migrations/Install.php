<?php

declare(strict_types=1);

use flipbox\saml\core\migrations\AbstractInstall;
use flipbox\saml\sp\records\ProviderIdentityRecord;
use flipbox\saml\sp\records\ProviderRecord;

/**
 * Installs SAML SP's tables. Sites upgrading from 5.x already have them (5.x's migrations are folded in here).
 */
return new class extends AbstractInstall
{
    protected function getProviderTableName(): string
    {
        return ProviderRecord::TABLE_ALIAS;
    }

    protected function getIdentityTableName(): string
    {
        return ProviderIdentityRecord::TABLE_ALIAS;
    }
};
