<?php

declare(strict_types=1);

namespace flipbox\saml\sp\events;

/**
 * After login, the user is about to be redirected. Listeners may change `$redirect`; it should be a same-site URL.
 */
class RelayStateRedirecting extends RelayState {}
