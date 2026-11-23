<?php

declare(strict_types=1);

namespace flipbox\saml\sp\events;

use CraftCms\Cms\User\Elements\User;

/**
 * The SAML user is about to be saved. Listeners may change it.
 */
class UserSaving
{
    public function __construct(
        public User $user,
        public bool $isNew,
    ) {}
}
