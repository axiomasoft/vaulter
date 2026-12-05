<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Vaulter\Custody\NodeDeletionGuard;
use Vaulter\Custody\RetentionProfileRegistry;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Drive\Actions\Files\RestoreFileRevisionAction;
use Vaulter\Drive\Configuration\DriveOptions;
use Vaulter\Drive\Data\UploadOptions;
use Vaulter\Drive\Data\UploadSource;
use Vaulter\Drive\Models\File;
use Vaulter\Drive\Models\FileRevision;
use Vaulter\Drive\Models\Node;
use Vaulter\Drive\Repositories\FileRevisionStoreRepository;
use Vaulter\Drive\Testing\Drive\DriveTestHelpers;
use Vaulter\Drive\Tests\TestCase as DriveTestCase;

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

it('blocks delete, new version overwrite, supersede, and restore with HTTP 423 ERR_LEGAL_HOLD under active holds', function (): void {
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
            'supersede' => fn () => $guard->assertRevisionCommitAllowed($state, $now, operation: NodeDeletionGuard::OPERATION_SUPERSEDE_REVISION),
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

        // Append-only CAdES-A restamped signature `.sig.vN` is permitted as a separate CAS evidence node.
        $guard->assertRevisionCommitAllowed($state, $now, 'invoice-001.xml.sig.v2', appendOnlyEvidence: true);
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

it('blocks FileRevisionStoreRepository create, commitNewVersion, markSuperseded, delete and RestoreFileRevisionAction::execute with HTTP 423 under custody hold', function (): void {
    $config = DriveOptions::fromArray([], 'vaulter-drive');
    $database = app(VaulterDatabase::class);
    $repository = new FileRevisionStoreRepository($config, $database, new NodeDeletionGuard);
    $now = new DateTimeImmutable('2026-12-05T12:00:00Z');

    $node = new Node;
    $node->forceFill([
        'id' => 40201,
        'tenant_id' => 101,
        'drive_id' => 201,
        'properties' => [
            'custody' => [
                'retention_profile' => 'STD_5Y',
                'retention_until' => '2031-12-31T23:59:59Z',
                'litigation_hold' => false,
            ],
        ],
    ]);

    $file = new File;
    $file->forceFill(['id' => 40202, 'tenant_id' => 101, 'node_id' => 40201]);
    $file->setRelation('node', $node);

    $revision = new FileRevision;
    $revision->forceFill(['id' => 40203, 'tenant_id' => 101, 'file_id' => 40202, 'number' => 1, 'status' => 'committed']);
    $revision->setRelation('file', $file);

    $heldCalls = [
        fn () => $repository->create(['file_id' => 40202, 'number' => 2, 'original_name' => 'upd.xml'], NodeDeletionGuard::extractFromProperties($node->properties), $now),
        fn () => $repository->commitNewVersion($file, ['file_id' => 40202, 'number' => 2, 'original_name' => 'upd.xml'], null, $now),
        fn () => $repository->markSuperseded($revision, null, $now),
        fn () => $repository->delete($revision, null, $now),
    ];

    foreach ($heldCalls as $call) {
        try {
            $call();
            test()->fail('Expected HTTP 423 ERR_LEGAL_HOLD from FileRevisionStoreRepository.');
        } catch (HttpException $e) {
            expect($e->getStatusCode())->toBe(423)
                ->and($e->getMessage())->toContain('ERR_LEGAL_HOLD');
        }
    }

    // End-to-end RestoreFileRevisionAction::execute on a DB-backed held file node MUST fail with HTTP 423 ERR_LEGAL_HOLD.
    DriveTestHelpers::insideOperation();
    $drive = DriveTestHelpers::drive();
    $uploaded = $drive->files()->upload(UploadSource::fromString('<xml>v1</xml>', 'upd-503.xml'), new UploadOptions);
    $drive->files()->addRevision($uploaded, UploadSource::fromString('<xml>v2</xml>', 'upd-503.xml'));

    $nodeModel = DriveTestHelpers::model($uploaded);
    $firstRevision = $nodeModel->file()->firstOrFail()->versions()->orderBy('number')->firstOrFail();

    // Seal node under STD_5Y statutory retention hold (future retain_until).
    $nodeModel->forceFill([
        'properties' => [
            'custody' => [
                'retention_profile' => 'STD_5Y',
                'retention_until' => '2099-12-31T23:59:59Z',
                'litigation_hold' => false,
            ],
        ],
    ])->save();

    try {
        $drive->files()->restoreRevision($uploaded, (string) $firstRevision->id);
        test()->fail('Expected HTTP 423 ERR_LEGAL_HOLD when restoring a held file revision.');
    } catch (HttpException $e) {
        expect($e->getStatusCode())->toBe(423)
            ->and($e->getMessage())->toContain('ERR_LEGAL_HOLD')
            ->and($e->getMessage())->toContain('vaulter.custody.retention_locked');
    }

    // Adding a new revision via Drive API on the same sealed node MUST also be blocked with HTTP 423.
    try {
        $drive->files()->addRevision($uploaded, UploadSource::fromString('<xml>v3-tamper</xml>', 'upd-503.xml'));
        test()->fail('Expected HTTP 423 ERR_LEGAL_HOLD when adding a new revision onto a held file.');
    } catch (HttpException $e) {
        expect($e->getStatusCode())->toBe(423)
            ->and($e->getMessage())->toContain('ERR_LEGAL_HOLD');
    }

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

    $restored = $drive->files()->restoreRevision($uploaded, (string) $firstRevision->id);
    expect($restored->number)->toBe(3);
});

it('enforces Claim-Check tenant, drive, and active-grant ownership on FileRevision', function (): void {
    $node = new Node;
    $node->forceFill(['id' => 50001, 'tenant_id' => 1001, 'drive_id' => 2001]);
    $file = new File;
    $file->forceFill(['id' => 50002, 'tenant_id' => 1001, 'node_id' => 50001]);
    $file->setRelation('node', $node);

    $revision = new FileRevision;
    $revision->forceFill(['id' => 50099, 'tenant_id' => 1001, 'file_id' => 50002]);
    $revision->setRelation('file', $file);

    // Same tenant + drive + active grant succeeds.
    $resolved = FileRevision::resolveClaimCheck($revision, 1001, 2001, hasActiveGrant: true);
    expect($resolved->id)->toBe(50099);

    // Cross-tenant dereference fails closed with 403.
    expect(fn () => FileRevision::resolveClaimCheck($revision, 1002, 2001, hasActiveGrant: true))
        ->toThrow(HttpException::class, 'ERR_CLAIM_CHECK_TENANT_MISMATCH');

    // Cross-drive dereference fails closed with 403.
    expect(fn () => FileRevision::resolveClaimCheck($revision, 1001, 2002, hasActiveGrant: true))
        ->toThrow(HttpException::class, 'ERR_CLAIM_CHECK_DRIVE_MISMATCH');

    // Post-handover / revoked grant dereference fails closed with 403.
    expect(fn () => FileRevision::resolveClaimCheck($revision, 1001, 2001, hasActiveGrant: false))
        ->toThrow(HttpException::class, 'ERR_CLAIM_CHECK_GRANT_REVOKED');
});

it('ships hermetic networkless Typst 0.15.1 render pool config for PDF/A-2u and PDF/A-3u', function (): void {
    $poolDir = dirname(__DIR__, 4).'/workers/typst-render-pool';
    $config = file_get_contents($poolDir.'/pool.toml');
    $script = file_get_contents($poolDir.'/render.sh');

    expect($config)->toBeString()
        ->toContain('version = "0.15.1"')
        ->toContain('PackagePolicy::deny_all()')
        ->toContain('network_access = false')
        ->toContain('PDF/A-2u')
        ->toContain('PDF/A-3u')
        ->and($script)->toBeString()
        ->toContain('--unshare-net')
        ->toContain('--ignore-system-fonts')
        ->toContain('--pdf-standard');
});
