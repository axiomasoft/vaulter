<?php

declare(strict_types=1);

namespace Vaulter\Drive\Uploads;

use Closure;
use Illuminate\Validation\ValidationException;
use Packman\Attributes\Internal;
use RuntimeException;
use Throwable;
use Vaulter\Contracts\Observability\MetricsRecorder;
use Vaulter\Drive\Configuration\DriveOptions;
use Vaulter\Drive\Contracts\Uploads\UploadProtocolHandler;
use Vaulter\Drive\Data\Snapshots\UploadSessionSnapshot;
use Vaulter\Drive\Enums\Uploads\UploadProtocol;
use Vaulter\Drive\Exceptions\Nodes\NodeNotFoundException;
use Vaulter\Drive\Exceptions\Uploads\OffsetMismatchException;
use Vaulter\Drive\Exceptions\Uploads\StagedUploadMissingException;
use Vaulter\Drive\Exceptions\Uploads\UploadConflictException;
use Vaulter\Drive\Models\Uploads\UploadSession;
use Vaulter\Drive\Repositories\Uploads\UploadPartStoreRepository;
use Vaulter\Drive\Repositories\Uploads\UploadSessionReadRepository;
use Vaulter\Drive\Repositories\Uploads\UploadSessionStoreRepository;
use Vaulter\Support\LoadTier;

/**
 * The tus.io CORE protocol handler. It implements the three core
 * operations directly (no heavy tus framework — self-contained over Flysystem + our
 * session table) and works on ANY disk:
 *
 *   - Creation  → UploadSessionManager::initiate already minted the session + its
 *                 upload_id (the tus Location); initialise() here is a no-op (the
 *                 staged temp is created lazily on the first PATCH).
 *   - HEAD      → offset() returns the AUTHORITATIVE server-side received_bytes (the
 *                 tus Upload-Offset). A second client resuming reads THIS, never its
 *                 own guess — the resume point is server-owned.
 *   - PATCH     → patch() appends an application/offset+octet-stream chunk at the
 *                 declared offset (rejected unless it matches our offset), advances
 *                 received_bytes from the bytes that actually landed on the staged
 *                 temp, and reports whether the upload is now complete.
 *
 * The handler NEVER commits — when received_bytes == total it reports complete and
 * the controller drives CommitUploadAction (assemble→BlobStore.commit).
 */
#[Internal]
final readonly class TusUploadHandler implements UploadProtocolHandler
{
    public function __construct(
        private StagedUpload $staged,
        private UploadSessionStoreRepository $sessions,
        private MetricsRecorder $metrics,
        private UploadSessionManager $manager,
        private UploadPartStoreRepository $parts,
        private DriveOptions $driveConfig,
        private UploadSessionReadRepository $reads,
    ) {}

    public function protocol(): UploadProtocol
    {
        return UploadProtocol::Tus;
    }

    /**
     * Creation is handled by the manager (the session + upload_id already exist).
     * There is no eager staged temp — it is created on the first PATCH.
     *
     * @return array<string, mixed>
     */
    public function initialise(UploadSessionSnapshot $session): array
    {
        return [];
    }

    /**
     * The tus HEAD Upload-Offset: the authoritative server-side resume point.
     * Reconciled against the staged temp's actual length so a crashed PATCH (bytes
     * landed but the row update lost) never reports an offset past the real bytes.
     */
    public function offset(UploadSession $session): int
    {
        $onDisk = $this->staged->size($session);
        $recorded = $session->received_bytes;

        // The smaller of the two is the safe resume point: we only trust bytes that
        // both landed on disk AND were recorded.
        return min($onDisk, $recorded);
    }

    /**
     * Apply a tus PATCH: append the chunk at $offset, advance received_bytes,
     * and report the new offset + whether the upload is complete. The offset MUST
     * match the server's current offset (a tus 409 Conflict otherwise) — the server,
     * not the client, decides where the bytes go.
     *
     * @param  (Closure(UploadSession): void)|null $authorize
     * @param  resource                            $chunk
     * @return array{offset: int, complete: bool}
     */
    public function patch(UploadSession $session, mixed $chunk, int $offset, ?Closure $authorize = null): array
    {
        try {
            return $this->metrics->timing(
                name: 'vaulter_upload_chunk_duration_seconds',
                operation: fn (): array => $this->patchChunk(session: $session, chunk: $chunk, offset: $offset, authorize: $authorize),
                labels: [
                    'protocol' => 'tus',
                    'tier' => LoadTier::label(),
                ],
            );
        } catch (UploadConflictException|OffsetMismatchException $exception) {
            $this->metrics->counter(
                name: 'vaulter_upload_conflict_total',
                labels: ['protocol' => 'tus'],
            );

            throw $exception;
        }
    }

    /**
     * @param  (Closure(UploadSession): void)|null $authorize
     * @param  resource                            $chunk
     * @return array{offset: int, complete: bool}
     */
    private function patchChunk(UploadSession $session, mixed $chunk, int $offset, ?Closure $authorize = null): array
    {
        // Snapshot only the metadata needed to decide this request. Never hold the
        // session lock while consuming the request body or accessing storage.
        [$locked, $last, $retry] = $this->manager->withSession($session, function (UploadSession $locked) use ($offset, $authorize): array {
            $authorize?->__invoke($locked);
            if (!$locked->status->isOpen()) {
                throw ValidationException::withMessages([
                    'status' => "Upload session {$locked->upload_id} is not accepting chunks (status {$locked->status->value}).",
                ]);
            }
            if ($offset < 0 || $offset > $locked->received_bytes) {
                throw new OffsetMismatchException($locked->received_bytes);
            }
            if ($locked->total_size_bytes !== null && $locked->received_bytes > $locked->total_size_bytes) {
                throw UploadConflictException::forClosedSession($locked->upload_id);
            }
            $last = $locked->parts()->orderByDesc('part_no')->first();
            $retry = $offset < $locked->received_bytes && $last !== null
                ? $locked->parts()->where('byte_offset', $offset)->first() : null;

            return [$locked, $last, $retry];
        });

        // Check the snapshot outside the lock. Only legacy objects may have an unacknowledged tail.
        $disk = $this->staged->diskFor($locked);
        $base = $this->staged->keyFor($locked);
        if ($last?->etag !== null) {
            $partKey = $base.'.parts/'.$last->etag;
            if ($last->byte_offset + $last->size_bytes !== $locked->received_bytes
                || !$disk->exists($partKey) || $disk->size($partKey) !== $last->size_bytes) {
                throw StagedUploadMissingException::forSession($locked->upload_id, $locked->received_bytes);
            }
        } elseif ($locked->received_bytes > 0 && (!$disk->exists($base) || $disk->size($base) < $locked->received_bytes)) {
            throw StagedUploadMissingException::forSession($locked->upload_id, $locked->received_bytes);
        }

        if ($offset < $locked->received_bytes) {
            if ($last === null) {
                $matches = $this->staged->rangeMatches($locked, $chunk, $offset);
            } else {
                [$length, $digest] = $this->staged->bufferChunk($chunk, null, $offset);
                // A stale empty finish signal for a deferred upload is a no-op.
                $matches = ($length === 0 && $locked->total_size_bytes === null)
                    || ($retry?->size_bytes === $length && $retry->part_sha256 === $digest);
            }
            if (!$matches) {
                throw new OffsetMismatchException($locked->received_bytes);
            }

            return ['offset' => $locked->received_bytes, 'complete' => $this->reachedTotal($locked, $locked->received_bytes)];
        }

        $buffer = fopen('php://temp', 'w+b');
        if ($buffer === false) {
            throw new RuntimeException('Unable to buffer upload chunk.');
        }
        try {
            $total = $locked->total_size_bytes;
            [$length, $digest] = $this->staged->bufferChunk($chunk, $buffer, $offset, $total);
            $end = $offset + $length;
            $minimum = $this->driveConfig->uploads->resumable->minChunkSize;
            if ($total !== null && $end < $total && $length < $minimum) {
                throw ValidationException::withMessages(['chunk' => "A non-final upload chunk must contain at least {$minimum} bytes."]);
            }
            if ($length === 0 && $total !== null && ($total > 0 || $last !== null)) {
                return ['offset' => $offset, 'complete' => $this->reachedTotal($locked, $offset)];
            }

            // Adopt an existing single object as part 1 exactly once on resume.
            $legacy = $last === null && $offset > 0 ? $this->staged->legacyDigest($locked) : null;
            $ordinal = ($last->part_no ?? ($legacy === null ? 0 : 1)) + 1;
            $token = $length > 0 || ($end === 0 && $last === null) ? bin2hex(random_bytes(16)) : null;
            $commitPossible = false;
            $key = $base.'.parts/'.$token;
            try {
                if ($token !== null && !$disk->writeStream($key, $buffer)) {
                    throw new RuntimeException('Unable to write upload part.');
                }
                $updated = $this->manager->withSession($locked, function (UploadSession $current) use ($authorize, $offset, $total, $end, $ordinal, $length, $digest, $token, $legacy, &$commitPossible): UploadSession {
                    $authorize?->__invoke($current);
                    if (!$current->status->isOpen() || $current->total_size_bytes !== $total) {
                        throw UploadConflictException::forClosedSession($current->upload_id);
                    }
                    if ($current->received_bytes !== $offset || ($end === 0 && $current->parts()->exists())) {
                        throw new OffsetMismatchException($current->received_bytes);
                    }
                    if ($total === null && $length > 0) {
                        $this->manager->assertWithinStagingQuota($current->drive_id, $length);
                    }
                    if ($legacy !== null) {
                        $this->parts->record($current, 1, 0, $offset, partSha256: $legacy);
                    }
                    if ($token !== null) {
                        // tus uses the opaque etag column as the unique object suffix.
                        $this->parts->record($current, $ordinal, $offset, $length, $token, $digest);
                    }

                    $advanced = $this->sessions->advanceReceived($current, $end, $total === null && $length === 0 ? $end : null, expectedOffset: $offset);
                    // Once the callback returns, a lost COMMIT response can hide a durable part.
                    $commitPossible = true;

                    return $advanced;
                });
            } catch (Throwable $failure) {
                if ($token !== null && !$commitPossible) {
                    $disk->delete($key);
                }
                throw $failure;
            }
        } finally {
            fclose($buffer);
        }

        if ($length > 0) {
            $this->metrics->counter(name: 'vaulter_upload_bytes_total', amount: $length, labels: ['protocol' => 'tus']);
        }

        return ['offset' => $end, 'complete' => $this->reachedTotal($updated, $end)];
    }

    /**
     * Whether every declared byte has been received. With a known total the
     * gate is received_bytes >= total. With an unknown total a zero-length PATCH
     * at the current offset records the staged length; until that write the
     * total stays null and the upload stays incomplete.
     */
    public function isComplete(UploadSessionSnapshot $session): bool
    {
        $current = $this->current($session);

        return $this->reachedTotal($current, $current->received_bytes);
    }

    /**
     * tus has no server-side multipart state to reclaim — the staged temp discard is
     * done by the manager. No-op.
     */
    public function abort(UploadSessionSnapshot $session): void
    {
        // Nothing protocol-side to release for tus.
    }

    /** The current session behind a snapshot: its status, totals and offset are the ones decided on. */
    private function current(UploadSessionSnapshot $session): UploadSession
    {
        return $this->reads->find($session->id) ?? throw NodeNotFoundException::forId('upload');
    }

    /**
     * Known length: staged bytes cover total_size_bytes. Unknown length is
     * incomplete until a zero-length PATCH records that total.
     */
    private function reachedTotal(UploadSession $session, int $received): bool
    {
        $total = $session->total_size_bytes;

        if ($total === null) {
            return false;
        }

        return $received >= $total;
    }
}
