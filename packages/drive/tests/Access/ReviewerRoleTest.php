<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Gate;
use Vaulter\Drive\Access\AccessResolver;
use Vaulter\Drive\Access\Drivers\GatePermissionDriver;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Access\ValueObjects\AccessScope;
use Vaulter\Drive\Access\ValueObjects\Subject;
use Vaulter\Drive\Data\Access\GrantInput;
use Vaulter\Drive\Data\Sharing\ShareLinkInput;
use Vaulter\Drive\Enums\Access\Ability;
use Vaulter\Drive\Enums\Access\GrantScope;
use Vaulter\Drive\Enums\Access\InheritanceRestriction;
use Vaulter\Drive\Enums\Sharing\ShareAudience;
use Vaulter\Drive\Models\Access\NodeGrant;
use Vaulter\Drive\Operations\AccessOperations;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Drive\Operations\ShareOperations;
use Vaulter\Drive\Testing\Access\AccessTestHelpers;
use Vaulter\Testing\Fixtures\TestUser;
use Vaulter\ValueObjects\Access\Actor;
use Vaulter\ValueObjects\Access\OwnerRef;

it('grants view and comment to reviewer without download or write abilities', function (): void {
    config()->set('vaulter-drive.access.permission_driver', 'database');
    $storage = AccessTestHelpers::storage();
    $file = AccessTestHelpers::folder($storage, null, 'review-target');
    AccessTestHelpers::grant($file, RoleRegistry::REVIEWER, scope: GrantScope::Item, subjectId: 2);
    $resolver = app(AccessResolver::class);
    $user = AccessTestHelpers::user(2);

    expect($resolver->can($user, Ability::View, $file))->toBeTrue()
        ->and($resolver->can($user, Ability::Comment, $file))->toBeTrue()
        ->and($resolver->can($user, Ability::Download, $file))->toBeFalse()
        ->and($resolver->can($user, Ability::Edit, $file))->toBeFalse()
        ->and($resolver->can($user, Ability::Copy, $file))->toBeFalse()
        ->and($resolver->can($user, Ability::Share, $file))->toBeFalse();
});

it('joins reader and reviewer into commenter across gate decisions and inheritance restriction', function (): void {
    config()->set('vaulter-drive.access.permission_driver', 'gate');
    Gate::define('vaulter.view', fn (TestUser $user): bool => $user->getKey() === 3);
    Gate::define('vaulter.review', fn (TestUser $user): bool => $user->getKey() === 3);

    $scope = new AccessScope(profile: 'default', driveOwner: new OwnerRef(type: 'project', id: 1), driveId: 1);
    $decision = app(GatePermissionDriver::class)->resolve(
        Subject::ofModel(AccessTestHelpers::user(3)),
        AccessTestHelpers::user(3),
        $scope,
    );

    expect($decision)->not->toBeNull()
        ->and($decision->role->key)->toBe(RoleRegistry::COMMENTER);

    config()->set('vaulter-drive.access.permission_driver', 'database');
    $storage = AccessTestHelpers::storage();
    $root = $storage->rootNode()->firstOrFail();
    $parent = AccessTestHelpers::folder($storage, null, 'proj');
    $middle = AccessTestHelpers::folder($storage, $parent, 'review-mid');
    $child = AccessTestHelpers::folder($storage, $middle, 'review-wall');
    AccessTestHelpers::grant($root, RoleRegistry::OWNER, subjectId: 1);
    AccessTestHelpers::grant($parent, RoleRegistry::READER, subjectId: 4);
    AccessTestHelpers::grant($middle, RoleRegistry::REVIEWER, subjectId: 4);

    $ownerAccess = app()->makeWith(AccessOperations::class, [
        'context' => DriveContext::for($storage, Actor::user(AccessTestHelpers::user(1)), 'reviewer-copy-current'),
    ]);
    $ownerAccess->grant($child->id, new GrantInput(
        subject: Subject::ofModel(AccessTestHelpers::user(1)),
        role: RoleRegistry::OWNER,
    ));
    $ownerAccess->restrictInheritance($child->id, InheritanceRestriction::CopyCurrent);

    $copied = NodeGrant::query()
        ->where('node_id', $child->id)
        ->where('subject_id', '4')
        ->firstOrFail();

    expect($copied->role_key)->toBe(RoleRegistry::COMMENTER)
        ->and(app(AccessResolver::class)->can(AccessTestHelpers::user(4), Ability::Comment, $child->refresh()))->toBeTrue()
        ->and(app(AccessResolver::class)->can(AccessTestHelpers::user(4), Ability::Download, $child->refresh()))->toBeTrue();
});

it('allows reviewer role on anyone share links', function (): void {
    config()->set('vaulter-drive.features.share_links', true);
    $storage = AccessTestHelpers::storage();
    $folder = AccessTestHelpers::folder($storage, null, 'External Review');
    AccessTestHelpers::grant($storage->rootNode()->firstOrFail(), RoleRegistry::OWNER, subjectId: 1);

    $shares = app()->makeWith(ShareOperations::class, [
        'context' => DriveContext::for($storage, Actor::user(AccessTestHelpers::user(1)), 'reviewer-share'),
    ]);

    $minted = $shares->create($folder->id, new ShareLinkInput(
        audience: ShareAudience::Anyone,
        role: RoleRegistry::REVIEWER,
    ));

    expect($minted->link->role)->toBe(RoleRegistry::REVIEWER)
        ->and($minted->link->audience)->toBe(ShareAudience::Anyone);
});
