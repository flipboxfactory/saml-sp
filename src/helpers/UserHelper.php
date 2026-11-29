<?php

declare(strict_types=1);

namespace flipbox\saml\sp\helpers;

use CraftCms\Cms\Support\Facades\Users;
use CraftCms\Cms\User\Elements\User;

class UserHelper
{
    /**
     * Re-enables a user that the IdP vouched for (`enableUsers` setting): unsuspends, enables, unarchives and
     * activates them.
     */
    public static function enableUser(User $user): void
    {
        if (static::isUserSuspended($user)) {
            Users::unsuspendUser($user);
        }

        if (! $user->enabled) {
            $user->enabled = true;
        }

        if ($user->archived) {
            $user->archived = false;
        }

        if (! static::isUserActive($user)) {
            Users::activateUser($user);
        }
    }

    public static function isUserPending(User $user): bool
    {
        return $user->getStatus() === User::STATUS_PENDING;
    }

    public static function isUserArchived(User $user): bool
    {
        return (bool) $user->archived;
    }

    public static function isUserLocked(User $user): bool
    {
        return (bool) $user->locked;
    }

    public static function isUserSuspended(User $user): bool
    {
        return $user->getStatus() === User::STATUS_SUSPENDED;
    }

    public static function isUserActive(User $user): bool
    {
        return $user->getStatus() === User::STATUS_ACTIVE;
    }
}
