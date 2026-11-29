<?php

declare(strict_types=1);

use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Vaulter\Drive\Access\AccessResolver;
use Vaulter\Drive\Access\PermissionDriverManager;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Access\ValueObjects\AccessExplanation;
use Vaulter\Drive\Access\ValueObjects\AccessScope;
use Vaulter\Drive\Access\ValueObjects\Decision;
use Vaulter\Drive\Access\ValueObjects\Subject;
use Vaulter\Drive\Contracts\Access\BreakGlassAuditSink;
use Vaulter\Drive\Contracts\Access\BreakGlassPolicy;
use Vaulter\Drive\Contracts\Access\PermissionDriver;
use Vaulter\Drive\Data\Snapshots\NodeSnapshot;
use Vaulter\Drive\Enums\Access\Ability;
use Vaulter\Drive\Enums\Access\Effect;
use Vaulter\Drive\Enums\Access\GrantScope;
use Vaulter\Drive\Events\Access\BreakGlassAccessed;
use Vaulter\Drive\Testing\Access\AccessTestHelpers;
use Vaulter\Drive\Testing\Fixtures\Access\RoleStubDriver;
use Vaulter\Exceptions\Support\InvalidExtensionResult;

beforeEach(function (): void {
    config()->set('vaulter-drive.access.permission_driver', 'database');
});

afterEach(function (): void {
    Carbon::setTestNow();
});

it('grants audited, TTL-bounded read-only access (View and Download) and forbids all writes', function (): void {
    Carbon::setTestNow(Carbon::parse('2026-11-30 00:00:00'));

    $storage = AccessTestHelpers::storage();
    $parent = AccessTestHelpers::folder($storage, null, 'parent');
    $walled = AccessTestHelpers::folder($storage, $parent, 'walled', inheritGrants: false);
    $actor = AccessTestHelpers::user(77);

    $auditSink = new class implements BreakGlassAuditSink
    {
        /** @var list<BreakGlassAccessed> */
        public array $events = [];

        public function record(BreakGlassAccessed $event): void
        {
            $this->events[] = $event;
        }
    };

    $expires = Carbon::now()->addMinutes(30);
    app()->instance(BreakGlassAuditSink::class, $auditSink);
    app()->instance(BreakGlassPolicy::class, new class($expires) implements BreakGlassPolicy
    {
        public function __construct(private readonly Carbon $expires) {}

        public function resolve(Authorizable $actor, AccessScope $scope, ?NodeSnapshot $node = null): ?Decision
        {
            return Decision::allowReadOnlyBreakGlass(
                expiresAt: $this->expires,
                reason: 'incident-42',
                role: (new RoleRegistry)->latest(RoleRegistry::OWNER),
            );
        }
    });

    Event::fake([BreakGlassAccessed::class]);
    $resolver = app(AccessResolver::class);

    // View and Download succeed, writes and creation stay strictly forbidden.
    expect($resolver->can($actor, Ability::View, $walled))->toBeTrue()
        ->and($resolver->can($actor, Ability::Download, $walled))->toBeTrue()
        ->and($resolver->can($actor, Ability::Create, $walled))->toBeFalse();

    config()->set('vaulter-drive.access.permission_driver', 'no_create_stub');
    app()->forgetInstance(PermissionDriverManager::class);
    app()->forgetInstance(AccessResolver::class);
    $noCreateDriver = new class implements PermissionDriver
    {
        public function resolve(Subject $subject, Authorizable $actor, AccessScope $scope): ?Decision
        {
            return null;
        }

        public function override(Authorizable $actor, AccessScope $scope): ?Effect
        {
            return null;
        }

        public function subjectsFor(Authorizable $actor): array
        {
            return [];
        }

        public function canCreateIn(Authorizable $actor, AccessScope $scope): bool
        {
            return false;
        }
    };
    app()->instance($noCreateDriver::class, $noCreateDriver);
    config()->set('vaulter-drive.access.permission_drivers.no_create_stub', $noCreateDriver::class);
    expect(app(AccessResolver::class)->canCreateIn($actor, $storage))->toBeFalse();

    config()->set('vaulter-drive.access.permission_driver', 'database');
    app()->forgetInstance(PermissionDriverManager::class);
    app()->forgetInstance(AccessResolver::class);
    $resolver = app(AccessResolver::class);

    foreach ([
        Ability::Comment,
        Ability::Edit,
        Ability::Create,
        Ability::Move,
        Ability::Copy,
        Ability::Trash,
        Ability::Restore,
        Ability::Share,
        Ability::Manage,
        Ability::Delete,
    ] as $writeAbility) {
        expect($resolver->can($actor, $writeAbility, $walled))->toBeFalse();
    }

    $explanation = $resolver->explain($actor, Ability::View, $walled);
    expect($explanation->allowed)->toBeTrue()
        ->and($explanation->reason)->toBe(AccessExplanation::REASON_BREAK_GLASS_READ_ONLY);

    Event::assertDispatched(BreakGlassAccessed::class, static fn (BreakGlassAccessed $e): bool => $e->reason === 'incident-42');
    expect($auditSink->events)->not->toBeEmpty()
        ->and($auditSink->events[0]->reason)->toBe('incident-42');

    // Expire TTL: access immediately drops to denied.
    Carbon::setTestNow($expires->copy()->addSecond());
    expect($resolver->can($actor, Ability::View, $walled))->toBeFalse()
        ->and($resolver->can($actor, Ability::Download, $walled))->toBeFalse();
});

it('preserves administrative deny override, inherit_grants = false wall, and fails closed on non-readonly break-glass', function (): void {
    $storage = AccessTestHelpers::storage();
    $top = AccessTestHelpers::folder($storage, null, 'top');
    $walled = AccessTestHelpers::folder($storage, $top, 'walled', inheritGrants: false);
    $writer = AccessTestHelpers::user(10);
    AccessTestHelpers::grant($top, RoleRegistry::WRITER, subjectId: 10, scope: GrantScope::Subtree);

    $other = AccessTestHelpers::user(11);
    app()->instance(RoleStubDriver::class, new RoleStubDriver(overrideEffect: Effect::Deny));
    config()->set('vaulter-drive.access.permission_drivers.stub', RoleStubDriver::class);
    config()->set('vaulter-drive.access.permission_driver', 'stub');
    app()->forgetInstance(PermissionDriverManager::class);
    app()->forgetInstance(AccessResolver::class);

    app()->instance(BreakGlassPolicy::class, new class implements BreakGlassPolicy
    {
        public function resolve(Authorizable $actor, AccessScope $scope, ?NodeSnapshot $node = null): ?Decision
        {
            return Decision::allowReadOnlyBreakGlass(Carbon::now()->addHour(), 'audit-override-check');
        }
    });

    $resolver = app(AccessResolver::class);
    expect($resolver->can($other, Ability::View, $walled))->toBeFalse();

    config()->set('vaulter-drive.access.permission_driver', 'database');
    app()->forgetInstance(PermissionDriverManager::class);
    app()->forgetInstance(AccessResolver::class);

    // inherit_grants = false still cuts ancestor Writer grant; writer cannot Edit walled.
    expect(app(AccessResolver::class)->can($writer, Ability::Edit, $walled))->toBeFalse();

    // Non-read-only Decision returned by BreakGlassPolicy fails closed.
    app()->instance(BreakGlassPolicy::class, new class implements BreakGlassPolicy
    {
        public function resolve(Authorizable $actor, AccessScope $scope, ?NodeSnapshot $node = null): ?Decision
        {
            return new Decision(role: (new RoleRegistry)->latest(RoleRegistry::OWNER), readOnly: false);
        }
    });
    expect(fn () => app(AccessResolver::class)->can($writer, Ability::View, $walled))
        ->toThrow(InvalidExtensionResult::class);
});
