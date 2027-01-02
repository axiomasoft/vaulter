<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Vaulter\Configuration\TenancyOptions;
use Vaulter\Custody\NodeDeletionGuard;
use Vaulter\Custody\RetentionProfileRegistry;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Drive\Access\AccessResolver;
use Vaulter\Drive\Access\DriveCandidates;
use Vaulter\Drive\Access\Drivers\DatabasePermissionDriver;
use Vaulter\Drive\Access\OperationGuard;
use Vaulter\Drive\Access\PermissionDriverCatalog;
use Vaulter\Drive\Access\PermissionDriverManager;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Access\ValueObjects\AccessScope;
use Vaulter\Drive\Access\ValueObjects\Decision;
use Vaulter\Drive\Access\ValueObjects\Subject;
use Vaulter\Drive\Actions\Access\GrantNodeAccessAction;
use Vaulter\Drive\Actions\Access\RevokeNodeAccessAction;
use Vaulter\Drive\Actions\Nodes\SetNodePropertiesAction;
use Vaulter\Drive\Actions\Trash\PurgeNodeAction;
use Vaulter\Drive\Configuration\AccessOptions;
use Vaulter\Drive\Configuration\DriveOptions;
use Vaulter\Drive\Contracts\Access\BreakGlassPolicy;
use Vaulter\Drive\Contracts\Access\PermissionDriver;
use Vaulter\Drive\Data\Access\GrantInput;
use Vaulter\Drive\Data\Access\GrantNodeAccessInput;
use Vaulter\Drive\Data\Access\RevokeGrantInput;
use Vaulter\Drive\Data\Nodes\SetNodePropertiesInput;
use Vaulter\Drive\Data\Snapshots\NodeSnapshot;
use Vaulter\Drive\Data\Trash\PurgeNodeInput;
use Vaulter\Drive\Data\UploadOptions;
use Vaulter\Drive\Data\UploadSource;
use Vaulter\Drive\Enums\Access\Ability;
use Vaulter\Drive\Enums\Access\Effect;
use Vaulter\Drive\Enums\Access\GrantScope;
use Vaulter\Drive\Exceptions\Nodes\InvalidPropertiesException;
use Vaulter\Drive\Models\Access\NodeGrant;
use Vaulter\Drive\Models\FileRevision;
use Vaulter\Drive\Models\Node;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Drive\Profiles\ProfilePolicy;
use Vaulter\Drive\Profiles\ProfileRegistry;
use Vaulter\Drive\Repositories\Access\GrantReadRepository;
use Vaulter\Drive\Repositories\DriveReadRepository;
use Vaulter\Drive\Repositories\FileRevisionStoreRepository;
use Vaulter\Drive\Security\AllowNodeDeletionGuard;
use Vaulter\Drive\Tenancy\TenancyBoundary;
use Vaulter\Drive\Testing\Access\AccessTestHelpers;
use Vaulter\Drive\Testing\Drive\DriveTestHelpers;
use Vaulter\Exceptions\Custody\RetentionLockedException;
use Vaulter\ValueObjects\Access\Actor;

it('registers all statutory calendar and event-driven retention profiles and enforces monotonic extension', function (): void {
    $anchor = new DateTimeImmutable('2026-01-01T00:00:00Z');

    expect(RetentionProfileRegistry::has('STD_5Y'))->toBeTrue()
        ->and(RetentionProfileRegistry::has('INSURANCE_6Y'))->toBeTrue()
        ->and(RetentionProfileRegistry::has('PDN_CONSENT_3Y'))->toBeTrue()
        ->and(RetentionProfileRegistry::has('HR_50Y'))->toBeTrue()
        ->and(RetentionProfileRegistry::has('HR_75Y'))->toBeTrue()
        ->and(RetentionProfileRegistry::has('FIXED_ASSET_5Y_POST_EXIT'))->toBeTrue()
        ->and(RetentionProfileRegistry::has('TAX_LOSS_CARRY_15Y'))->toBeTrue()
        ->and(RetentionProfileRegistry::has('NK283_LOSS_CARRYFORWARD'))->toBeTrue()
        ->and(RetentionProfileRegistry::has('TAX_AUDIT_ART89_93_HOLD'))->toBeTrue()
        ->and(RetentionProfileRegistry::has('LITIGATION_HOLD'))->toBeTrue();

    $std5 = RetentionProfileRegistry::computeRetainUntil('STD_5Y', $anchor);
    $hr50 = RetentionProfileRegistry::computeRetainUntil('HR_50Y', $anchor);
    expect($std5?->format('Y-m-d'))->toBe('2031-01-01')
        ->and($hr50?->format('Y-m-d'))->toBe('2076-01-01');

    // Open-ended event profiles keep retention_until === null until release event + tail years.
    expect(RetentionProfileRegistry::computeRetainUntil('FIXED_ASSET_5Y_POST_EXIT', $anchor))->toBeNull()
        ->and(RetentionProfileRegistry::computeRetainUntil('TAX_LOSS_CARRY_15Y', $anchor))->toBeNull()
        ->and(RetentionProfileRegistry::computeRetainUntil('NK283_LOSS_CARRYFORWARD', $anchor))->toBeNull()
        ->and(RetentionProfileRegistry::computeRetainUntil('TAX_AUDIT_ART89_93_HOLD', $anchor))->toBeNull()
        ->and(RetentionProfileRegistry::computeRetainUntil('LITIGATION_HOLD', $anchor))->toBeNull();

    $released = RetentionProfileRegistry::computeRetainUntil(
        'FIXED_ASSET_5Y_POST_EXIT',
        $anchor,
        new DateTimeImmutable('2030-06-15T00:00:00Z'),
    );
    expect($released?->format('Y-m-d'))->toBe('2035-06-15');

    // Extending STD_5Y -> HR_50Y succeeds with max(current, proposed).
    $extended = RetentionProfileRegistry::enforceMonotonicProfileTransition('STD_5Y', $std5, 'HR_50Y', $anchor);
    expect($extended?->format('Y-m-d'))->toBe('2076-01-01');

    // Downgrading HR_50Y -> STD_5Y MUST fail deterministically.
    expect(fn (): ?DateTimeImmutable => RetentionProfileRegistry::enforceMonotonicProfileTransition('HR_50Y', $hr50, 'STD_5Y', $anchor))
        ->toThrow(InvalidArgumentException::class, 'Monotonic retention violation');

    // Clearing retention_until or downgrading open-ended hold MUST fail deterministically.
    expect(fn (): ?DateTimeImmutable => RetentionProfileRegistry::enforceMonotonicExtension($hr50, null))
        ->toThrow(InvalidArgumentException::class);
    expect(fn (): ?DateTimeImmutable => RetentionProfileRegistry::enforceMonotonicExtension(null, $std5, currentOpenEnded: true, proposedOpenEnded: false))
        ->toThrow(InvalidArgumentException::class);
});

it('blocks delete, new version overwrite, supersede, restore, and in-place .sig.vN revision append with HTTP 423 ERR_LEGAL_HOLD under active holds', function (): void {
    $guard = new NodeDeletionGuard;
    $now = new DateTimeImmutable('2026-12-05T12:00:00Z');

    $activeHolds = [
        'STD_5Y' => ['retention_profile' => 'STD_5Y', 'retention_until' => '2031-12-31T23:59:59Z'],
        'HR_50Y' => ['retention_profile' => 'HR_50Y', 'retention_until' => '2076-12-31T23:59:59Z'],
        'LITIGATION_HOLD' => ['retention_profile' => 'LITIGATION_HOLD', 'litigation_hold' => true],
        'FIXED_ASSET_5Y_POST_EXIT' => ['retention_profile' => 'FIXED_ASSET_5Y_POST_EXIT', 'retention_until' => null, 'open_ended_until_event' => true],
        'TAX_AUDIT_ART89_93_HOLD' => ['retention_profile' => 'TAX_AUDIT_ART89_93_HOLD', 'retention_until' => null],
    ];

    foreach ($activeHolds as $label => $state) {
        foreach ([
            'delete' => fn () => $guard->assertDeletable($state, $now),
            'commit_new_version' => fn () => $guard->assertRevisionCommitAllowed($state, $now, 'upd-503.xml', false),
            'sig_vN_without_separate_cas_node' => fn () => $guard->assertRevisionCommitAllowed($state, $now, 'invoice-001.xml.sig.v2', appendOnlyEvidence: true),
            'supersede' => fn () => $guard->assertRevisionCommitAllowed($state, $now, operation: NodeDeletionGuard::OPERATION_SUPERSEDE_REVISION),
            'supersede_sig_vN_flag_bypass' => fn () => $guard->assertRevisionCommitAllowed($state, $now, 'invoice-001.xml.sig.v2', appendOnlyEvidence: true, operation: NodeDeletionGuard::OPERATION_SUPERSEDE_REVISION, isNewSeparateCasNode: true),
            'restore' => fn () => $guard->assertRevisionRestoreAllowed($state, $now),
        ] as $op => $callable) {
            try {
                $callable();
                test()->fail("Expected HTTP 423 ERR_LEGAL_HOLD for [{$label}] operation [{$op}].");
            } catch (RetentionLockedException $e) {
                expect($e)->toBeInstanceOf(HttpException::class)
                    ->and($e->getStatusCode())->toBe(423)
                    ->and($e->getMessage())->toContain('ERR_LEGAL_HOLD')
                    ->and($e->problemCode())->toBe('retention_locked')
                    ->and($e->errorDescriptor()->code)->toBe('vaulter.retention_locked')
                    ->and($e->errorDescriptor()->details)->toBe($e->problemDetails())
                    ->and($e->getHeaders())->toBe([]);
            }
        }

        // Append-only CAdES-A restamped signature `.sig.vN` is permitted ONLY when creating a new separate CAS evidence node.
        $guard->assertRevisionCommitAllowed(
            $state,
            $now,
            'invoice-001.xml.sig.v2',
            appendOnlyEvidence: true,
            isNewSeparateCasNode: true,
        );
    }

    // Expired retention without litigation or open-ended holds allows deletion cleanly.
    $expiredState = [
        'retention_profile' => 'STD_5Y',
        'retention_until' => '2026-01-01T00:00:00Z',
        'litigation_hold' => false,
        'open_ended_until_event' => false,
    ];
    expect($guard->evaluate($expiredState, $now)['locked'])->toBeFalse();
    $guard->assertDeletable($expiredState, $now);
    $guard->assertRevisionRestoreAllowed($expiredState, $now);
});

it('enforces unconditional retention_until monotonicity and confirmed non-future event releases in NodeDeletionGuard', function (): void {
    $guard = new NodeDeletionGuard;
    $now = new DateTimeImmutable('2026-12-05T12:00:00Z');

    $currentHr50 = [
        'retention_profile' => 'HR_50Y',
        'retention_until' => '2076-12-31T23:59:59Z',
        'litigation_hold' => false,
    ];

    // Monotonic extension (keeping or increasing retention_until) succeeds, including adding litigation_hold.
    $guard->assertCustodyTransitionAllowed($currentHr50, [
        'retention_profile' => 'HR_75Y',
        'retention_until' => '2101-12-31T23:59:59Z',
    ], $now);
    $guard->assertCustodyTransitionAllowed($currentHr50, [
        'retention_profile' => 'HR_50Y',
        'retention_until' => '2076-12-31T23:59:59Z',
        'litigation_hold' => true,
    ], $now);

    // B2 (R2): Shortening or clearing retention_until MUST ALWAYS fail with HTTP 423 —
    // even when proposed state enables litigation_hold or open_ended_until_event!
    foreach ([
        'shorten_calendar' => [
            'retention_profile' => 'HR_50Y',
            'retention_until' => '2031-12-31T23:59:59Z',
        ],
        'downgrade_profile' => [
            'retention_profile' => 'STD_5Y',
            'retention_until' => '2076-12-31T23:59:59Z',
        ],
        'shorten_with_litigation_hold' => [
            'retention_profile' => 'HR_50Y',
            'retention_until' => '2027-01-01T00:00:00Z',
            'litigation_hold' => true,
        ],
        'clear_until_with_litigation_hold' => [
            'retention_profile' => 'LITIGATION_HOLD',
            'litigation_hold' => true,
        ],
        'shorten_with_open_ended' => [
            'retention_profile' => 'FIXED_ASSET_5Y_POST_EXIT',
            'retention_until' => '2027-01-01T00:00:00Z',
            'open_ended_until_event' => true,
        ],
        'clear_until_with_open_ended' => [
            'retention_profile' => 'FIXED_ASSET_5Y_POST_EXIT',
            'open_ended_until_event' => true,
        ],
    ] as $case => $proposed) {
        try {
            $guard->assertCustodyTransitionAllowed($currentHr50, $proposed, $now);
            test()->fail("Expected HTTP 423 ERR_LEGAL_HOLD for custody transition case [{$case}].");
        } catch (HttpException $e) {
            expect($e->getStatusCode())->toBe(423)
                ->and($e->getMessage())->toContain('ERR_LEGAL_HOLD')
                ->and($e->getMessage())->toContain('vaulter.custody.retention_locked');
        }
    }

    // Litigation hold cannot be removed once set.
    try {
        $guard->assertCustodyTransitionAllowed(
            ['retention_profile' => 'HR_50Y', 'retention_until' => '2076-12-31T23:59:59Z', 'litigation_hold' => true],
            ['retention_profile' => 'HR_50Y', 'retention_until' => '2076-12-31T23:59:59Z', 'litigation_hold' => false],
            $now,
        );
        test()->fail('Expected HTTP 423 ERR_LEGAL_HOLD when removing litigation_hold.');
    } catch (HttpException $e) {
        expect($e->getStatusCode())->toBe(423)
            ->and($e->getMessage())->toContain('ERR_LEGAL_HOLD');
    }

    // B2 (R2): Event-driven open-ended hold CANNOT be transitioned to a finite horizon via a future
    // event_released_at OR without explicit eventReleaseConfirmed = true.
    $openEvent = [
        'retention_profile' => 'FIXED_ASSET_5Y_POST_EXIT',
        'open_ended_until_event' => true,
    ];
    foreach ([
        'unconfirmed_past_release' => [
            'proposed' => [
                'retention_profile' => 'FIXED_ASSET_5Y_POST_EXIT',
                'open_ended_until_event' => false,
                'event_released_at' => '2026-12-01T00:00:00Z',
                'retention_until' => '2031-12-01T00:00:00Z',
            ],
            'confirmed' => false,
        ],
        'unconfirmed_future_release' => [
            'proposed' => [
                'retention_profile' => 'FIXED_ASSET_5Y_POST_EXIT',
                'open_ended_until_event' => false,
                'event_released_at' => '2027-06-01T00:00:00Z',
                'retention_until' => '2032-06-01T00:00:00Z',
            ],
            'confirmed' => false,
        ],
        'confirmed_future_release_must_fail' => [
            'proposed' => [
                'retention_profile' => 'FIXED_ASSET_5Y_POST_EXIT',
                'open_ended_until_event' => false,
                'event_released_at' => '2027-06-01T00:00:00Z',
                'retention_until' => '2032-06-01T00:00:00Z',
            ],
            'confirmed' => true,
        ],
        'confirmed_past_release_with_short_tail' => [
            'proposed' => [
                'retention_profile' => 'FIXED_ASSET_5Y_POST_EXIT',
                'open_ended_until_event' => false,
                'event_released_at' => '2026-12-01T00:00:00Z',
                'retention_until' => '2029-12-01T00:00:00Z',
            ],
            'confirmed' => true,
        ],
        'replace_with_calendar_profile' => [
            'proposed' => [
                'retention_profile' => 'STD_5Y',
                'open_ended_until_event' => false,
                'retention_until' => '2031-12-31T23:59:59Z',
            ],
            'confirmed' => true,
        ],
    ] as $case => $spec) {
        try {
            $guard->assertCustodyTransitionAllowed($openEvent, $spec['proposed'], $now, eventReleaseConfirmed: $spec['confirmed']);
            test()->fail("Expected HTTP 423 ERR_LEGAL_HOLD for event hold transition case [{$case}].");
        } catch (HttpException $e) {
            expect($e->getStatusCode())->toBe(423)
                ->and($e->getMessage())->toContain('ERR_LEGAL_HOLD');
        }
    }

    // Confirmed event release that has already occurred (event_released_at <= nowUtc) with full 5y tail succeeds.
    $guard->assertCustodyTransitionAllowed(
        $openEvent,
        [
            'retention_profile' => 'FIXED_ASSET_5Y_POST_EXIT',
            'open_ended_until_event' => false,
            'event_released_at' => '2026-12-01T00:00:00Z',
            'retention_until' => '2031-12-01T00:00:00Z',
        ],
        $now,
        eventReleaseConfirmed: true,
    );

    // Evaluate also stays locked if a future event_released_at is persisted.
    expect($guard->evaluate([
        'retention_profile' => 'FIXED_ASSET_5Y_POST_EXIT',
        'event_released_at' => '2027-06-01T00:00:00Z',
    ], $now)['locked'])->toBeTrue();
});

it('loads persisted node custody state in FileRevisionStoreRepository (ignoring spoofed caller state), blocks .sig.vN revision appends on held files, and guards RestoreFileRevisionAction', function (): void {
    $config = DriveOptions::fromArray([], 'vaulter-drive');
    $database = app(VaulterDatabase::class);
    $repository = new FileRevisionStoreRepository($config, $database, new NodeDeletionGuard);
    $now = new DateTimeImmutable('2026-12-05T12:00:00Z');

    // End-to-end DB-backed file node sealed under STD_5Y statutory retention hold.
    DriveTestHelpers::insideOperation();
    $drive = DriveTestHelpers::drive();
    $uploaded = $drive->files()->upload(UploadSource::fromString('<xml>v1</xml>', 'upd-503.xml'), new UploadOptions);
    $drive->files()->addRevision($uploaded, UploadSource::fromString('<xml>v2</xml>', 'upd-503.xml'));

    $nodeModel = DriveTestHelpers::model($uploaded);
    $staleFile = $nodeModel->file()->with('node')->firstOrFail();
    $staleRevision = $staleFile->versions()->with('file.node')->orderBy('number')->firstOrFail();

    // Seal node in DB AFTER $staleFile and $staleRevision were already loaded with empty properties.
    $nodeModel->forceFill([
        'properties' => [
            'custody' => [
                'retention_profile' => 'STD_5Y',
                'retention_until' => '2099-12-31T23:59:59Z',
                'litigation_hold' => false,
            ],
        ],
    ])->save();

    $spoofedExpiredState = [
        'retention_profile' => 'STD_5Y',
        'retention_until' => '2020-01-01T00:00:00Z',
        'litigation_hold' => false,
    ];

    // Repository MUST ignore spoofed caller custodyState and stale in-memory relations,
    // and MUST block `.sig.vN` revision appends onto an already-held file node.
    $blockedRepositoryCalls = [
        'create_spoofed_expired' => fn (): FileRevision => $repository->create(['file_id' => $staleFile->id, 'number' => 3, 'original_name' => 'upd.xml'], $spoofedExpiredState, $now),
        'create_spoofed_empty' => fn (): FileRevision => $repository->create(['file_id' => $staleFile->id, 'number' => 3, 'original_name' => 'upd.xml'], [], $now),
        'create_sig_vN_on_held_file' => fn (): FileRevision => $repository->create(['file_id' => $staleFile->id, 'number' => 3, 'original_name' => 'upd-503.xml.sig.v2'], null, $now, appendOnlyEvidence: true),
        'commitNewVersion_spoofed' => fn (): FileRevision => $repository->commitNewVersion($staleFile, ['file_id' => $staleFile->id, 'number' => 3, 'original_name' => 'upd.xml'], $spoofedExpiredState, $now),
        'commitNewVersion_sig_vN' => fn (): FileRevision => $repository->commitNewVersion($staleFile, ['file_id' => $staleFile->id, 'number' => 3, 'original_name' => 'upd-503.xml.sig.v2'], null, $now, appendOnlyEvidence: true),
        'markSuperseded_spoofed' => fn (): FileRevision => $repository->markSuperseded($staleRevision, $spoofedExpiredState, $now),
        'delete_spoofed' => fn () => $repository->delete($staleRevision, $spoofedExpiredState, $now),
    ];

    foreach ($blockedRepositoryCalls as $label => $call) {
        try {
            $call();
            test()->fail("Expected HTTP 423 ERR_LEGAL_HOLD from FileRevisionStoreRepository for [{$label}].");
        } catch (HttpException $e) {
            expect($e->getStatusCode())->toBe(423)
                ->and($e->getMessage())->toContain('ERR_LEGAL_HOLD');
        }
    }

    // RestoreFileRevisionAction::execute on the held file MUST fail with HTTP 423 ERR_LEGAL_HOLD.
    try {
        $drive->files()->restoreRevision($uploaded, (string) $staleRevision->id);
        test()->fail('Expected HTTP 423 ERR_LEGAL_HOLD when restoring a held file revision.');
    } catch (HttpException $e) {
        expect($e->getStatusCode())->toBe(423)
            ->and($e->getMessage())->toContain('ERR_LEGAL_HOLD')
            ->and($e->getMessage())->toContain('vaulter.custody.retention_locked');
    }

    // Adding a new revision (even named `.sig.v2`) onto the held file via Drive API MUST be blocked with HTTP 423.
    foreach (['upd-503.xml', 'upd-503.xml.sig.v2'] as $filename) {
        try {
            $drive->files()->addRevision($uploaded, UploadSource::fromString('<xml>tamper</xml>', $filename));
            test()->fail("Expected HTTP 423 ERR_LEGAL_HOLD when adding revision [{$filename}] onto a held file.");
        } catch (HttpException $e) {
            expect($e->getStatusCode())->toBe(423)
                ->and($e->getMessage())->toContain('ERR_LEGAL_HOLD');
        }
    }

    // Uploading a CAdES-A `.sig.v2` evidence artifact as a NEW separate CAS file node succeeds without mutating the held file.
    $evidenceNode = $drive->files()->upload(UploadSource::fromString('cades-a-restamp-v2', 'upd-503.xml.sig.v2'), new UploadOptions);
    expect($evidenceNode->id)->not->toBe($uploaded->id)
        ->and($nodeModel->refresh()->file()->firstOrFail()->revision_count)->toBe(2);

    // Once retention expires (in the past) and no litigation hold is active, restore succeeds cleanly.
    $nodeModel->forceFill([
        'properties' => [
            'custody' => [
                'retention_profile' => 'STD_5Y',
                'retention_until' => '2020-01-01T00:00:00Z',
                'litigation_hold' => false,
            ],
        ],
    ])->save();

    $restored = $drive->files()->restoreRevision($uploaded, (string) $staleRevision->id);
    expect($restored->number)->toBe(3);
});

it('enforces mandatory drive_id and live fail-closed grant lookup with revocation on Claim-Check FileRevision resolution', function (): void {
    DriveTestHelpers::insideOperation();
    config()->set('vaulter-drive.access.permission_driver', 'database');

    $drive = DriveTestHelpers::drive();
    $driveModel = $drive->model();
    $uploaded = $drive->files()->upload(UploadSource::fromString('<xml>claim-check</xml>', 'claim.xml'), new UploadOptions);
    $node = DriveTestHelpers::model($uploaded);
    $file = $node->file()->firstOrFail();
    $revision = $file->currentRevision()->firstOrFail();

    // Stamp tenant_id across drive, node, file, and revision.
    $tenantId = 1001;
    DB::table($driveModel->getTable())->where('id', $driveModel->id)->update(['tenant_id' => $tenantId]);
    DB::table($node->getTable())->where('id', $node->id)->update(['tenant_id' => $tenantId]);
    DB::table($file->getTable())->where('id', $file->id)->update(['tenant_id' => $tenantId]);
    DB::table($revision->getTable())->where('id', $revision->id)->update(['tenant_id' => $tenantId]);

    $driveModel->refresh();
    $node->refresh();
    $revision->refresh();

    $actor = AccessTestHelpers::user(id: 501);
    $subject = Subject::ofModel($actor);

    // 1. Default invocation with NO grant context MUST fail CLOSED (no hasActiveGrant = true default!).
    expect(fn (): FileRevision => FileRevision::resolveClaimCheck($revision, $tenantId, $driveModel->id))
        ->toThrow(HttpException::class, 'ERR_CLAIM_CHECK_GRANT_REVOKED')
        ->and(fn (): FileRevision => FileRevision::findForClaimCheck($revision->id, $tenantId, $driveModel->id))
        ->toThrow(HttpException::class, 'ERR_CLAIM_CHECK_GRANT_REVOKED');

    // 2. Actor without a grant MUST fail CLOSED with 403 ERR_CLAIM_CHECK_GRANT_REVOKED.
    expect(fn (): FileRevision => FileRevision::findForClaimCheck($revision->id, $tenantId, $driveModel->id, $actor))
        ->toThrow(HttpException::class, 'ERR_CLAIM_CHECK_GRANT_REVOKED')
        ->and(fn (): FileRevision => FileRevision::resolveClaimCheck($revision, $tenantId, $driveModel->id, $subject))
        ->toThrow(HttpException::class, 'ERR_CLAIM_CHECK_GRANT_REVOKED');

    // 2b. M1 (R2): AccessResolver allowing View ONLY via override(Allow), driver Decision, or BreakGlassPolicy
    // without a live NodeGrant MUST STILL fail CLOSED with 403 ERR_CLAIM_CHECK_GRANT_REVOKED!
    $makeResolver = static function (PermissionDriver $driver, ?BreakGlassPolicy $breakGlass = null): AccessResolver {
        $driveOptions = app(DriveOptions::class);
        $driverClass = $driver::class;
        app()->instance($driverClass, $driver);
        $customAccessOptions = new AccessOptions(
            permissionDriver: 'database',
            permissionDrivers: [
                'database' => $driverClass,
            ],
        );
        $container = new Container;
        $container->instance(AccessOptions::class, $customAccessOptions);
        $container->instance(ProfileRegistry::class, app(ProfileRegistry::class));
        $container->instance(PermissionDriverCatalog::class, app(PermissionDriverCatalog::class));
        $container->instance(DatabasePermissionDriver::class, $driver);
        $container->instance($driverClass, $driver);
        $manager = new PermissionDriverManager($customAccessOptions, $container, false);

        return new AccessResolver(
            vaulterConfig: $driveOptions,
            drivers: $manager,
            grants: app(GrantReadRepository::class),
            storages: app(DriveReadRepository::class),
            tenancy: app(TenancyOptions::class),
            boundary: app(TenancyBoundary::class),
            profilePolicy: app(ProfilePolicy::class),
            candidates: app(DriveCandidates::class),
            breakGlass: $breakGlass,
        );
    };

    $overrideAllowDriver = new class implements PermissionDriver
    {
        public function resolve(Subject $subject, Authorizable $actor, AccessScope $scope): ?Decision
        {
            return null;
        }

        public function override(Authorizable $actor, AccessScope $scope): ?Effect
        {
            return Effect::Allow;
        }

        public function subjectsFor(Authorizable $actor): array
        {
            return [Subject::ofModel($actor)];
        }

        public function canCreateIn(Authorizable $actor, AccessScope $scope): bool
        {
            return true;
        }
    };
    $overrideResolver = $makeResolver($overrideAllowDriver);
    expect($overrideResolver->can($actor, Ability::View, $node))->toBeTrue()
        ->and(fn (): FileRevision => FileRevision::resolveClaimCheck($revision, $tenantId, $driveModel->id, $actor, $overrideResolver))
        ->toThrow(HttpException::class, 'ERR_CLAIM_CHECK_GRANT_REVOKED');

    $driverDecisionDriver = new class implements PermissionDriver
    {
        public function resolve(Subject $subject, Authorizable $actor, AccessScope $scope): ?Decision
        {
            return new Decision(role: (new RoleRegistry)->latest(RoleRegistry::READER));
        }

        public function override(Authorizable $actor, AccessScope $scope): ?Effect
        {
            return null;
        }

        public function subjectsFor(Authorizable $actor): array
        {
            return [Subject::ofModel($actor)];
        }

        public function canCreateIn(Authorizable $actor, AccessScope $scope): bool
        {
            return true;
        }
    };
    $driverDecisionResolver = $makeResolver($driverDecisionDriver);
    expect($driverDecisionResolver->can($actor, Ability::View, $node))->toBeTrue()
        ->and(fn (): FileRevision => FileRevision::resolveClaimCheck($revision, $tenantId, $driveModel->id, $actor, $driverDecisionResolver))
        ->toThrow(HttpException::class, 'ERR_CLAIM_CHECK_GRANT_REVOKED');

    $breakGlassDriver = new class implements PermissionDriver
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
            return [Subject::ofModel($actor)];
        }

        public function canCreateIn(Authorizable $actor, AccessScope $scope): bool
        {
            return false;
        }
    };
    $breakGlassPolicy = new class implements BreakGlassPolicy
    {
        public function resolve(Authorizable $actor, AccessScope $scope, ?NodeSnapshot $node = null): ?Decision
        {
            return Decision::allowReadOnlyBreakGlass(
                expiresAt: new DateTimeImmutable('+10 minutes'),
                reason: 'incident-investigation',
                role: (new RoleRegistry)->latest(RoleRegistry::READER),
            );
        }
    };
    $breakGlassResolver = $makeResolver($breakGlassDriver, $breakGlassPolicy);
    expect($breakGlassResolver->can($actor, Ability::View, $node))->toBeTrue()
        ->and(fn (): FileRevision => FileRevision::resolveClaimCheck($revision, $tenantId, $driveModel->id, $actor, $breakGlassResolver))
        ->toThrow(HttpException::class, 'ERR_CLAIM_CHECK_GRANT_REVOKED');

    // 3. Grant real access via GrantNodeAccessAction: Claim-Check resolution succeeds for actor & subject.
    $grant = app(GrantNodeAccessAction::class)->execute(
        context: DriveContext::system($driveModel, 'fixture'),
        input: new GrantNodeAccessInput(
            node: $node,
            grant: new GrantInput(subject: $subject, role: RoleRegistry::READER, scope: GrantScope::Item),
        ),
    );
    DB::table($grant->getTable())->where('id', $grant->id)->update(['tenant_id' => $tenantId]);

    expect(FileRevision::findForClaimCheck($revision->id, $tenantId, $driveModel->id, $actor)->id)->toBe($revision->id)
        ->and(FileRevision::resolveClaimCheck($revision, $tenantId, $driveModel->id, $subject)->id)->toBe($revision->id)
        ->and(FileRevision::query()->forClaimCheck($revision->id, $tenantId, $driveModel->id)->first()?->id)->toBe($revision->id)
        ->and(FileRevision::query()->forClaimCheck($revision->id, $tenantId, '999999')->first())->toBeNull()
        ->and(FileRevision::query()->forClaimCheck($revision->id, 1002, $driveModel->id)->first())->toBeNull();

    // 4. Cross-tenant, cross-drive, and empty drive_id dereferences fail closed with 403 even with an active grant.
    expect(fn (): FileRevision => FileRevision::findForClaimCheck($revision->id, 1002, $driveModel->id, $actor))
        ->toThrow(HttpException::class, 'ERR_CLAIM_CHECK_TENANT_MISMATCH')
        ->and(fn (): FileRevision => FileRevision::findForClaimCheck($revision->id, $tenantId, '999999', $actor))
        ->toThrow(HttpException::class, 'ERR_CLAIM_CHECK_DRIVE_MISMATCH')
        ->and(fn (): FileRevision => FileRevision::findForClaimCheck($revision->id, $tenantId, '', $actor))
        ->toThrow(HttpException::class, 'ERR_CLAIM_CHECK_DRIVE_MISMATCH');

    // 5. Revoke the real grant via RevokeNodeAccessAction: Claim-Check resolution MUST immediately fail with 403,
    // even under driverDecisionResolver or breakGlassResolver!
    $revokedCount = app(RevokeNodeAccessAction::class)->execute(
        context: DriveContext::system($driveModel, 'fixture'),
        input: new RevokeGrantInput(node: $node, grant: NodeGrant::query()->findOrFail($grant->id)),
    );
    expect($revokedCount)->toBe(1)
        ->and(fn (): FileRevision => FileRevision::findForClaimCheck($revision->id, $tenantId, $driveModel->id, $actor))
        ->toThrow(HttpException::class, 'ERR_CLAIM_CHECK_GRANT_REVOKED')
        ->and(fn (): FileRevision => FileRevision::resolveClaimCheck($revision, $tenantId, $driveModel->id, $actor, $driverDecisionResolver))
        ->toThrow(HttpException::class, 'ERR_CLAIM_CHECK_GRANT_REVOKED')
        ->and(fn (): FileRevision => FileRevision::resolveClaimCheck($revision, $tenantId, $driveModel->id, $subject))
        ->toThrow(HttpException::class, 'ERR_CLAIM_CHECK_GRANT_REVOKED');

    // 6. Expired grant MUST also fail closed with 403 ERR_CLAIM_CHECK_GRANT_REVOKED.
    $expiredActor = AccessTestHelpers::user(id: 502);
    $expiredSubject = Subject::ofModel($expiredActor);
    $expiredGrant = app(GrantNodeAccessAction::class)->execute(
        context: DriveContext::system($driveModel, 'fixture'),
        input: new GrantNodeAccessInput(
            node: $node,
            grant: new GrantInput(
                subject: $expiredSubject,
                role: RoleRegistry::READER,
                scope: GrantScope::Item,
                expiresAt: Carbon::now()->subMinute(),
            ),
        ),
    );
    DB::table($expiredGrant->getTable())->where('id', $expiredGrant->id)->update(['tenant_id' => $tenantId]);

    expect(fn (): FileRevision => FileRevision::findForClaimCheck($revision->id, $tenantId, $driveModel->id, $expiredActor))
        ->toThrow(HttpException::class, 'ERR_CLAIM_CHECK_GRANT_REVOKED')
        ->and(fn (): FileRevision => FileRevision::resolveClaimCheck($revision, $tenantId, $driveModel->id, $expiredSubject))
        ->toThrow(HttpException::class, 'ERR_CLAIM_CHECK_GRANT_REVOKED');
});

it('ships hermetic networkless Typst 0.15.1 render pool and fails closed when bwrap is unavailable', function (): void {
    $poolDir = dirname(__DIR__, 4).'/workers/typst-render-pool';
    if (!is_dir($poolDir)) {
        test()->markTestSkipped('Monorepo workers/typst-render-pool directory is not present in isolated package checkout.');
    }

    $config = file_get_contents($poolDir.'/pool.toml');
    $scriptPath = $poolDir.'/render.sh';
    $script = file_get_contents($scriptPath);

    expect($config)->toBeString()
        ->toContain('version = "0.15.1"')
        ->toContain('PackagePolicy::deny_all()')
        ->toContain('network_access = false')
        ->toContain('fail_closed_without_bwrap = true')
        ->toContain('PDF/A-2u')
        ->toContain('PDF/A-3u')
        ->and($script)->toBeString()
        ->toContain('--unshare-net')
        ->toContain('--ignore-system-fonts')
        ->toContain('--pdf-standard')
        ->toContain('ERR_TYPST_SANDBOX_UNAVAILABLE')
        ->not->toContain('VAULTER_TYPST_DISABLE_BWRAP')
        ->not->toContain('exec "${CMD[@]}"');

    // Real execution test: construct an isolated PATH with a fake `typst` binary and NO `bwrap`.
    $tmpDir = sys_get_temp_dir().'/vaulter-typst-test-'.bin2hex(random_bytes(8));
    $binDir = $tmpDir.'/bin';
    $fontDir = $tmpDir.'/fonts';
    mkdir($binDir, 0700, true);
    mkdir($fontDir, 0700, true);

    try {
        foreach (['dirname', 'mktemp', 'rm'] as $tool) {
            $resolved = trim((string) shell_exec('command -v '.escapeshellarg($tool)));
            if ($resolved !== '' && is_file($resolved)) {
                symlink($resolved, $binDir.'/'.$tool);
            }
        }

        $markerFile = $tmpDir.'/typst-was-executed.marker';
        $fakeTypst = $binDir.'/typst';
        file_put_contents(
            $fakeTypst,
            "#!/usr/bin/env bash\necho UNSANDBOXED > ".escapeshellarg($markerFile)."\nexit 0\n",
        );
        chmod($fakeTypst, 0755);

        $inputFile = $tmpDir.'/invoice.typ';
        $outputFile = $tmpDir.'/invoice.pdf';
        file_put_contents($inputFile, '= Hello');

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $env = [
            'PATH' => $binDir,
            'TMPDIR' => $tmpDir,
            'TYPST_BIN' => $fakeTypst,
            'VAULTER_TYPST_DISABLE_BWRAP' => '1',
        ];

        $bashBin = trim((string) shell_exec('command -v bash')) ?: '/bin/bash';
        $process = proc_open(
            [$bashBin, $scriptPath, 'a-2u', $inputFile, $outputFile, $fontDir, $tmpDir],
            $descriptors,
            $pipes,
            $tmpDir,
            $env,
        );
        expect($process)->not->toBeFalse();

        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        expect($exitCode)->toBe(69)
            ->and($stderr)->toContain('ERR_TYPST_SANDBOX_UNAVAILABLE')
            ->and($stderr)->toContain('--unshare-net')
            ->and(file_exists($markerFile))->toBeFalse()
            ->and(file_exists($outputFile))->toBeFalse();
    } finally {
        foreach (glob($binDir.'/*') ?: [] as $entry) {
            @unlink($entry);
        }
        @rmdir($binDir);
        @rmdir($fontDir);
        foreach (glob($tmpDir.'/*') ?: [] as $entry) {
            @unlink($entry);
        }
        @rmdir($tmpDir);
    }
});

it('enforces custody transition monotonicity in SetNodePropertiesAction and blocks subtree purge with child holds under default AllowNodeDeletionGuard', function (): void {
    DriveTestHelpers::insideOperation();
    $drive = DriveTestHelpers::drive();
    $driveModel = $drive->model();

    $folder = $drive->folders()->create('accounting-2026');
    $child = $drive->files()->upload(
        UploadSource::fromString('<upd>invoice</upd>', 'invoice-2026.xml'),
        new UploadOptions(parent: $folder),
    );
    $folderModel = DriveTestHelpers::model($folder);
    $childModel = DriveTestHelpers::model($child);

    $setProps = app(SetNodePropertiesAction::class);
    $systemContext = DriveContext::system($driveModel, 'custody-policy');

    // 1. System actor can establish initial custody retention via SetNodePropertiesAction.
    $updated = $setProps->execute($systemContext, new SetNodePropertiesInput(
        node: $childModel,
        namespace: 'custody',
        set: [
            'retention_profile' => 'STD_5Y',
            'anchor_at' => '2020-01-01T00:00:00Z', // Removing the explicit horizon would shorten retention.
            'retention_until' => '2035-12-31T23:59:59Z',
            'litigation_hold' => 'false',
        ],
    ));
    expect($updated->properties['custody']['retention_until'] ?? null)->toBe('2035-12-31T23:59:59Z');

    // 2. Shortening retention_until via SetNodePropertiesAction MUST fail with HTTP 423 ERR_LEGAL_HOLD.
    try {
        $setProps->execute($systemContext, new SetNodePropertiesInput(
            node: $childModel,
            namespace: 'custody',
            set: [
                'retention_until' => '2030-01-01T00:00:00Z',
            ],
        ));
        test()->fail('Expected SetNodePropertiesAction to reject retention shortening with HTTP 423.');
    } catch (HttpException $e) {
        expect($e->getStatusCode())->toBe(423)
            ->and($e->getMessage())->toContain('ERR_LEGAL_HOLD');
    }

    // 3. Unsetting retention_until via SetNodePropertiesAction MUST fail with HTTP 423 ERR_LEGAL_HOLD.
    try {
        $setProps->execute($systemContext, new SetNodePropertiesInput(
            node: $childModel,
            namespace: 'custody',
            set: [],
            unset: ['retention_until'],
        ));
        test()->fail('Expected SetNodePropertiesAction to reject unsetting retention_until with HTTP 423.');
    } catch (HttpException $e) {
        expect($e->getStatusCode())->toBe(423)
            ->and($e->getMessage())->toContain('ERR_LEGAL_HOLD');
    }

    // 4. Non-system actor cannot write custody namespace via SetNodePropertiesAction.
    $userContext = DriveContext::for($driveModel, Actor::user(AccessTestHelpers::user(id: 777)), 'corr-custody-user');
    expect(fn () => $setProps->execute($userContext, new SetNodePropertiesInput(
        node: $childModel,
        namespace: 'custody',
        set: ['retention_until' => '2040-12-31T23:59:59Z'],
    )))->toThrow(InvalidPropertiesException::class);

    // 5. Monotonic extension by system actor succeeds and persists.
    $extended = $setProps->execute($systemContext, new SetNodePropertiesInput(
        node: $childModel,
        namespace: 'custody',
        set: ['retention_until' => '2040-12-31T23:59:59Z'],
    ));
    expect($extended->properties['custody']['retention_until'] ?? null)->toBe('2040-12-31T23:59:59Z');

    // 6. Default AllowNodeDeletionGuard + PurgeNodeAction MUST block trashing & purging a folder
    // when a descendant child node holds an active retention lock, leaving rows intact.
    expect(app(Vaulter\Drive\Contracts\Security\NodeDeletionGuard::class))
        ->toBeInstanceOf(AllowNodeDeletionGuard::class);

    try {
        $drive->nodes()->trash($folder);
        test()->fail('Expected trashing a folder with a held descendant to fail with HTTP 423.');
    } catch (HttpException $e) {
        expect($e->getStatusCode())->toBe(423)
            ->and($e->getMessage())->toContain('ERR_LEGAL_HOLD');
    }

    // Even if the parent folder is already marked trashed in DB, PurgeNodeAction MUST block physical deletion.
    $trashedAt = Carbon::now();
    Node::query()->whereKey($folderModel->id)->update([
        'trashed_at' => $trashedAt,
        'trash_root_id' => $folderModel->id,
    ]);
    Node::query()->whereKey($childModel->id)->update([
        'trashed_at' => $trashedAt,
        'trash_root_id' => $folderModel->id,
    ]);

    try {
        app(PurgeNodeAction::class)->execute(
            DriveContext::system($driveModel, OperationGuard::PURGE_REASON),
            new PurgeNodeInput(node: $folderModel),
        );
        test()->fail('Expected PurgeNodeAction to block subtree purge when a child node has an active retention hold.');
    } catch (HttpException $e) {
        expect($e->getStatusCode())->toBe(423)
            ->and($e->getMessage())->toContain('ERR_LEGAL_HOLD');
    }

    expect(Node::query()->whereKey($folderModel->id)->exists())->toBeTrue()
        ->and(Node::query()->whereKey($childModel->id)->exists())->toBeTrue();
});
