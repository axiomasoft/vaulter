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
use Vaulter\Drive\Enums\Sharing\ShareAudience;
use Vaulter\Drive\Facades\Vaulter;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Drive\Operations\ShareOperations;
use Vaulter\Drive\Testing\Access\AccessTestHelpers;
use Vaulter\Drive\Testing\Drive\DriveTestHelpers;
use Vaulter\Testing\Fixtures\TestUser;
use Vaulter\ValueObjects\Access\OwnerRef;

it('provisions a reviewer grant, combines reader+reviewer into commenter, and mints reviewer share links', function (): void {
    config()->set('vaulter-drive.access.permission_driver', 'database');
    config()->set('vaulter-drive.features.share_links', true);

    $host = DriveTestHelpers::host();
    $system = Vaulter::drive($host)->asSystem('reviewer recipe');
    $reviewer = AccessTestHelpers::user(21);
    $folder = $system->folders()->ensurePath(['Reviews', 'External']);

    $system->access()->grant($folder->id, new GrantInput(
        subject: Subject::ofModel($reviewer),
        role: RoleRegistry::REVIEWER,
        scope: GrantScope::Subtree,
    ));

    $model = $system->nodes()->find($folder->id);
    $nodeModel = $system->model()->nodes()->whereKey($model->id)->firstOrFail();
    $resolver = app(AccessResolver::class);

    expect($resolver->can($reviewer, Ability::View, $nodeModel))->toBeTrue()
        ->and($resolver->can($reviewer, Ability::Comment, $nodeModel))->toBeTrue()
        ->and($resolver->can($reviewer, Ability::Download, $nodeModel))->toBeFalse();

    $shares = app()->makeWith(ShareOperations::class, [
        'context' => DriveContext::system($system->model(), 'reviewer share recipe'),
    ]);
    $link = $shares->create($folder->id, new ShareLinkInput(audience: ShareAudience::Anyone, role: RoleRegistry::REVIEWER));
    expect($link->link->role)->toBe(RoleRegistry::REVIEWER);

    config()->set('vaulter-drive.access.permission_driver', 'gate');
    Gate::define('vaulter.view', fn (TestUser $user): bool => $user->getKey() === 22);
    Gate::define('vaulter.review', fn (TestUser $user): bool => $user->getKey() === 22);
    $both = AccessTestHelpers::user(22);
    $decision = app(GatePermissionDriver::class)->resolve(
        Subject::ofModel($both),
        $both,
        new AccessScope(profile: 'default', driveOwner: new OwnerRef('host', '1'), driveId: $system->model()->id),
    );

    expect($decision?->role->key)->toBe(RoleRegistry::COMMENTER);
});
