<?php

declare(strict_types=1);

use Illuminate\Contracts\Auth\Access\Authorizable;
use Vaulter\AzGuard\Contracts\SubjectEnumerator;
use Vaulter\AzGuard\EnumeratingAzGuardPermissionDriver;
use Vaulter\AzGuard\Testing\FakeAzGuardGuard;
use Vaulter\AzGuard\Tests\Access\AccessTestHelpers;
use Vaulter\AzGuard\Tests\Stubs\HostGuard;
use Vaulter\Drive\Access\AccessResolver;
use Vaulter\Drive\Access\PermissionDriverManager;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Access\ValueObjects\Subject;
use Vaulter\Drive\Contracts\Access\EnumeratesRoleSubjects;
use Vaulter\Drive\Enums\Access\Ability;
use Vaulter\Drive\Enums\Access\GrantScope;

beforeEach(function (): void {
    config()->set('vaulter-drive.access.permission_driver', 'azguard_enumerating');
    app()->forgetInstance(PermissionDriverManager::class);
    app()->forgetInstance(AccessResolver::class);
});

it('registers EnumeratingAzGuardPermissionDriver under azguard_enumerating and detects EnumeratesRoleSubjects', function (): void {
    $manager = app(PermissionDriverManager::class);
    $driver = $manager->driver('azguard_enumerating');

    expect($driver)->toBeInstanceOf(EnumeratingAzGuardPermissionDriver::class)
        ->and($driver)->toBeInstanceOf(EnumeratesRoleSubjects::class)
        ->and($manager->enumeratesRoleSubjects($driver))->toBeTrue()
        ->and($manager->enumeratesRoleSubjects($manager->driver('azguard')))->toBeFalse();
});

it('expands SubjectEnumerator role subjects across inherited and inherit_grants = false nodes without duplicates', function (): void {
    app()->instance(SubjectEnumerator::class, new class implements SubjectEnumerator
    {
        public function subjectsFor(Authorizable $actor): array
        {
            return [
                Subject::ofModel($actor), // duplicate actor should be deduplicated
                new Subject('role', 'legal-counsel'),
                new Subject('role', 'legal-counsel'), // duplicate role should be deduplicated
                new Subject('team', 99),
            ];
        }
    });

    app()->forgetInstance(EnumeratingAzGuardPermissionDriver::class);
    app()->forgetInstance(PermissionDriverManager::class);
    app()->forgetInstance(AccessResolver::class);

    $storage = AccessTestHelpers::storage();
    $top = AccessTestHelpers::folder($storage, null, 'top');
    $walled = AccessTestHelpers::folder($storage, $top, 'walled', inheritGrants: false);
    $below = AccessTestHelpers::folder($storage, $walled, 'below');
    $actor = AccessTestHelpers::user(15);

    HostGuard::bind(FakeAzGuardGuard::grantingWorkspace($storage->owner_type, $storage->owner_id, 'documents.view'));
    AccessTestHelpers::grant($top, RoleRegistry::WRITER, subjectType: 'role', subjectId: 'legal-counsel', scope: GrantScope::Subtree);
    AccessTestHelpers::grant($below, RoleRegistry::COMMENTER, subjectType: 'team', subjectId: 99, scope: GrantScope::Item);

    $subjects = app(PermissionDriverManager::class)->driver('azguard_enumerating')->subjectsFor($actor);
    expect($subjects)->toHaveCount(3);

    $resolver = app(AccessResolver::class);
    expect($resolver->can($actor, Ability::Edit, $top))->toBeTrue()
        ->and($resolver->can($actor, Ability::Edit, $walled))->toBeFalse()
        ->and($resolver->can($actor, Ability::View, $walled))->toBeTrue() // AzGuard workspace grant still applies
        ->and($resolver->can($actor, Ability::Comment, $below))->toBeTrue()
        ->and($resolver->can($actor, Ability::Edit, $below))->toBeFalse();
});
