<?php

declare(strict_types=1);

namespace flipbox\saml\sp\events;

use CraftCms\Cms\User\Data\UserGroup;
use CraftCms\Cms\User\Elements\User;
use SAML2\Response;

/**
 * The user's groups are about to be synced. Listeners may change `$groupToBeAssigned`.
 */
class UserGroupAssign
{
    /**
     * @param  list<UserGroup>  $existingGroups
     * @param  list<UserGroup>  $groupsFoundInAssertions
     * @param  list<UserGroup>  $groupToBeAssigned
     */
    public function __construct(
        public User $user,
        public Response $response,
        public array $existingGroups,
        public array $groupsFoundInAssertions,
        public array $groupToBeAssigned,
    ) {}
}
