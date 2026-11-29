<?php

declare(strict_types=1);

namespace flipbox\saml\sp\events;

use CraftCms\Cms\Element\Queries\UserQuery;

/**
 * Finding the user for a SAML login. Listeners may change the query, or set `$applyDefaultCriteria` to false to use
 * only their own criteria (the first matching user is used).
 */
class UserQueryCriteria
{
    public function __construct(
        public UserQuery $userQuery,
        public string $usernameOrEmail,
        public bool $archived = false,
        public bool $applyDefaultCriteria = true,
    ) {}
}
