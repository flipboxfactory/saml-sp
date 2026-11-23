<?php

declare(strict_types=1);

namespace flipbox\saml\sp\services\login;

use CraftCms\Cms\Support\Facades\UserGroups as UserGroupsService;
use CraftCms\Cms\Support\Facades\Users;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\User\Data\UserGroup;
use CraftCms\Cms\User\Elements\User as UserElement;
use flipbox\saml\core\services\PluginService;
use flipbox\saml\sp\events\UserGroupAssign;
use flipbox\saml\sp\models\Settings;
use flipbox\saml\sp\records\ProviderRecord;
use flipbox\saml\sp\Saml;
use SAML2\Assertion;
use SAML2\Response;

/**
 * Syncs a user's groups from the groups attribute(s) in the Response. Only groups that already exist (matched by
 * handle) are assigned; groups never grant admin.
 */
class UserGroups extends PluginService
{
    use AssertionTrait;

    protected function find(string $groupName): ?UserGroup
    {
        $groupHandle = Str::camel($groupName);

        if (! $userGroup = UserGroupsService::getGroupByHandle($groupHandle)) {
            Saml::warning(sprintf('Group handle %s not found. This group must be created by an admin user before users can be assigned to it.', $groupHandle));
        }

        return $userGroup;
    }

    public function sync(UserElement $user, Response $response, ProviderRecord $serviceProvider, Settings $settings): bool
    {
        $groups = [];
        foreach ($this->getAssertions($response, $serviceProvider) as $assertion) {
            $groups = [...$groups, ...$this->getGroupsByAssertion($assertion, $settings)];
        }

        $this->syncGroups($user, $response, $groups, $settings);
        $this->assignDefaultGroups($user);

        return true;
    }

    /**
     * @return list<UserGroup>
     */
    protected function getGroupsByAssertion(Assertion $assertion, Settings $settings): array
    {
        if (! $settings->syncGroups) {
            return [];
        }

        $groups = [];
        foreach ($assertion->getAttributes() as $attributeName => $attributeValue) {
            if (! in_array($attributeName, $settings->groupAttributeNames, true)) {
                continue;
            }

            foreach ((array) $attributeValue as $groupName) {
                if (is_string($groupName) && $group = $this->find($groupName)) {
                    $groups[] = $group;
                }
            }
        }

        return $groups;
    }

    /**
     * @param  list<UserGroup>  $groups
     */
    protected function syncGroups(UserElement $user, Response $response, array $groups, Settings $settings): void
    {
        $existingGroups = $this->getExistingGroups($user);
        $keepExisting = ! $settings->syncGroups || $settings->mergeExistingGroups;

        event($event = new UserGroupAssign(
            user: $user,
            response: $response,
            existingGroups: $existingGroups,
            groupsFoundInAssertions: $groups,
            groupToBeAssigned: [...($keepExisting ? $existingGroups : []), ...$groups],
        ));

        $groupIds = array_values(array_unique(array_map(fn (UserGroup $group) => (int) $group->id, $event->groupToBeAssigned)));

        if (Users::assignUserToGroups((int) $user->id, $groupIds)) {
            $user->setGroups($event->groupToBeAssigned);
        }
    }

    /**
     * @return list<UserGroup>
     */
    protected function getExistingGroups(UserElement $user): array
    {
        $groups = [];
        foreach (UserGroupsService::getGroupsByUserId((int) $user->id) as $group) {
            $groups[$group->id] = $group;
        }
        foreach ($user->getGroups() as $group) {
            $groups[$group->id] ??= $group;
        }

        return array_values($groups);
    }

    protected function assignDefaultGroups(UserElement $user): void
    {
        $newGroups = $this->getDefaultGroups();

        if ($newGroups === []) {
            return;
        }

        $groups = [...$this->getExistingGroups($user), ...$newGroups];
        $groupIds = array_values(array_unique(array_map(fn (UserGroup $group) => (int) $group->id, $groups)));

        if (Users::assignUserToGroups((int) $user->id, $groupIds)) {
            $user->setGroups($groups);
        }
    }

    /**
     * @return list<UserGroup>
     */
    protected function getDefaultGroups(): array
    {
        $groups = [];
        foreach (Saml::getInstance()->getSettings()->defaultGroupAssignments as $groupId) {
            if (is_numeric($groupId) && $group = UserGroupsService::getGroupById((int) $groupId)) {
                $groups[] = $group;
            }
        }

        return $groups;
    }
}
