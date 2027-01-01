<?php

declare(strict_types=1);

namespace Vaulter\Drive\Actions\Files;

use Closure;
use LogicException;
use Packman\Attributes\Internal;
use Psr\Http\Message\StreamInterface;
use Throwable;
use Vaulter\Contracts\Observability\MetricsRecorder;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Drive\Actions\Nodes\NameConflictResolver;
use Vaulter\Drive\Content\RevisionBlobLinks;
use Vaulter\Drive\Content\ScanAdmission;
use Vaulter\Drive\Data\Files\IngestFileInput;
use Vaulter\Drive\Data\Files\IngestReceipt;
use Vaulter\Drive\Data\Snapshots\Mapping\FileRevisionSnapshotMapper;
use Vaulter\Drive\Data\Snapshots\Mapping\NodeSnapshotMapper;
use Vaulter\Drive\Data\UploadSource;
use Vaulter\Drive\Enums\NodeKind;
use Vaulter\Drive\Events\Files\FileRevisionAdded;
use Vaulter\Drive\Events\Files\FileUploaded;
use Vaulter\Drive\Exceptions\Nodes\CrossDriveOperationException;
use Vaulter\Drive\Exceptions\Nodes\InvalidDestinationException;
use Vaulter\Drive\Exceptions\Quota\QuotaExceededException;
use Vaulter\Drive\Exceptions\QuotaExceededException as CoreQuotaExceededException;
use Vaulter\Drive\Models\Drive;
use Vaulter\Drive\Models\File;
use Vaulter\Drive\Models\FileRevision;
use Vaulter\Drive\Models\Node;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Drive\Operations\NodeLocator;
use Vaulter\Drive\Operations\NodeSequence;
use Vaulter\Drive\Profiles\DrivePolicyEnforcer;
use Vaulter\Drive\Repositories\DriveStoreRepository;
use Vaulter\Drive\Repositories\FileRevisionStoreRepository;
use Vaulter\Drive\Repositories\FileStoreRepository;
use Vaulter\Drive\Repositories\NodeStoreRepository;
use Vaulter\Drive\Support\DriveLifecycle;
use Vaulter\Drive\Support\TreeGuard;
use Vaulter\Drive\Uploads\Inspection\UploadInspection;
use Vaulter\Drive\Uploads\PreparedUpload;
use Vaulter\Drive\Uploads\StagedUpload;
use Vaulter\Events\EventRecorder;
use Vaulter\Media\Cas\BlobStore as DefaultBlobStore;
use Vaulter\Media\Configuration\MediaOptions;
use Vaulter\Media\Contracts\Cas\BlobStore;
use Vaulter\Media\Data\Snapshots\BlobSnapshot;
use Vaulter\Media\Exceptions\Cas\BlobUnavailableException;
use Vaulter\Media\Models\Cas\Blob;
use Vaulter\Media\ValueObjects\Cas\BlobScope;
use Vaulter\Support\Identity;
use Vaulter\Support\LoadTier;

/**
 * Promote staged content once, then reserve the full logical size of each retained
 * revision and publish the blob with its revision in the Drive transaction.
 *
 * Two paths share one Action:
 *   - new file → create Node(kind=file) + File + FileRevision(number=1);
 *   - new version (upload onto an existing file node) → bump number, repoint
 *     current_revision_id, mark the prior head superseded; the prior head stays a
 *     retained revision, so used_bytes grows by the full new size.
 *
 * Operations authorize before this command; locked invariants remain in the Action.
 */
#[Internal]
final readonly class IngestFileAction
{
    public function __construct(
        private BlobStore $blobs,
        private FileStoreRepository $files,
        private FileRevisionStoreRepository $versions,
        private NodeStoreRepository $nodeStore,
        private DriveStoreRepository $storageStore,
        private MetricsRecorder $metrics,
        private VaulterDatabase $database,
        private TreeGuard $tree,
        private MediaOptions $mediaConfig,
        private DrivePolicyEnforcer $policy,
        private UploadInspection $inspection,
        private StagedUpload $staging,
        private NameConflictResolver $names,
        private NodeLocator $locator,
        private NodeSequence $sequence,
        private ScanAdmission $scans,
        private DriveLifecycle $lifecycle,
        private EventRecorder $recorder,
        private RevisionBlobLinks $links,
        private NodeSnapshotMapper $nodeSnapshots,
        private FileRevisionSnapshotMapper $revisionSnapshots,
    ) {}

    public function execute(DriveContext $context, IngestFileInput $data): Node
    {
        return $this->receipt($context, $data)->node;
    }

    /** Like {@see execute()}, plus the revision this call created (the shared head may already have moved on). */
    public function receipt(DriveContext $context, IngestFileInput $data): IngestReceipt
    {
        $prepared = $data->prepared ?? $this->prepare($context, $data);
        try {
            return $this->withPreparedBlob($context, $prepared, fn (Closure $attach): IngestReceipt => $attach($data));
        } finally {
            if ($data->prepared === null) {
                $prepared->discard();
            }
        }
    }

    /**
     * Reuse one preparation across the caller's entire retry loop, including OperationRunner.
     * Each attempt can attach the same bytes to the destination it resolves under lock.
     *
     * @param Closure(Closure(IngestFileInput): IngestReceipt): IngestReceipt $write
     */
    #[Internal]
    public function withPreparedBlob(DriveContext $context, PreparedUpload $prepared, Closure $write): IngestReceipt
    {
        $drive = $context->drive;
        $this->assertWithinQuota($drive, $prepared->facts->size);

        // Dedup off mints a new scope per call. Keep it stable across retries.
        $scope = BlobScope::forUpload(
            $this->mediaConfig->dedupScope()->value,
            $drive->tenant_id === null ? null : (string) $drive->tenant_id,
            (string) $context->driveId(),
        );
        $store = $this->blobs;
        if ($store instanceof DefaultBlobStore && $this->database->connection()->transactionLevel() === 0) {
            $blob = $store->prepareStaged($prepared->staged, $scope, $drive->disk);
            $commit = fn (): Blob => $store->commitPrepared($blob, $prepared->staged);
        } else {
            // Custom stores and resumable completion (already inside its session transaction).
            $commit = fn (): Blob => $this->committedRow($store->commitStaged($prepared->staged, $scope, $drive->disk));
        }

        try {
            return $write(fn (IngestFileInput $data): IngestReceipt => $this->metrics->timing(
                name: 'vaulter_upload_chunk_duration_seconds',
                operation: fn (): IngestReceipt => $this->executeUpload($context, $data, $prepared, $commit),
                labels: ['protocol' => 'single', 'tier' => LoadTier::label()],
            ));
        } catch (Throwable $failure) {
            if (isset($blob) && $store instanceof DefaultBlobStore) {
                $store->discardPrepared($blob);
            }

            throw $failure;
        }
    }

    public function prepare(DriveContext $context, IngestFileInput $data): PreparedUpload
    {
        $source = $data->stream instanceof StreamInterface
            ? UploadSource::fromPsrStream($data->stream, $data->originalName)
            : UploadSource::fromStream($data->stream, $data->originalName);
        $prepared = $this->staging->stageSource($source, $this->inspection->maximum($context), $data->mimeType, $data->resolvedName());
        try {
            $this->inspection->inspect($prepared->facts, $context);

            return $prepared;
        } catch (Throwable $exception) {
            $prepared->discard();
            throw $exception;
        }
    }

    /** @param Closure(): Blob $commit */
    private function executeUpload(DriveContext $context, IngestFileInput $data, PreparedUpload $prepared, Closure $commit): IngestReceipt
    {
        $destination = $data->isNewVersion() ? null : [
            'name' => $this->policy->name(drive: $context->drive, name: $data->resolvedName()),
            'parentId' => $this->tree->destinationId(storage: $data->storage, into: $data->into),
        ];
        $facts = $prepared->facts;
        $data = new IngestFileInput(storage: $context->drive, stream: $data->stream, originalName: $data->originalName,
            mimeType: $facts->detectedMimeType, into: $data->into, name: $data->name, targetNode: $data->targetNode,
            expectedSequence: $data->expectedSequence, onConflict: $data->onConflict, prepared: $prepared, declaredMimeType: $facts->declaredMimeType, clientModifiedAt: $data->clientModifiedAt);
        $size = $facts->size;

        try {
            $receipt = $this->database->transaction(function () use ($context, $data, $size, $destination, $commit): IngestReceipt {
                // Lock order: drive → nodes → file → quota → CAS → revision pin.
                $this->database->lockAggregateShared('drives', $data->storage->id);
                $this->lifecycle->assertWritable($context);

                if ($destination !== null) {
                    $this->assertDestination(context: $context, data: $data, parentId: $destination['parentId']);
                    $destination['name'] = $this->names->resolve($context->drive, $destination['parentId'], $destination['name'], $data->onConflict);
                }

                $target = $data->targetNode === null ? null : $this->locator->find(context: $context, key: $data->targetNode);
                $file = null;
                $previousHead = null;

                if ($target instanceof Node) {
                    $this->tree->sync($data->targetNode, $target);
                    $target = $this->tree->sync($data->targetNode, $this->tree->locked($this->tree->lock([$target->id]), $target->id));
                    if ($target->trashed_at !== null) {
                        throw InvalidDestinationException::trashed($target);
                    }
                    /** @var File $currentFile */
                    $currentFile = $target->file()->firstOrFail();
                    $this->sequence->assertExpected(locked: $target, expected: $data->expectedSequence);
                    $file = $this->files->lockForUpdate($currentFile);
                    $previousHead = $file->currentRevision()->first();
                }

                $admissionSequence = $this->scans->next($context);

                if ($size > 0) {
                    $this->storageStore->reserveBytes(storage: $data->storage, delta: $size);
                }

                $blob = $commit();

                if ($file instanceof File) {
                    return $this->commitNewVersion(context: $context, data: $data, file: $file, previousHead: $previousHead, blob: $blob, commit: $commit, size: $size, admissionSequence: $admissionSequence);
                }

                if ($destination === null) {
                    throw new LogicException('An upload requires a destination.');
                }

                return $this->commitNewFile(context: $context, data: $data, blob: $blob, commit: $commit, size: $size, name: $destination['name'], parentId: $destination['parentId'], admissionSequence: $admissionSequence);
            }, 3);

            $this->metrics->counter(
                name: 'vaulter_upload_bytes_total',
                amount: $size,
                labels: ['protocol' => 'single'],
            );

            return $receipt;
        } catch (CoreQuotaExceededException $e) {
            throw $e instanceof QuotaExceededException ? $e : new QuotaExceededException($e->getMessage(), $e->getCode(), $e);
        }
    }

    private function committedRow(BlobSnapshot $blob): Blob
    {
        $model = $this->mediaConfig->blobModel();

        return $model::query()->whereKey($blob->id)->firstOrFail();
    }

    /**
     * New-file path: node(kind=file) → file → number=1 → edge → repoint.
     *
     * @param Closure(): Blob $commit commits the staged bytes again
     */
    private function commitNewFile(DriveContext $context, IngestFileInput $data, Blob $blob, Closure $commit, int $size, string $name, int|string $parentId, int $admissionSequence): IngestReceipt
    {
        $node = $this->nodeStore->create([
            'drive_id' => $data->storage->id,
            'parent_id' => $parentId,
            'kind' => NodeKind::File,
            'name' => $name,
            'mime_type' => $data->mimeType,
            'extension' => $this->extension($data->originalName),
            'size_bytes' => $size,
            'created_by' => $context->actor->ref()->id,
            'content_modified_at' => now(),
            'content_modified_by' => $context->actor->ref()->id,
        ]);

        $file = $this->files->create([
            'node_id' => $node->id,
            'mime_type' => $data->mimeType,
            'size_bytes' => $size,
            'revision_count' => 0,
        ]);

        $version = $this->makeVersion(context: $context, data: $data, file: $file, blob: $blob, size: $size, versionNo: 1, admissionSequence: $admissionSequence);

        $this->link(version: $version, blob: $blob, commit: $commit);

        $this->files->repointHead(
            file: $file,
            currentVersionId: $version->id,
            mimeType: $data->mimeType,
            sizeBytes: $size,
            versionNo: $version->number,
        );

        $this->scans->admit($context, $version);

        $this->recorder->record(new FileUploaded(nodeSnapshots: $this->nodeSnapshots, revisionSnapshots: $this->revisionSnapshots, node: $node->refresh(), file: $file, version: $version, actor: $context->actor->ref(), correlationId: $context->correlationId));

        return new IngestReceipt($node, $version);
    }

    /**
     * New-version path: bump number, new version + edge against the
     * (deduped) blob, mark the prior head superseded, repoint file + node heads.
     *
     * @param Closure(): Blob $commit commits the staged bytes again
     */
    private function commitNewVersion(DriveContext $context, IngestFileInput $data, File $file, ?FileRevision $previousHead, Blob $blob, Closure $commit, int $size, int $admissionSequence): IngestReceipt
    {
        $node = $data->targetNode;

        if (!$node instanceof Node) {
            // Defensive: isNewVersion() already guaranteed this; keeps PHPStan honest.
            throw new LogicException('[Vaulter] A new-version upload requires a target node.');
        }

        $version = $this->makeVersion(
            context: $context, data: $data,
            file: $file,
            blob: $blob,
            size: $size,
            versionNo: $file->revision_count + 1,
            admissionSequence: $admissionSequence,
        );

        $this->link(version: $version, blob: $blob, commit: $commit);

        if ($previousHead instanceof FileRevision) {
            $this->versions->markSuperseded($previousHead);
        }

        $this->files->repointHead(
            file: $file,
            currentVersionId: $version->id,
            mimeType: $data->mimeType ?? $file->mime_type,
            sizeBytes: $size,
            versionNo: $version->number,
        );

        $this->nodeStore->cacheHead(
            node: $node,
            mimeType: $data->mimeType ?? $node->mime_type,
            extension: $node->extension,
            sizeBytes: $size,
            actorId: $context->actor->ref()->id,
        );

        $this->sequence->bump($node);

        $this->scans->admit($context, $version);

        $this->recorder->record(new FileRevisionAdded(nodeSnapshots: $this->nodeSnapshots, revisionSnapshots: $this->revisionSnapshots,
            node: $node->refresh(),
            file: $file,
            version: $version,
            versionNo: $version->number,
            actor: $context->actor->ref(), correlationId: $context->correlationId,
        ));

        return new IngestReceipt($node, $version);
    }

    /**
     * Link the revision to its blob: edge + pin. The pin is refused only when the bytes went with a sweep
     * between the commit and the pin; this upload still holds them, so it commits them again — the row is
     * resurrected and the object promoted under the same lock — and pins that.
     *
     * @param Closure(): Blob $commit
     */
    private function link(FileRevision $version, Blob $blob, Closure $commit): void
    {
        try {
            $this->links->attach($version, $blob);
        } catch (BlobUnavailableException) {
            $again = $commit();
            if (Identity::stringify($again->getKey()) !== Identity::stringify($blob->getKey())) {
                throw new LogicException('[Vaulter] A re-commit of the same bytes in the same scope returned another blob.');
            }
            $this->links->attach($version, $again);
        }
    }

    private function makeVersion(
        DriveContext $context,
        IngestFileInput $data,
        File $file,
        Blob $blob,
        int $size,
        int $versionNo,
        int $admissionSequence,
    ): FileRevision {
        return $this->versions->create([
            'file_id' => $file->getKey(),
            'number' => $versionNo,
            'blob_id' => $blob->getKey(),
            'sha256' => $blob->sha256,
            'size_bytes' => $size,
            'mime_type' => $data->mimeType,
            'original_name' => $data->originalName,
            'declared_mime_type' => $data->declaredMimeType,
            'scan_admission_sequence' => $admissionSequence,
            'status' => 'committed',
            'created_by' => $context->actor->ref()->id,
            'committed_at' => now(),
            'client_modified_at' => $data->clientModifiedAt,
        ]);
    }

    /**
     * Reject the upload BEFORE committing bytes when it would push used_bytes past
     * quota_bytes. A null quota is unlimited; an empty upload never trips
     * the check.
     */
    private function assertWithinQuota(Drive $drive, int $delta): void
    {
        $quota = $drive->quota_bytes;

        if ($quota === null || $delta <= 0) {
            return;
        }

        if ($drive->used_bytes + $delta > $quota) {
            throw QuotaExceededException::forStorage(
                storageId: $drive->id,
                quotaBytes: $quota,
                usedBytes: $drive->used_bytes,
                incomingBytes: $delta,
            );
        }
    }

    /**
     * The destination folder is locked before the node is inserted, so it cannot
     * be trashed or replaced by a file between the check and the insert, nor fill
     * past the drive policy's children limit.
     */
    private function assertDestination(DriveContext $context, IngestFileInput $data, int|string $parentId): void
    {
        $parent = $this->tree->locked($this->tree->lock([$parentId]), $parentId);
        if (!$this->tree->sameStorage($parent, $data->storage->id)) {
            throw CrossDriveOperationException::between(fromStorageId: $data->storage->id, toStorageId: $parent->drive_id);
        }

        $this->tree->assertActiveFolder($parent);
        $this->policy->assertChildren(drive: $context->drive, parentId: $parentId);
        $this->policy->assertDepth(drive: $context->drive, parent: $parent);
    }

    private function extension(string $name): ?string
    {
        $ext = pathinfo($name, PATHINFO_EXTENSION);

        return $ext === '' ? null : mb_strtolower($ext);
    }
}
