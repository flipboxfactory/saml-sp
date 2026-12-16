<?php

declare(strict_types=1);

use CraftCms\Cms\Support\Facades\UserGroups as UserGroupsService;
use CraftCms\Cms\Support\Facades\Users;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\User\Data\UserGroup;
use CraftCms\Cms\User\Elements\User;
use flipbox\saml\sp\events\UserGroupAssign;
use flipbox\saml\sp\tests\Support\KeyPair;
use Illuminate\Support\Facades\Event;

beforeEach(function () {
    $this->sp = $this->createSp(withKey: false);
    $settings = $this->plugin()->getSettings();
    $settings->syncGroups = true;
    $settings->groupAttributeNames = ['groups'];
    $settings->mergeExistingGroups = false;
    $settings->defaultGroupAssignments = [];
});

/**
 * Calls a protected TestCase helper from a file-level function.
 */
function misc_call(object $test, string $method, mixed ...$args): mixed
{
    return (fn () => $this->{$method}(...$args))->call($test);
}

function misc_group(string $name): UserGroup
{
    $handle = Str::camel($name);
    if ($group = UserGroupsService::getGroupByHandle($handle)) {
        return $group;
    }

    $group = new UserGroup(['name' => $name, 'handle' => $handle]);
    expect(UserGroupsService::saveGroup($group))->toBeTrue(json_encode($group->errors()->toArray()));

    return $group;
}

/**
 * Group IDs as stored, not as cached on the element.
 *
 * @return list<int>
 */
function misc_groupIds(User $user): array
{
    $ids = UserGroupsService::getGroupsByUserId((int) $user->id)->map(fn (UserGroup $g) => (int) $g->id)->all();
    sort($ids);

    return array_values($ids);
}

function misc_ids(UserGroup ...$groups): array
{
    $ids = array_map(fn (UserGroup $g) => (int) $g->id, $groups);
    sort($ids);

    return $ids;
}

/**
 * A saved user already in the given groups, loaded fresh as a login would load them.
 */
function misc_userInGroups(object $test, string $email, UserGroup ...$groups): User
{
    $user = misc_call($test, 'createUser', $email);
    expect(Users::assignUserToGroups((int) $user->id, misc_ids(...$groups)))->toBeTrue();

    return Users::getUserById((int) $user->id);
}

function misc_syncGroups(object $test, User $user, array $attributes, array $settings = [], bool $parse = true): void
{
    $plugin = misc_call($test, 'plugin');
    foreach ($settings as $name => $value) {
        $plugin->getSettings()->{$name} = $value;
    }

    $response = misc_call($test, 'idpResponse', $test->sp, attributes: $attributes);
    if ($parse) {
        // As the ACS receives it
        $response = misc_call($test, 'sign', $response, null);
    }

    expect($plugin->getUserGroups()->sync($user, $response, $test->sp, $plugin->getSettings()))->toBeTrue();
}

it('assigns only existing groups named in the assertion, and never creates groups', function () {
    $engineers = misc_group('Saml Engineers');
    $user = $this->createUser('groups1@example.com');

    misc_syncGroups($this, $user, ['groups' => ['Saml Engineers', 'Saml Unknown Group']]);

    expect(misc_groupIds($user))->toBe(misc_ids($engineers))
        ->and(UserGroupsService::getGroupByHandle('samlUnknownGroup'))->toBeNull();
});

it('never makes the user an admin, whatever the groups are called', function () {
    misc_group('Admin');
    misc_group('Administrators');
    $user = $this->createUser('groups-admin@example.com');

    misc_syncGroups($this, $user, ['groups' => ['Admin', 'Administrators', 'admin', 'admins']]);

    expect(Users::getUserById((int) $user->id)->admin)->toBeFalse()
        ->and($user->admin)->toBeFalse();
});

it('accepts a single scalar attribute value', function () {
    $group = misc_group('Saml Scalar');
    $user = $this->createUser('groups2@example.com');

    // XML can't carry a scalar attribute value, so the Response isn't round-tripped
    misc_syncGroups($this, $user, ['groups' => 'Saml Scalar'], parse: false);

    expect(misc_groupIds($user))->toBe(misc_ids($group));
});

it('ignores attributes that aren’t configured group attribute names', function () {
    misc_group('Saml Admins');
    $user = $this->createUser('groups3@example.com');

    misc_syncGroups($this, $user, ['roles' => ['Saml Admins'], 'memberOf' => ['Saml Admins']]);

    expect(misc_groupIds($user))->toBe([]);
});

it('uses every configured group attribute name', function () {
    $a = misc_group('Saml Role A');
    $b = misc_group('Saml Role B');
    $user = $this->createUser('groups-multi@example.com');

    misc_syncGroups($this, $user, ['roles' => ['Saml Role A'], 'groups' => ['Saml Role B']], ['groupAttributeNames' => ['groups', 'roles']]);

    expect(misc_groupIds($user))->toBe(misc_ids($a, $b));
});

it('assigns nothing from the assertion when sync is disabled', function () {
    misc_group('Saml Disabled');
    $user = $this->createUser('groups4@example.com');

    misc_syncGroups($this, $user, ['groups' => ['Saml Disabled']], ['syncGroups' => false]);

    expect(misc_groupIds($user))->toBe([]);
});

it('keeps existing groups when sync is disabled, even when not merging', function () {
    $existing = misc_group('Saml Existing');
    misc_group('Saml Asserted Ignored');
    $user = misc_userInGroups($this, 'groups10@example.com', $existing);

    misc_syncGroups($this, $user, ['groups' => ['Saml Asserted Ignored']], ['syncGroups' => false, 'mergeExistingGroups' => false]);

    expect(misc_groupIds($user))->toBe(misc_ids($existing));
});

it('keeps existing groups and adds default groups when sync is disabled', function () {
    $existing = misc_group('Saml Existing Two');
    $default = misc_group('Saml Default Two');
    $user = misc_userInGroups($this, 'groups11@example.com', $existing);

    misc_syncGroups($this, $user, [], ['syncGroups' => false, 'defaultGroupAssignments' => [$default->id]]);

    expect(misc_groupIds($user))->toBe(misc_ids($existing, $default));
});

it('keeps groups assigned earlier in the login when sync is disabled', function () {
    $assigned = misc_group('Saml Assigned Earlier');
    $user = $this->createUser('groups12@example.com');
    $user->getGroups(); // cache the (empty) groups on the element, as a loaded user would
    Users::assignUserToGroups((int) $user->id, [$assigned->id]);

    misc_syncGroups($this, $user, [], ['syncGroups' => false]);

    expect(misc_groupIds($user))->toBe(misc_ids($assigned));
});

it('lets a UserGroupAssign listener set the groups when sync is disabled', function () {
    $existing = misc_group('Saml Existing Three');
    $fromEvent = misc_group('Saml From Event');
    $user = misc_userInGroups($this, 'groups13@example.com', $existing);
    $offered = null;
    Event::listen(UserGroupAssign::class, function (UserGroupAssign $event) use (&$offered, $fromEvent) {
        $offered = misc_ids(...$event->groupToBeAssigned);
        $event->groupToBeAssigned = [$fromEvent];
    });

    misc_syncGroups($this, $user, [], ['syncGroups' => false]);

    expect($offered)->toBe(misc_ids($existing))
        ->and(misc_groupIds($user))->toBe(misc_ids($fromEvent));
});

it('assigns nothing for an assertion without attributes', function () {
    $user = $this->createUser('groups5@example.com');

    misc_syncGroups($this, $user, []);

    expect(misc_groupIds($user))->toBe([]);
});

it('removes groups missing from the assertion when not merging', function () {
    $old = misc_group('Saml Old');
    $new = misc_group('Saml New');
    $user = misc_userInGroups($this, 'groups6@example.com', $old);

    misc_syncGroups($this, $user, ['groups' => ['Saml New']]);

    expect(misc_groupIds($user))->toBe(misc_ids($new));
});

it('removes every group when not merging and the assertion names none that exist', function () {
    $old = misc_group('Saml Old Two');
    $user = misc_userInGroups($this, 'groups-none@example.com', $old);

    misc_syncGroups($this, $user, ['groups' => ['Saml Not A Group']]);

    expect(misc_groupIds($user))->toBe([]);
});

it('keeps existing groups when merging', function () {
    $old = misc_group('Saml Keep');
    $new = misc_group('Saml Added');
    $user = misc_userInGroups($this, 'groups7@example.com', $old);

    misc_syncGroups($this, $user, ['groups' => ['Saml Added']], ['mergeExistingGroups' => true]);

    expect(misc_groupIds($user))->toBe(misc_ids($old, $new));
});

it('keeps groups stored earlier in the login when merging', function () {
    $earlier = misc_group('Saml Merge Earlier');
    $asserted = misc_group('Saml Merge Asserted');
    $user = $this->createUser('groups14@example.com');
    $user->getGroups();
    Users::assignUserToGroups((int) $user->id, [$earlier->id]);

    misc_syncGroups($this, $user, ['groups' => ['Saml Merge Asserted']], ['mergeExistingGroups' => true]);

    expect(misc_groupIds($user))->toBe(misc_ids($earlier, $asserted));
});

it('saves groups only set on the element when merging', function () {
    $inMemory = misc_group('Saml Merge In Memory');
    $asserted = misc_group('Saml Merge Asserted Two');
    $user = $this->createUser('groups15@example.com');
    $user->setGroups([$inMemory]);

    misc_syncGroups($this, $user, ['groups' => ['Saml Merge Asserted Two']], ['mergeExistingGroups' => true]);

    expect(misc_groupIds($user))->toBe(misc_ids($inMemory, $asserted));
});

it('shows UserGroupAssign listeners the stored groups as existing', function () {
    $stored = misc_group('Saml Stored Existing');
    $user = $this->createUser('groups16@example.com');
    $user->getGroups();
    Users::assignUserToGroups((int) $user->id, [$stored->id]);
    $existing = null;
    Event::listen(UserGroupAssign::class, function (UserGroupAssign $event) use (&$existing) {
        $existing = misc_ids(...$event->existingGroups);
    });

    misc_syncGroups($this, $user, [], ['mergeExistingGroups' => true]);

    expect($existing)->toBe(misc_ids($stored))
        ->and(misc_groupIds($user))->toBe(misc_ids($stored));
});

it('lets a UserGroupAssign listener veto the assignment', function () {
    $group = misc_group('Saml Vetoed');
    $user = $this->createUser('groups8@example.com');
    $seen = null;
    Event::listen(UserGroupAssign::class, function (UserGroupAssign $event) use (&$seen) {
        $seen = misc_ids(...$event->groupsFoundInAssertions);
        $event->groupToBeAssigned = [];
    });

    misc_syncGroups($this, $user, ['groups' => ['Saml Vetoed']]);

    expect($seen)->toBe(misc_ids($group))
        ->and(misc_groupIds($user))->toBe([]);
});

it('adds default groups to the asserted groups', function () {
    $default = misc_group('Saml Default');
    $asserted = misc_group('Saml Asserted');
    $user = $this->createUser('groups9@example.com');

    misc_syncGroups($this, $user, ['groups' => ['Saml Asserted']], ['defaultGroupAssignments' => [$default->id]]);

    expect(misc_groupIds($user))->toBe(misc_ids($default, $asserted));
});

it('ignores default group IDs that don’t exist', function () {
    $user = $this->createUser('groups-bad-default@example.com');

    misc_syncGroups($this, $user, [], ['defaultGroupAssignments' => [999999, 'not-a-number']]);

    expect(misc_groupIds($user))->toBe([]);
});

it('syncs groups from an end-to-end login', function () {
    // The default Response also names “Åqua”, which isn't a valid handle and so is never a group
    $teal = misc_group('Teal');
    $default = misc_group('Saml Login Default');
    $this->plugin()->getSettings()->defaultGroupAssignments = [$default->id];
    $signer = KeyPair::named('idp');
    $this->createIdp([$signer]);

    $this->postToAcs($this->idpResponse($this->sp), $signer, $signer)->assertRedirect();

    $user = User::find()->username('jane@example.com')->one();
    expect(misc_groupIds($user))->toBe(misc_ids($teal, $default))
        ->and($user->admin)->toBeFalse();
});
