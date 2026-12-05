<?php

declare(strict_types=1);

namespace Vaulter\Drive\Repositories;

use DateTimeImmutable;
use Packman\Attributes\Internal;
use Vaulter\Custody\NodeDeletionGuard;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Drive\Configuration\DriveOptions;
use Vaulter\Drive\Models\File;
use Vaulter\Drive\Models\FileRevision;
use Vaulter\Drive\Models\Node;

/**
 * Write-side row work for the immutable v_file_revisions. Bare create +
 * the supersede transition for a prior head. Opens NO transactions —
 * UploadFileAction wraps it. number is monotonic per file (the unique index
 * is the backbone); the caller allocates numbers from the locked file counter.
 */
#[Internal]
final class FileRevisionStoreRepository
{
    private readonly NodeDeletionGuard $custodyGuard;

    public function __construct(
        private readonly DriveOptions $vaulterConfig,
        private readonly VaulterDatabase $database,
        ?NodeDeletionGuard $custodyGuard = null,
    ) {
        $this->custodyGuard = $custodyGuard ?? new NodeDeletionGuard;
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array{
     *     retention_profile?: ?string,
     *     retention_until?: DateTimeImmutable|string|null,
     *     litigation_hold?: bool,
     *     open_ended_until_event?: bool,
     *     event_released_at?: DateTimeImmutable|string|null,
     *     anchor_at?: DateTimeImmutable|string|null
     * }|null  $custodyState
     */
    public function create(
        array $attributes,
        ?array $custodyState = null,
        ?DateTimeImmutable $nowUtc = null,
        bool $appendOnlyEvidence = false,
    ): FileRevision {
        $artifactName = isset($attributes['original_name']) && is_string($attributes['original_name'])
            ? $attributes['original_name']
            : null;
        [$persistedCustody, $hasExistingRevision] = $this->resolvePersistedFileState($attributes);
        $number = $attributes['number'] ?? null;
        $isNewSeparateCasNode = ! $hasExistingRevision && ($number === null || $number === 1);

        // Always enforce against the target node's persisted custody state first so a caller-supplied
        // custodyState can never weaken or bypass an active hold.
        if ($persistedCustody !== []) {
            $this->custodyGuard->assertRevisionCommitAllowed(
                custodyState: $persistedCustody,
                nowUtc: $nowUtc,
                artifactName: $artifactName,
                appendOnlyEvidence: $appendOnlyEvidence,
                operation: NodeDeletionGuard::OPERATION_COMMIT_NEW_VERSION,
                isNewSeparateCasNode: $isNewSeparateCasNode,
            );
        }

        if ($custodyState !== null && $custodyState !== []) {
            $this->custodyGuard->assertRevisionCommitAllowed(
                custodyState: $custodyState,
                nowUtc: $nowUtc,
                artifactName: $artifactName,
                appendOnlyEvidence: $appendOnlyEvidence,
                operation: NodeDeletionGuard::OPERATION_COMMIT_NEW_VERSION,
                isNewSeparateCasNode: $isNewSeparateCasNode,
            );
        }

        // forceFill: $attributes is a server-built literal array
        // from UploadFileAction/CopyNodeAction, never raw request input.
        $model = $this->vaulterConfig->model('file_revision');
        $version = new $model;
        $version->forceFill($attributes);
        $version->save();

        return $version;
    }

    /**
     * Guarded write path for committing a new file version onto an existing file aggregate.
     *
     * Always enforces the target node's persisted custody state and rejects appending a new
     * revision onto an already-held file node with HTTP 423 Locked (`ERR_LEGAL_HOLD`) — even
     * if `$appendOnlyEvidence = true` or a `.sig.vN` filename is passed (archival CAdES-A
     * restamping MUST create a separate new CAS node, never append revisions to a held node).
     *
     * @param  array<string, mixed>  $attributes
     * @param  array{
     *     retention_profile?: ?string,
     *     retention_until?: DateTimeImmutable|string|null,
     *     litigation_hold?: bool,
     *     open_ended_until_event?: bool,
     *     event_released_at?: DateTimeImmutable|string|null,
     *     anchor_at?: DateTimeImmutable|string|null
     * }|null  $custodyState
     */
    public function commitNewVersion(
        File $file,
        array $attributes,
        ?array $custodyState = null,
        ?DateTimeImmutable $nowUtc = null,
        bool $appendOnlyEvidence = false,
    ): FileRevision {
        $persistedCustody = $this->resolvePersistedCustodyForFile($file);
        $artifactName = isset($attributes['original_name']) && is_string($attributes['original_name'])
            ? $attributes['original_name']
            : null;

        // Committing a new version onto an existing File aggregate is never creating a separate CAS node.
        if ($persistedCustody !== []) {
            $this->custodyGuard->assertRevisionCommitAllowed(
                custodyState: $persistedCustody,
                nowUtc: $nowUtc,
                artifactName: $artifactName,
                appendOnlyEvidence: $appendOnlyEvidence,
                operation: NodeDeletionGuard::OPERATION_COMMIT_NEW_VERSION,
                isNewSeparateCasNode: false,
            );
        }

        if ($custodyState !== null && $custodyState !== []) {
            $this->custodyGuard->assertRevisionCommitAllowed(
                custodyState: $custodyState,
                nowUtc: $nowUtc,
                artifactName: $artifactName,
                appendOnlyEvidence: $appendOnlyEvidence,
                operation: NodeDeletionGuard::OPERATION_COMMIT_NEW_VERSION,
                isNewSeparateCasNode: false,
            );
        }

        if (! isset($attributes['file_id']) && $file->getKey() !== null) {
            $attributes['file_id'] = $file->getKey();
        }

        return $this->create($attributes, $custodyState, $nowUtc, false);
    }

    /**
     * Mark the prior head version superseded when a newer version takes
     * over. The row stays — only the lifecycle status changes, and superseded_at
     * starts the non-current age the retention policy counts.
     *
     * @param  array{
     *     retention_profile?: ?string,
     *     retention_until?: DateTimeImmutable|string|null,
     *     litigation_hold?: bool,
     *     open_ended_until_event?: bool,
     *     event_released_at?: DateTimeImmutable|string|null,
     *     anchor_at?: DateTimeImmutable|string|null
     * }|null  $custodyState
     */
    public function markSuperseded(
        FileRevision $version,
        ?array $custodyState = null,
        ?DateTimeImmutable $nowUtc = null,
    ): FileRevision {
        $persistedCustody = $version->custodyState();
        if ($persistedCustody !== []) {
            $this->custodyGuard->assertRevisionCommitAllowed(
                custodyState: $persistedCustody,
                nowUtc: $nowUtc,
                operation: NodeDeletionGuard::OPERATION_SUPERSEDE_REVISION,
                isNewSeparateCasNode: false,
            );
        }

        if ($custodyState !== null && $custodyState !== []) {
            $this->custodyGuard->assertRevisionCommitAllowed(
                custodyState: $custodyState,
                nowUtc: $nowUtc,
                operation: NodeDeletionGuard::OPERATION_SUPERSEDE_REVISION,
                isNewSeparateCasNode: false,
            );
        }

        $version->forceFill(['status' => 'superseded', 'superseded_at' => now()])->save();

        return $version;
    }

    /** Pin or unpin a revision: keep_forever is the only column of a revision that changes after its insert. */
    public function setKeepForever(FileRevision $version, bool $keepForever): FileRevision
    {
        $version->forceFill(['keep_forever' => $keepForever])->save();

        return $version;
    }

    /**
     * Delete a non-current revision row. Restores copied from it forget their source
     * first (the FK does the same where it exists; SQLite upgrades have no FK), and
     * the edge rows and scan rows go with it by cascade. The caller detached the
     * blobs and released the quota under the file and revision locks.
     *
     * @param  array{
     *     retention_profile?: ?string,
     *     retention_until?: DateTimeImmutable|string|null,
     *     litigation_hold?: bool,
     *     open_ended_until_event?: bool,
     *     event_released_at?: DateTimeImmutable|string|null,
     *     anchor_at?: DateTimeImmutable|string|null
     * }|null  $custodyState
     */
    public function delete(
        FileRevision $version,
        ?array $custodyState = null,
        ?DateTimeImmutable $nowUtc = null,
    ): void {
        $persistedCustody = $version->custodyState();
        if ($persistedCustody !== []) {
            $this->custodyGuard->assertDeletable($persistedCustody, $nowUtc);
        }

        if ($custodyState !== null && $custodyState !== []) {
            $this->custodyGuard->assertDeletable($custodyState, $nowUtc);
        }

        $this->database->connection()->table($version->getTable())
            ->where('restored_from_revision_id', $version->getKey())
            ->update(['restored_from_revision_id' => null]);
        $version->delete();
    }

    /**
     * Load the persisted custody metadata and existing-revision state for the target `file_id`.
     *
     * @param  array<string, mixed>  $attributes
     * @return array{
     *     0: array{
     *         retention_profile?: ?string,
     *         retention_until?: ?string,
     *         litigation_hold?: bool,
     *         open_ended_until_event?: bool,
     *         event_released_at?: ?string,
     *         anchor_at?: ?string
     *     },
     *     1: bool
     * }
     */
    private function resolvePersistedFileState(array $attributes): array
    {
        $number = $attributes['number'] ?? null;
        $fileId = $attributes['file_id'] ?? null;
        if (! is_int($fileId) && ! is_string($fileId)) {
            return [[], is_int($number) && $number > 1];
        }

        $fileClass = $this->vaulterConfig->model('file');
        /** @var File|null $file */
        $file = $fileClass::query()->with('node')->whereKey($fileId)->first();
        if (! $file instanceof File) {
            return [[], is_int($number) && $number > 1];
        }

        $node = $file->node;
        $custody = NodeDeletionGuard::extractFromProperties($node instanceof Node ? $node->properties : null);
        $hasExistingRevision = (is_int($number) && $number > 1)
            || $file->revision_count > 0
            || $file->current_revision_id !== null
            || $file->versions()->exists();

        return [$custody, $hasExistingRevision];
    }

    /**
     * Load the persisted custody metadata for a File aggregate, refreshing from storage when persisted.
     *
     * @return array{
     *     retention_profile?: ?string,
     *     retention_until?: ?string,
     *     litigation_hold?: bool,
     *     open_ended_until_event?: bool,
     *     event_released_at?: ?string,
     *     anchor_at?: ?string
     * }
     */
    private function resolvePersistedCustodyForFile(File $file): array
    {
        if ($file->exists) {
            /** @var Node|null $persistedNode */
            $persistedNode = $file->node()->first();
            if ($persistedNode instanceof Node) {
                return NodeDeletionGuard::extractFromProperties($persistedNode->properties);
            }
        }

        $node = $file->relationLoaded('node') ? $file->getRelation('node') : $file->node()->first();
        if ($node instanceof Node && $node->exists) {
            /** @var Node|null $freshNode */
            $freshNode = $node->newQuery()->whereKey($node->getKey())->first();
            if ($freshNode instanceof Node) {
                return NodeDeletionGuard::extractFromProperties($freshNode->properties);
            }
        }

        return NodeDeletionGuard::extractFromProperties($node instanceof Node ? $node->properties : null);
    }
}
