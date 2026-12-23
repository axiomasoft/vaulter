<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Drive\Content\DerivativeAdmission;
use Vaulter\Drive\Data\UploadSource;
use Vaulter\Drive\Testing\Drive\DriveTestHelpers;
use Vaulter\Media\Cas\BlobGarbageCollector;
use Vaulter\Media\Cas\BlobPinStore;
use Vaulter\Media\Cas\BlobReconciler;
use Vaulter\Media\Contracts\Cas\BlobPins;
use Vaulter\Media\Enums\Cas\BlobStatus;
use Vaulter\Media\Models\Cas\Blob;
use Vaulter\Testing\Concurrency\ForkRace;

/*
 * VU01 PostgreSQL concurrency tests:
 *  - GC running while a derivative intent holds its pin on the source blob
 *  - Two concurrent finalizers for the same operation_id (exactly one outcome)
 *  - Head change, revoked auth, failed scan, and quota exhaustion refuse publishing
 *    and release only the intent's own pin key (leaving other owners intact)
 *  - Cancel after write with lost response leaves a reconcilable receipt
 */

beforeEach(function (): void {
    ForkRace::skipUnlessSupported($this);
    Storage::fake('local');
    config()->set('vaulter-media.dedup.scope', 'tenant');
});

it('keeps the source blob alive while a derivative intent pin is held during concurrent GC', function (): void {
    $bytes = 'vu01 derivative gc source '.Str::uuid();
    $drive = DriveTestHelpers::drive();
    $node = $drive->files()->upload(UploadSource::fromString($bytes, 'source.txt'));
    $blob = Blob::query()->where('sha256', hash('sha256', $bytes))->firstOrFail();

    $operationId = (string) Str::uuid();
    $derivatives = app(DerivativeAdmission::class);
    $intent = $derivatives->admit(
        operationId: $operationId,
        tenantId: null,
        driveId: $drive->snapshot()->id,
        nodeId: $node->id,
        sourceRevisionId: 'rev-1',
        sourceBlobId: (string) $blob->getKey(),
        derivativeKind: 'thumbnail',
        actorType: 'user',
        actorId: 'u-1',
        reservedBytes: 1024,
    );

    expect($intent['status'])->toBe(DerivativeAdmission::STATUS_ADMITTED);

    // Simulate a stale ref_count cache; GC must still respect the intent pin under the lock.
    $blob->fresh()->forceFill(['ref_count' => 0])->save();

    $outcomes = ForkRace::run([
        static function (): array {
            $gc = app(BlobGarbageCollector::class);

            return ['gc' => $gc->mark(graceHours: 1)];
        },
        static function () use ($operationId, $blob): array {
            $pinStore = app(BlobPinStore::class);
            $held = $pinStore->hasPin(
                $blob->getKey(),
                DerivativeAdmission::PIN_OWNER_TYPE,
                DerivativeAdmission::referenceKeyFor($operationId),
            );

            return ['held' => $held];
        },
    ]);

    expect($outcomes[0]->ok)->toBeTrue()
        ->and($outcomes[1]->ok)->toBeTrue()
        ->and($outcomes[0]->value['gc']['tombstoned'])->toBe(0)
        ->and($outcomes[1]->value['held'])->toBeTrue()
        ->and($blob->fresh()->status)->toBe(BlobStatus::Committed);

    $derivatives->cancel($operationId, 'test_cleanup');
    app(BlobReconciler::class)->reconcile();

    expect(app(BlobPinStore::class)->hasPin(
        $blob->getKey(),
        DerivativeAdmission::PIN_OWNER_TYPE,
        DerivativeAdmission::referenceKeyFor($operationId),
    ))->toBeFalse();
});

it('produces a single committed outcome when two finalizers race on the same operation_id', function (): void {
    $bytes = 'vu01 derivative race '.Str::uuid();
    $drive = DriveTestHelpers::drive();
    $node = $drive->files()->upload(UploadSource::fromString($bytes, 'doc.txt'));
    $blob = Blob::query()->where('sha256', hash('sha256', $bytes))->firstOrFail();

    $operationId = (string) Str::uuid();
    $derivatives = app(DerivativeAdmission::class);
    $derivatives->admit(
        operationId: $operationId,
        tenantId: null,
        driveId: $drive->snapshot()->id,
        nodeId: $node->id,
        sourceRevisionId: 'rev-1',
        sourceBlobId: (string) $blob->getKey(),
        derivativeKind: 'pdf_preview',
        actorType: 'user',
        actorId: 'u-1',
    );
    $derivatives->quarantine($operationId, (string) $blob->getKey(), strlen($bytes), 'application/pdf', 'clean');

    $outcomes = ForkRace::run([
        static function () use ($operationId): array {
            return app(DerivativeAdmission::class)->finalize(
                operationId: $operationId,
                expectedSourceRevisionId: 'rev-1',
                currentHeadRevisionId: 'rev-1',
                authorized: true,
                quotaAvailable: true,
                scanClean: true,
                resultRevisionId: 'rev-derived-A',
            );
        },
        static function () use ($operationId): array {
            return app(DerivativeAdmission::class)->finalize(
                operationId: $operationId,
                expectedSourceRevisionId: 'rev-1',
                currentHeadRevisionId: 'rev-1',
                authorized: true,
                quotaAvailable: true,
                scanClean: true,
                resultRevisionId: 'rev-derived-B',
            );
        },
    ]);

    expect($outcomes[0]->ok)->toBeTrue()
        ->and($outcomes[1]->ok)->toBeTrue()
        ->and($outcomes[0]->value['status'])->toBe(DerivativeAdmission::STATUS_COMMITTED)
        ->and($outcomes[1]->value['status'])->toBe(DerivativeAdmission::STATUS_COMMITTED)
        ->and($outcomes[0]->value['result_revision_id'])->toBe($outcomes[1]->value['result_revision_id'])
        ->and(in_array($outcomes[0]->value['result_revision_id'], ['rev-derived-A', 'rev-derived-B'], true))->toBeTrue();
});

it('refuses publishing on head change, scan failure, revoked auth, or quota exhaustion and keeps other owners pins', function (
    string $currentHead,
    bool $authorized,
    bool $quotaAvailable,
    bool $scanClean,
    string $expectedStatus,
): void {
    $bytes = 'vu01 refusal '.Str::uuid();
    $drive = DriveTestHelpers::drive();
    $node = $drive->files()->upload(UploadSource::fromString($bytes, 'file.txt'));
    $blob = Blob::query()->where('sha256', hash('sha256', $bytes))->firstOrFail();

    app(VaulterDatabase::class)->transaction(static function () use ($blob): void {
        app(BlobPins::class)->pin($blob->getKey(), 'archive.legal_hold', 'hold:1');
    });

    $operationId = (string) Str::uuid();
    $derivatives = app(DerivativeAdmission::class);
    $derivatives->admit(
        operationId: $operationId,
        tenantId: null,
        driveId: $drive->snapshot()->id,
        nodeId: $node->id,
        sourceRevisionId: 'rev-1',
        sourceBlobId: (string) $blob->getKey(),
        derivativeKind: 'thumbnail',
        actorType: 'user',
        actorId: 'u-1',
    );

    $result = $derivatives->finalize(
        operationId: $operationId,
        expectedSourceRevisionId: 'rev-1',
        currentHeadRevisionId: $currentHead,
        authorized: $authorized,
        quotaAvailable: $quotaAvailable,
        scanClean: $scanClean,
        resultRevisionId: 'should-not-publish',
    );

    $pinStore = app(BlobPinStore::class);
    expect($result['status'])->toBe($expectedStatus)
        ->and($result['result_revision_id'])->toBeNull()
        ->and($pinStore->hasPin($blob->getKey(), DerivativeAdmission::PIN_OWNER_TYPE, DerivativeAdmission::referenceKeyFor($operationId)))->toBeFalse()
        ->and($pinStore->hasPin($blob->getKey(), 'archive.legal_hold', 'hold:1'))->toBeTrue();
})->with([
    'head changed' => ['rev-2', true, true, true, DerivativeAdmission::STATUS_STALE],
    'auth revoked' => ['rev-1', false, true, true, DerivativeAdmission::STATUS_FAILED],
    'quota exceeded' => ['rev-1', true, false, true, DerivativeAdmission::STATUS_FAILED],
    'scan rejected' => ['rev-1', true, true, false, DerivativeAdmission::STATUS_FAILED],
]);

it('keeps cancelled receipt reconcilable and ignores late finalize after cancel', function (): void {
    $bytes = 'vu01 cancel '.Str::uuid();
    $drive = DriveTestHelpers::drive();
    $node = $drive->files()->upload(UploadSource::fromString($bytes, 'cancel.txt'));
    $blob = Blob::query()->where('sha256', hash('sha256', $bytes))->firstOrFail();

    $operationId = (string) Str::uuid();
    $derivatives = app(DerivativeAdmission::class);
    $derivatives->admit(
        operationId: $operationId,
        tenantId: null,
        driveId: $drive->snapshot()->id,
        nodeId: $node->id,
        sourceRevisionId: 'rev-1',
        sourceBlobId: (string) $blob->getKey(),
        derivativeKind: 'thumbnail',
        actorType: 'user',
        actorId: 'u-1',
    );

    $cancelled = $derivatives->cancel($operationId, 'lost_response_abort');
    $late = $derivatives->finalize(
        operationId: $operationId,
        expectedSourceRevisionId: 'rev-1',
        currentHeadRevisionId: 'rev-1',
        authorized: true,
        quotaAvailable: true,
        scanClean: true,
        resultRevisionId: 'rev-late',
    );
    $receipt = $derivatives->reconcile($operationId);

    expect($cancelled['status'])->toBe(DerivativeAdmission::STATUS_CANCELLED)
        ->and($late['status'])->toBe(DerivativeAdmission::STATUS_CANCELLED)
        ->and($late['result_revision_id'])->toBeNull()
        ->and($receipt)->not->toBeNull()
        ->and($receipt['status'])->toBe(DerivativeAdmission::STATUS_CANCELLED);
});
