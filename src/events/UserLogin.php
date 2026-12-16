<?php

declare(strict_types=1);

namespace flipbox\saml\sp\events;

use CraftCms\Cms\User\Elements\User;
use SAML2\Response;

/**
 * Base for the events around turning a SAML Response into a Craft user.
 */
abstract class UserLogin
{
    public function __construct(
        public User $user,
        public Response $response,
    ) {}
}
