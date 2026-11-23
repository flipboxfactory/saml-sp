<?php

declare(strict_types=1);

namespace flipbox\saml\sp\events;

use flipbox\saml\sp\records\ProviderRecord;

/**
 * Base for the RelayState events.
 */
abstract class RelayState
{
    public function __construct(
        public ProviderRecord $idp,
        public ProviderRecord $sp,
        public ?string $relayState,
        public ?string $redirect = null,
    ) {}
}
