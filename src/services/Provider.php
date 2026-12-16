<?php

declare(strict_types=1);

namespace flipbox\saml\sp\services;

use flipbox\saml\core\records\AbstractProvider;
use flipbox\saml\core\services\AbstractProviderService;

class Provider extends AbstractProviderService
{
    /**
     * This site's own, enabled service provider.
     */
    public function findOwn(): ?AbstractProvider
    {
        return $this->findByEntityId($this->getPlugin()->getSettings()->getEntityId())->where('enabled', true)->first();
    }
}
