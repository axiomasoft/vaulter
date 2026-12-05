<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Vaulter\Custody\NodeDeletionGuard;
use Vaulter\Custody\RetentionProfileRegistry;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Access\ValueObjects\Subject;
use Vaulter\Drive\Actions\Access\GrantNodeAccessAction;
use Vaulter\Drive\Actions\Access\RevokeNodeAccessAction;
use Vaulter\Drive\Configuration\DriveOptions;
use Vaulter\Drive\Content\FileContentLifecycle;
use Vaulter\Drive\Contracts\Security\NodeDeletionGuard as DriveSecurityDeletionGuard;
use Vaulter\Drive\Data\Access\GrantInput;
use Vaulter\Drive\Data\Access\GrantNodeAccessInput;
use Vaulter\Drive\Data\Access\RevokeGrantInput;
use Vaulter\Drive\Data\Security\NodeDeletionCheck;
use Vaulter\Drive\Data\Snapshots\Mapping\NodeSnapshotMapper;
use Vaulter\Drive\Data\UploadOptions;
use Vaulter\Drive\Data\UploadSource;
use Vaulter\Drive\Enums\Access\GrantScope;
use Vaulter\Drive\Exceptions\Nodes\InvalidPropertiesException;
use Vaulter\Drive\Models\Access\NodeGrant;
use Vaulter\Drive\Models\File;
use Vaulter\Drive\Models\FileRevision;
use Vaulter\Drive\Models\Node;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Drive\Repositories\FileRevisionReadRepository;
use Vaulter\Drive\Repositories\FileRevisionStoreRepository;
use Vaulter\Drive\Testing\Access\AccessTestHelpers;
use Vaulter\Drive\Testing\Drive\DriveTestHelpers;
use Vaulter\Drive\Tests\TestCase as DriveTestCase;
use Vaulter\Schema\SchemaHelpers;

uses(DriveTestCase::class, RefreshDatabase::class);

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
    expect(fn () => RetentionProfileRegistry::enforceMonotonicProfileTransition('HR_50Y', $hr50, 'STD_5Y', $anchor))
        ->toThrow(InvalidArgumentException::class, 'Monotonic retention violation');

    // Clearing retention_until or downgrading open-ended hold MUST fail deterministically.
    expect(fn () => RetentionProfileRegistry::enforceMonotonicExtension($hr50, null))
        ->toThrow(InvalidArgumentException::class);
    expect(fn () => RetentionProfileRegistry::enforceMonotonicExtension(null, $std5, currentOpenEnded: true, proposedOpenEnded: false))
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
            } catch (HttpException $e) {
                expect($e->getStatusCode())->toBe(423)
                    ->and($e->getMessage())->toContain('ERR_LEGAL_HOLD')
                    ->and($e->getMessage())->toContain('vaulter.custody.retention_locked')
                    ->and($e->getHeaders()['X-Vaulter-Error-Code'] ?? null)->toBe('ERR_LEGAL_HOLD');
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

it('blocks direct purge, parent folder cascade purge, and FileContentLifecycle::purge with HTTP 423 under active custody holds without detaching blobs', function (): void {
    DriveTestHelpers::insideOperation();
    $drive = DriveTestHelpers::drive();
    $schema = app(SchemaHelpers::class);

    $folder = $drive->folders()->create('legal-archive');
    $heldFile = $drive->files()->upload(
        UploadSource::fromString('<xml>sealed-contract</xml>', 'contract.xml'),
        new UploadOptions(parent: $folder),
    );
    $siblingFile = $drive->files()->upload(
        UploadSource::fromString('notes', 'notes.txt'),
        new UploadOptions(parent: $folder),
    );

    // Trash folder before placing a litigation hold on the descendant file (simulates hold placed while trashed).
    $drive->nodes()->trash($folder);

    $heldModel = DriveTestHelpers::model($heldFile);
    $heldModel->forceFill([
        'properties' => [
            'custody' => [
                'retention_profile' => 'LITIGATION_HOLD',
                'litigation_hold' => 'true',
            ],
        ],
    ])->save();

    $blobRefsBefore = DB::table($schema->table('blob_references'))->orderBy('id')->get()->all();
    $blobsBefore = DB::table($schema->table('blobs'))->orderBy('id')->get()->all();
    $revisionsBefore = DB::table($schema->table('file_revisions'))->orderBy('id')->pluck('id')->all();

    // 1. Direct purge of the held file MUST fail with HTTP 423 ERR_LEGAL_HOLD under default Drive guard.
    try {
        $drive->trash()->purge($heldFile);
        test()->fail('Expected HTTP 423 ERR_LEGAL_HOLD when purging a file under LITIGATION_HOLD.');
    } catch (HttpException $e) {
        expect($e->getStatusCode())->toBe(423)
            ->and($e->getMessage())->toContain('ERR_LEGAL_HOLD')
            ->and($e->getMessage())->toContain('vaulter.custody.retention_locked');
    }

    // 2. Parent folder cascade purge containing the held descendant MUST fail with HTTP 423 and leave all rows & blobs intact.
    try {
        $drive->trash()->purge($folder);
        test()->fail('Expected HTTP 423 ERR_LEGAL_HOLD when purging a parent folder containing a held descendant.');
    } catch (HttpException $e) {
        expect($e->getStatusCode())->toBe(423)
            ->and($e->getMessage())->toContain('ERR_LEGAL_HOLD')
            ->and($e->getMessage())->toContain('vaulter.custody.retention_locked');
    }

    expect(DB::table($schema->table('nodes'))->where('id', $folder->id)->exists())->toBeTrue()
        ->and(DB::table($schema->table('nodes'))->where('id', $heldFile->id)->exists())->toBeTrue()
        ->and(DB::table($schema->table('nodes'))->where('id', $siblingFile->id)->exists())->toBeTrue()
        ->and(DB::table($schema->table('blob_references'))->orderBy('id')->get()->all())->toEqual($blobRefsBefore)
        ->and(DB::table($schema->table('blobs'))->orderBy('id')->get()->all())->toEqual($blobsBefore)
        ->and(DB::table($schema->table('file_revisions'))->orderBy('id')->pluck('id')->all())->toEqual($revisionsBefore);

    // 3. Even if a custom no-op Drive deletion guard is bound, PurgeNodeAction still enforces subtree custody holds!
    $noopGuard = new class implements DriveSecurityDeletionGuard
    {
        public function assertDeletable(NodeDeletionCheck $check): void {}
    };
    app()->instance(DriveSecurityDeletionGuard::class, $noopGuard);

    try {
        $drive->trash()->purge($folder);
        test()->fail('Expected HTTP 423 ERR_LEGAL_HOLD from PurgeNodeAction even with a custom no-op Drive guard.');
    } catch (HttpException $e) {
        expect($e->getStatusCode())->toBe(423)
            ->and($e->getMessage())->toContain('ERR_LEGAL_HOLD');
    }

    // 4. Direct FileContentLifecycle::purge on a held node MUST fail with HTTP 423 without detaching blob links.
    $lifecycle = app(FileContentLifecycle::class);
    $snapshot = app(NodeSnapshotMapper::class)->facts($heldModel->refresh());
    $context = DriveContext::system($drive->model(), 'drive-purge');
    try {
        $lifecycle->purge($context, $snapshot);
        test()->fail('Expected HTTP 423 ERR_LEGAL_HOLD from FileContentLifecycle::purge.');
    } catch (HttpException $e) {
        expect($e->getStatusCode())->toBe(423)
            ->and($e->getMessage())->toContain('ERR_LEGAL_HOLD');
    }
    expect(DB::table($schema->table('blob_references'))->orderBy('id')->get()->all())->toEqual($blobRefsBefore);

    // 5. Nodes without custody properties still purge cleanly without regression.
    $plainFile = $drive->files()->upload(UploadSource::fromString('ephemeral', 'ephemeral.txt'), new UploadOptions);
    $drive->nodes()->trash($plainFile);
    $drive->trash()->purge($plainFile);
    expect(DB::table($schema->table('nodes'))->where('id', $plainFile->id)->exists())->toBeFalse();
});

it('enforces custody namespace reservation and monotonic hold immutability in SetNodePropertiesAction', function (): void {
    DriveTestHelpers::insideOperation();
    $drive = DriveTestHelpers::drive();
    $editor = $drive->actingAs(DriveTestHelpers::actor($drive, 7));
    $file = $drive->files()->upload(UploadSource::fromString('<xml>payroll</xml>', 'payroll.xml'), new UploadOptions);

    // Non-system editor cannot write into the custody namespace at all.
    expect(fn () => $editor->nodes()->setProperties($file, 'custody', ['retention_profile' => 'STD_5Y', 'retention_until' => '2031-12-31T23:59:59Z']))
        ->toThrow(InvalidPropertiesException::class);

    // System actor sets initial STD_5Y retention, then monotonically extends to HR_50Y.
    $drive->nodes()->setProperties($file, 'custody', [
        'retention_profile' => 'STD_5Y',
        'retention_until' => '2031-12-31T23:59:59Z',
    ]);
    $extended = $drive->nodes()->setProperties($file, 'custody', [
        'retention_profile' => 'HR_50Y',
        'retention_until' => '2076-12-31T23:59:59Z',
    ]);
    expect($extended->properties['custody']['retention_profile'] ?? null)->toBe('HR_50Y')
        ->and($extended->properties['custody']['retention_until'] ?? null)->toBe('2076-12-31T23:59:59Z');

    // Both regular editor and system actor are blocked with HTTP 423 when attempting to shorten retention_until,
    // downgrade HR_50Y -> STD_5Y, or unset custody keys.
    foreach ([
        'editor_shorten' => fn () => $editor->nodes()->setProperties($file, 'custody', ['retention_until' => '2020-01-01T00:00:00Z']),
        'editor_unset_all' => fn () => $editor->nodes()->setProperties($file, 'custody', [], ['retention_profile', 'retention_until']),
        'system_shorten' => fn () => $drive->nodes()->setProperties($file, 'custody', ['retention_until' => '2031-12-31T23:59:59Z']),
        'system_downgrade_profile' => fn () => $drive->nodes()->setProperties($file, 'custody', ['retention_profile' => 'STD_5Y']),
        'system_unset_until' => fn () => $drive->nodes()->setProperties($file, 'custody', [], ['retention_until']),
        'system_unset_profile' => fn () => $drive->nodes()->setProperties($file, 'custody', [], ['retention_profile']),
    ] as $case => $attempt) {
        try {
            $attempt();
            test()->fail("Expected HTTP 423 ERR_LEGAL_HOLD for custody weakening case [{$case}].");
        } catch (HttpException $e) {
            expect($e->getStatusCode())->toBe(423)
                ->and($e->getMessage())->toContain('ERR_LEGAL_HOLD')
                ->and($e->getMessage())->toContain('vaulter.custody.retention_locked');
        }
    }

    // Adding litigation_hold = true succeeds, but setting it back to false or unsetting it is rejected with HTTP 423.
    $drive->nodes()->setProperties($file, 'custody', ['litigation_hold' => 'true']);
    foreach ([
        'clear_litigation_false' => fn () => $drive->nodes()->setProperties($file, 'custody', ['litigation_hold' => 'false']),
        'unset_litigation' => fn () => $drive->nodes()->setProperties($file, 'custody', [], ['litigation_hold']),
        'editor_clear_litigation' => fn () => $editor->nodes()->setProperties($file, 'custody', ['litigation_hold' => 'false']),
    ] as $case => $attempt) {
        try {
            $attempt();
            test()->fail("Expected HTTP 423 ERR_LEGAL_HOLD for litigation hold removal case [{$case}].");
        } catch (HttpException $e) {
            expect($e->getStatusCode())->toBe(423)
                ->and($e->getMessage())->toContain('ERR_LEGAL_HOLD');
        }
    }

    // Persisted custody state remains intact after all rejected weakening attempts.
    $persisted = DriveTestHelpers::model($file)->refresh()->properties;
    expect($persisted['custody']['retention_profile'] ?? null)->toBe('HR_50Y')
        ->and($persisted['custody']['retention_until'] ?? null)->toBe('2076-12-31T23:59:59Z')
        ->and($persisted['custody']['litigation_hold'] ?? null)->toBe('true');

    // Open-ended event hold cannot be downgraded to a calendar profile or backdated into the past.
    $assetFile = $drive->files()->upload(UploadSource::fromString('<xml>asset</xml>', 'asset.xml'), new UploadOptions);
    $drive->nodes()->setProperties($assetFile, 'custody', [
        'retention_profile' => 'FIXED_ASSET_5Y_POST_EXIT',
        'open_ended_until_event' => 'true',
    ]);
    foreach ([
        'replace_with_calendar' => fn () => $drive->nodes()->setProperties($assetFile, 'custody', ['retention_profile' => 'STD_5Y', 'open_ended_until_event' => 'false', 'retention_until' => '2031-12-31T23:59:59Z']),
        'backdated_event_release' => fn () => $drive->nodes()->setProperties($assetFile, 'custody', ['open_ended_until_event' => 'false', 'event_released_at' => '2015-01-01T00:00:00Z', 'retention_until' => '2020-01-01T00:00:00Z']),
    ] as $case => $attempt) {
        try {
            $attempt();
            test()->fail("Expected HTTP 423 ERR_LEGAL_HOLD for event hold weakening case [{$case}].");
        } catch (HttpException $e) {
            expect($e->getStatusCode())->toBe(423)
                ->and($e->getMessage())->toContain('ERR_LEGAL_HOLD');
        }
    }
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
        'create_spoofed_expired' => fn () => $repository->create(['file_id' => $staleFile->id, 'number' => 3, 'original_name' => 'upd.xml'], $spoofedExpiredState, $now),
        'create_spoofed_empty' => fn () => $repository->create(['file_id' => $staleFile->id, 'number' => 3, 'original_name' => 'upd.xml'], [], $now),
        'create_sig_vN_on_held_file' => fn () => $repository->create(['file_id' => $staleFile->id, 'number' => 3, 'original_name' => 'upd-503.xml.sig.v2'], null, $now, appendOnlyEvidence: true),
        'commitNewVersion_spoofed' => fn () => $repository->commitNewVersion($staleFile, ['file_id' => $staleFile->id, 'number' => 3, 'original_name' => 'upd.xml'], $spoofedExpiredState, $now),
        'commitNewVersion_sig_vN' => fn () => $repository->commitNewVersion($staleFile, ['file_id' => $staleFile->id, 'number' => 3, 'original_name' => 'upd-503.xml.sig.v2'], null, $now, appendOnlyEvidence: true),
        'markSuperseded_spoofed' => fn () => $repository->markSuperseded($staleRevision, $spoofedExpiredState, $now),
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
    $readRepo = app(FileRevisionReadRepository::class);

    $actor = AccessTestHelpers::user(id: 501);
    $subject = Subject::ofModel($actor);

    // 1. Default invocation with NO grant context MUST fail CLOSED (no hasActiveGrant = true default!).
    expect(fn () => FileRevision::resolveClaimCheck($revision, $tenantId, $driveModel->id))
        ->toThrow(HttpException::class, 'ERR_CLAIM_CHECK_GRANT_REVOKED')
        ->and(fn () => $readRepo->resolveClaimCheck($revision->id, $tenantId, $driveModel->id))
        ->toThrow(HttpException::class, 'ERR_CLAIM_CHECK_GRANT_REVOKED');

    // 2. Actor without a grant MUST fail CLOSED with 403 ERR_CLAIM_CHECK_GRANT_REVOKED.
    expect(fn () => $readRepo->resolveClaimCheck($revision->id, $tenantId, $driveModel->id, $actor))
        ->toThrow(HttpException::class, 'ERR_CLAIM_CHECK_GRANT_REVOKED')
        ->and(fn () => FileRevision::resolveClaimCheck($revision, $tenantId, $driveModel->id, $subject))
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

    expect($readRepo->resolveClaimCheck($revision->id, $tenantId, $driveModel->id, $actor)->id)->toBe($revision->id)
        ->and(FileRevision::resolveClaimCheck($revision, $tenantId, $driveModel->id, $subject)->id)->toBe($revision->id)
        ->and(FileRevision::query()->forClaimCheck($revision->id, $tenantId, $driveModel->id)->first()?->id)->toBe($revision->id)
        ->and(FileRevision::query()->forClaimCheck($revision->id, $tenantId, '999999')->first())->toBeNull()
        ->and(FileRevision::query()->forClaimCheck($revision->id, 1002, $driveModel->id)->first())->toBeNull();

    // 4. Cross-tenant, cross-drive, and empty drive_id dereferences fail closed with 403 even with an active grant.
    expect(fn () => $readRepo->resolveClaimCheck($revision->id, 1002, $driveModel->id, $actor))
        ->toThrow(HttpException::class, 'ERR_CLAIM_CHECK_TENANT_MISMATCH')
        ->and(fn () => $readRepo->resolveClaimCheck($revision->id, $tenantId, '999999', $actor))
        ->toThrow(HttpException::class, 'ERR_CLAIM_CHECK_DRIVE_MISMATCH')
        ->and(fn () => $readRepo->resolveClaimCheck($revision->id, $tenantId, '', $actor))
        ->toThrow(HttpException::class, 'ERR_CLAIM_CHECK_DRIVE_MISMATCH');

    // 5. Revoke the real grant via RevokeNodeAccessAction: Claim-Check resolution MUST immediately fail with 403!
    $revokedCount = app(RevokeNodeAccessAction::class)->execute(
        context: DriveContext::system($driveModel, 'fixture'),
        input: new RevokeGrantInput(node: $node, grant: NodeGrant::query()->findOrFail($grant->id)),
    );
    expect($revokedCount)->toBe(1)
        ->and(fn () => $readRepo->resolveClaimCheck($revision->id, $tenantId, $driveModel->id, $actor))
        ->toThrow(HttpException::class, 'ERR_CLAIM_CHECK_GRANT_REVOKED')
        ->and(fn () => FileRevision::resolveClaimCheck($revision, $tenantId, $driveModel->id, $subject))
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

    expect(fn () => $readRepo->resolveClaimCheck($revision->id, $tenantId, $driveModel->id, $expiredActor))
        ->toThrow(HttpException::class, 'ERR_CLAIM_CHECK_GRANT_REVOKED')
        ->and(fn () => FileRevision::resolveClaimCheck($revision, $tenantId, $driveModel->id, $expiredSubject))
        ->toThrow(HttpException::class, 'ERR_CLAIM_CHECK_GRANT_REVOKED');
});

it('ships hermetic networkless Typst 0.15.1 render pool and fails closed when bwrap is unavailable', function (): void {
    $poolDir = dirname(__DIR__, 4).'/workers/typst-render-pool';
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
