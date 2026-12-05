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
        $effectiveCustody = $custodyState ?? $this->resolveExistingFileCustody($attributes);
        if ($effectiveCustody !== []) {
            $this->custodyGuard->assertRevisionCommitAllowed(
                custodyState: $effectiveCustody,
                nowUtc: $nowUtc,
                artifactName: $artifactName,
                appendOnlyEvidence: $appendOnlyEvidence,
                operation: NodeDeletionGuard::OPERATION_COMMIT_NEW_VERSION,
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
     * Rejects overwriting sealed archival XML/signatures with HTTP 423 Locked (`ERR_LEGAL_HOLD`)
     * while allowing append-only CAdES-A `.sig.vN` cryptographic evidence nodes when explicitly
     * marked `$appendOnlyEvidence = true`.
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
        $node = $file->relationLoaded('node') ? $file->getRelation('node') : $file->node()->first();
        $resolvedCustody = $custodyState ?? NodeDeletionGuard::extractFromProperties($node instanceof Node ? $node->properties : null);
        $artifactName = isset($attributes['original_name']) && is_string($attributes['original_name'])
            ? $attributes['original_name']
            : null;

        if ($resolvedCustody !== []) {
            $this->custodyGuard->assertRevisionCommitAllowed(
                custodyState: $resolvedCustody,
                nowUtc: $nowUtc,
                artifactName: $artifactName,
                appendOnlyEvidence: $appendOnlyEvidence,
                operation: NodeDeletionGuard::OPERATION_COMMIT_NEW_VERSION,
            );
        }

        return $this->create($attributes, $resolvedCustody, $nowUtc, $appendOnlyEvidence);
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
        $resolvedCustody = $custodyState ?? $version->custodyState();
        if ($resolvedCustody !== []) {
            $this->custodyGuard->assertRevisionCommitAllowed(
                custodyState: $resolvedCustody,
                nowUtc: $nowUtc,
                operation: NodeDeletionGuard::OPERATION_SUPERSEDE_REVISION,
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
        $resolvedCustody = $custodyState ?? $version->custodyState();
        if ($resolvedCustody !== []) {
            $this->custodyGuard->assertDeletable($resolvedCustody, $nowUtc);
        }

        $this->database->connection()->table($version->getTable())
            ->where('restored_from_revision_id', $version->getKey())
            ->update(['restored_from_revision_id' => null]);
        $version->delete();
    }

    /**
     * Resolve custody metadata when committing a subsequent revision (number > 1) onto a file.
     *
     * @param  array<string, mixed>  $attributes
     * @return array{
     *     retention_profile?: ?string,
     *     retention_until?: ?string,
     *     litigation_hold?: bool,
     *     open_ended_until_event?: bool,
     *     event_released_at?: ?string,
     *     anchor_at?: ?string
     * }
     */
    private function resolveExistingFileCustody(array $attributes): array
    {
        $number = $attributes['number'] ?? null;
        if (! is_int($number) || $number <= 1) {
            return [];
        }

        $fileId = $attributes['file_id'] ?? null;
        if (! is_int($fileId) && ! is_string($fileId)) {
            return [];
        }

        $fileClass = $this->vaulterConfig->model('file');
        /** @var File|null $file */
        $file = $fileClass::query()->with('node')->whereKey($fileId)->first();
        $node = $file?->node;

        return NodeDeletionGuard::extractFromProperties($node instanceof Node ? $node->properties : null);
    }
}
