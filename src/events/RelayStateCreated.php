<?php

declare(strict_types=1);

namespace flipbox\saml\sp\events;

/**
 * The RelayState for an AuthnRequest was created. Listeners may change `$relayState`.
 */
class RelayStateCreated extends RelayState {}
