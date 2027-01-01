<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Vaulter\Drive\Access\AccessResolver;
use Vaulter\Drive\Access\Drivers\SpatiePermissionDriver;
use Vaulter\Drive\Access\PermissionDriverManager;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Access\ValueObjects\AccessScope;
use Vaulter\Drive\Access\ValueObjects\Subject;
use Vaulter\Drive\Enums\Access\Ability;
use Vaulter\Drive\Enums\Access\GrantScope;
use Vaulter\Drive\Models\Drive;
use Vaulter\Drive\Testing\Access\AccessTestHelpers;
use Vaulter\Drive\Tests\Fixtures\Access\SpatieUser;
use Vaulter\ValueObjects\Access\OwnerRef;

/**
 * The spatie/laravel-permission host-role driver: a role-granted
 * v_node_grants row resolves; the team-switch isolates two teams (no cross-team
 * leak); the cache is forgotten on mutation; a super-role/permission overrides. The
 * entire v8 team-switch dance lives INSIDE the driver — these tests prove it from
 * the outside.
 */

/**
 * A persisted spatie actor (the users table is created by SpatieTestCase).
 */
function spatieUser(): SpatieUser
{
    return SpatieUser::query()->create(['name' => 'Actor', 'email' => 'actor@example.test']);
}

/**
 * Set the active spatie team (the workspace) the way a "shared with me" pass would.
 */
function setTeam(int|string $teamId): void
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($teamId);
}

/**
 * Align the active spatie team with a storage's workspace (its owner id). The
 * AccessResolver derives the AccessScope's workspaceId from the storage owner, so a
 * permission must be granted under THAT team for the through-resolver checks.
 */
function setTeamForStorage(Drive $storage): int|string
{
    /** @var int|string $owner */
    $owner = $storage->owner_id;

    setTeam($owner);

    return $owner;
}

it('resolves a permission granted directly to the actor (team-scoped)', function (): void {
    $user = spatieUser();
    setTeam(1);

    Permission::findOrCreate('vaulter.edit', 'web');
    $user->givePermissionTo('vaulter.edit');

    $driver = app(SpatiePermissionDriver::class);
    $scope = new AccessScope(profile: 'default', driveOwner: new OwnerRef(type: 'team', id: 1), driveId: 1);

    $decision = $driver->resolve(Subject::ofModel($user), $user, $scope);

    expect($decision)->not->toBeNull()
        ->and($decision->role->key)->toBe(RoleRegistry::WRITER);
});

it('resolves a v_node_grants row granted to a spatie ROLE via subjectsFor', function (): void {
    $user = spatieUser();
    $storage = AccessTestHelpers::storage();
    setTeamForStorage($storage);

    $role = Role::findOrCreate('editor', 'web');
    $user->assignRole($role);

    // The driver expands the actor into role Subjects keyed by the role's PRIMARY KEY
    // (the same handle every subject uses); a grant addressed to that role must therefore
    // resolve through the AccessResolver.
    $subjects = (app(SpatiePermissionDriver::class))->subjectsFor($user);
    $roleSubjects = array_values(array_filter($subjects, fn (Subject $s): bool => $s->type === 'role'));

    expect($roleSubjects)->toHaveCount(1)
        ->and($roleSubjects[0]->id)->toBe($role->getKey());

    // Now wire a grant to that role (by its key) on a node and confirm the resolver allows it.
    $folder = AccessTestHelpers::folder($storage, null, 'role-granted');

    AccessTestHelpers::grant(
        $folder,
        RoleRegistry::WRITER,
        scope: GrantScope::Item,
        subjectId: $role->getKey(),
        subjectType: 'role',
    );

    expect(app(AccessResolver::class)->can($user, Ability::Edit, $folder))->toBeTrue();
});

it('isolates two teams — a permission in team A does not leak into team B', function (): void {
    $user = spatieUser();

    Permission::findOrCreate('vaulter.edit', 'web');

    // Grant the edit permission ONLY in team 1.
    setTeam(1);
    $user->givePermissionTo('vaulter.edit');

    $driver = app(SpatiePermissionDriver::class);

    $scopeA = new AccessScope(profile: 'default', driveOwner: new OwnerRef(type: 'team', id: 1), driveId: 1);
    $scopeB = new AccessScope(profile: 'default', driveOwner: new OwnerRef(type: 'team', id: 2), driveId: 1);

    // The driver runs the team-switch internally per scope: team 1 sees the grant,
    // team 2 does not — no cross-team leak.
    expect($driver->resolve(Subject::ofModel($user), $user, $scopeA))->not->toBeNull()
        ->and($driver->resolve(Subject::ofModel($user), $user, $scopeB))->toBeNull();
});

it('restores the previous team id after a scoped check (symmetric team-switch)', function (): void {
    $user = spatieUser();
    setTeam(99);

    Permission::findOrCreate('vaulter.edit', 'web');

    $driver = app(SpatiePermissionDriver::class);
    $driver->resolve(
        Subject::ofModel($user),
        $user,
        new AccessScope(profile: 'default', driveOwner: new OwnerRef(type: 'team', id: 3), driveId: 1),
    );

    // The active team is exactly what it was before the scoped check — the driver
    // never leaks its temporary team id.
    expect(app(PermissionRegistrar::class)->getPermissionsTeamId())->toBe(99);
});

it('restores the actor roles loaded before a scoped check', function (): void {
    $user = spatieUser();
    setTeam(1);
    $user->assignRole(Role::findOrCreate('team-a', 'web'));
    setTeam(2);
    $roleB = Role::findOrCreate('team-b', 'web');
    $user->assignRole($roleB);
    foreach (['vaulter.preview', 'vaulter.view', 'vaulter.comment', 'vaulter.edit', 'vaulter.organize', 'vaulter.manage'] as $permission) {
        $roleB->givePermissionTo(Permission::findOrCreate($permission, 'web'));
    }

    setTeam(1);
    $user->unsetRelation('roles')->unsetRelation('permissions');
    $user->load('roles');
    $loaded = $user->getRelation('roles');

    $driver = app(SpatiePermissionDriver::class);
    $driver->resolve(
        Subject::ofModel($user),
        $user,
        new AccessScope(profile: 'default', driveOwner: new OwnerRef(type: 'team', id: 2), driveId: 1),
    );

    expect(app(PermissionRegistrar::class)->getPermissionsTeamId())->toBe(1)
        ->and($user->relationLoaded('roles'))->toBeTrue()
        ->and($user->getRelation('roles'))->toBe($loaded)
        ->and($loaded->pluck('name')->all())->toBe(['team-a']);
});

it('overrides through a configurable super-permission', function (): void {
    $user = spatieUser();

    // The AccessResolver derives the scope's workspace from the storage owner, so the
    // super-permission must be granted under THAT team for the override to fire.
    $storage = AccessTestHelpers::storage();
    setTeamForStorage($storage);

    Permission::findOrCreate('vaulter.super', 'web');
    $user->givePermissionTo('vaulter.super');

    $folder = AccessTestHelpers::folder($storage, null, 'super');

    // No ACL grant; the super-permission short-circuits to full access.
    config()->set('vaulter-drive.access.spatie.super_permission', 'vaulter.super');

    expect(app(AccessResolver::class)->can($user, Ability::Manage, $folder))->toBeTrue();
});

it('forgets the cached permissions on mutation (no stale grant after revoke)', function (): void {
    $user = spatieUser();
    setTeam(1);

    Permission::findOrCreate('vaulter.edit', 'web');
    $user->givePermissionTo('vaulter.edit');

    $driver = app(SpatiePermissionDriver::class);
    $scope = new AccessScope(profile: 'default', driveOwner: new OwnerRef(type: 'team', id: 1), driveId: 1);

    expect($driver->resolve(Subject::ofModel($user), $user, $scope))->not->toBeNull();

    // Revoke, then flush the cache through the driver's consumer seam — the next
    // resolve must NOT see the stale, team-cached permission.
    $user->revokePermissionTo('vaulter.edit');
    SpatiePermissionDriver::forgetCachedPermissions($user);

    expect($driver->resolve(Subject::ofModel($user), $user, $scope))->toBeNull();
});

it('gates workspace creation through the team-scoped create permission', function (): void {
    $user = spatieUser();

    Permission::findOrCreate('vaulter.create', 'web');

    setTeam(5);
    $user->givePermissionTo('vaulter.create');

    $driver = app(SpatiePermissionDriver::class);

    // Created in team 5 → allowed; team 6 has no such grant → denied.
    expect($driver->canCreateIn($user, new AccessScope(profile: 'default', driveOwner: new OwnerRef(type: 'team', id: 5), driveId: 1)))->toBeTrue()
        ->and($driver->canCreateIn($user, new AccessScope(profile: 'default', driveOwner: new OwnerRef(type: 'team', id: 6), driveId: 1)))->toBeFalse();
});

it('contributes the actor plus its roles to the subject-set', function (): void {
    $user = spatieUser();
    setTeam(1);

    $user->assignRole(Role::findOrCreate('viewer', 'web'));

    $subjects = (app(SpatiePermissionDriver::class))->subjectsFor($user);
    $types = array_map(fn (Subject $s): string => $s->type, $subjects);

    expect($types)->toContain('role')
        ->and($subjects[0]->equals(Subject::ofModel($user)))->toBeTrue();
});

it('expires a time-boxed role grant at read time', function (): void {
    Carbon::setTestNow('2026-01-01 12:00:00');

    $user = spatieUser();
    setTeam(1);

    $role = Role::findOrCreate('temp', 'web');
    $user->assignRole($role);

    $storage = AccessTestHelpers::storage();
    $folder = AccessTestHelpers::folder($storage, null, 'expiring');

    AccessTestHelpers::grant(
        $folder,
        RoleRegistry::WRITER,
        scope: GrantScope::Item,
        subjectId: $role->getKey(),
        subjectType: 'role',
        expiresAt: Carbon::now()->subHour(),
    );

    // The grant is already expired → the read-time filter drops it.
    expect(app(AccessResolver::class)->can($user, Ability::Edit, $folder))->toBeFalse();

    Carbon::setTestNow();
});

it('enumerates profile subjects within the drive owner team and restores ambient relations', function (): void {
    $user = spatieUser();
    setTeam(1);
    $role = Role::findOrCreate('scoped', 'web');
    $user->assignRole($role);
    $saved = $user->load('roles')->getRelations();
    $driver = app(SpatiePermissionDriver::class);
    $manager = app(PermissionDriverManager::class);
    $a = new AccessScope(profile: 'default', driveOwner: new OwnerRef(type: 'team', id: 1), driveId: 1);
    $b = new AccessScope(profile: 'default', driveOwner: new OwnerRef(type: 'team', id: 2), driveId: 2);
    $one = $manager->subjectsFor($driver, $user, $a);
    $two = $manager->subjectsFor($driver, $user, $b);
    expect(array_map(static fn (Subject $subject): string => $subject->type.':'.$subject->id, $one))->toContain('role:'.$role->id)
        ->and(array_map(static fn (Subject $subject): string => $subject->type.':'.$subject->id, $two))->not->toContain('role:'.$role->id)
        ->and(app(PermissionRegistrar::class)->getPermissionsTeamId())->toBe(1)
        ->and($user->getRelations())->toBe($saved);
});

it('loads memberships once per actor and team across subject and permission checks and evicts on revoke', function (): void {
    $user = spatieUser();
    setTeam(1);
    $role = Role::findOrCreate('reader', 'web');
    $role->givePermissionTo(Permission::findOrCreate('vaulter.view', 'web'));
    $user->assignRole($role);
    Permission::findOrCreate('vaulter.edit', 'web');
    $driver = app(SpatiePermissionDriver::class);
    $reads = 0;
    $user->getConnection()->listen(static function (QueryExecuted $event) use (&$reads): void {
        if (str_contains($event->sql, 'model_has_roles') && str_starts_with($event->sql, 'select')) {
            $reads++;
        }
    });

    foreach ([1, 2, 1, 2] as $id) {
        $scope = new AccessScope(profile: 'default', driveOwner: new OwnerRef(type: 'team', id: $id), driveId: $id);
        $driver->subjectsForIn($user, $scope);
        $driver->override($user, $scope);
        $decision = $driver->resolve(Subject::ofModel($user), $user, $scope);
        expect($decision !== null)->toBe($id === 1);
    }
    expect($reads)->toBe(2);

    $user->removeRole($role);
    $scope = new AccessScope(profile: 'default', driveOwner: new OwnerRef(type: 'team', id: 1), driveId: 1);
    expect($driver->resolve(Subject::ofModel($user), $user, $scope))->toBeNull();
});

it('drops cached role authorization after a savepoint rollback', function (): void {
    $user = spatieUser();
    setTeam(1);
    $role = Role::findOrCreate('temporary-editor', 'web');
    $role->givePermissionTo(Permission::findOrCreate('vaulter.edit', 'web'));
    $driver = app(SpatiePermissionDriver::class);
    $scope = new AccessScope(profile: 'default', driveOwner: new OwnerRef(type: 'team', id: 1), driveId: 1);
    $subject = Subject::ofModel($user);

    $connection = $user->getConnection();
    $connection->beginTransaction();
    try {
        $user->assignRole($role);
        expect($driver->resolve($subject, $user, $scope))->not->toBeNull();
    } finally {
        $connection->rollBack();
    }

    expect($driver->resolve($subject, $user, $scope))->toBeNull();
});

it('refreshes the super-permission when access options change within the scope', function (): void {
    $user = spatieUser();
    setTeam(1);
    $user->givePermissionTo(Permission::findOrCreate('vaulter.super', 'web'));
    Permission::findOrCreate('vaulter.replacement', 'web');
    $manager = app(PermissionDriverManager::class);
    $scope = new AccessScope(profile: 'default', driveOwner: new OwnerRef(type: 'team', id: 1), driveId: 1);

    expect($manager->driver()->override($user, $scope))->not->toBeNull();

    config()->set('vaulter-drive.access.spatie.super_permission', 'vaulter.replacement');

    expect($manager->driver()->override($user, $scope))->toBeNull();
});
