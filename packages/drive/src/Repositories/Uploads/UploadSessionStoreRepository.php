<?php

declare(strict_types=1);

namespace Vaulter\Drive\Repositories\Uploads;

use Closure;
use Illuminate\Database\QueryException;
use Packman\Attributes\Internal;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Drive\Configuration\DriveOptions;
use Vaulter\Drive\Enums\Uploads\UploadStatus;
use Vaulter\Drive\Exceptions\Uploads\UploadConflictException;
use Vaulter\Drive\Models\Uploads\UploadSession;
use Vaulter\ValueObjects\Access\ActorRef;

/**
 * Write-side row work for v_upload_sessions. Bare create + the
 * lifecycle transitions (status, received_bytes, assembled_blob_id). It opens NO
 * transactions — the UploadSessionManager / CommitUploadAction wrap it — and makes
 * no business decision: received_bytes is advanced from the bytes the caller already
 * staged, and the status moves are pure row writes.
 */
#[Internal]
final class UploadSessionStoreRepository
{
    public function __construct(
        private readonly VaulterDatabase $database,
        private readonly DriveOptions $driveConfig,
    ) {}

    /** The cap spans drives, including when this actor has no rows yet. */
    public function lockActor(ActorRef $actor): void
    {
        if ($this->database->advisoryLock($this->actorKey($actor))) {
            return;
        }

        $connection = $this->database->connection();
        if ($this->database->driver() === 'sqlite') {
            // Acquire SQLite's writer lock before reading the count, even for an empty table.
            $model = $this->driveConfig->model('upload_session');
            $model::query()->whereRaw('1 = 0')->toBase()->update(['received_bytes' => 0]);

            return;
        }

        // MySQL/MariaDB named locks belong to the connection, including across
        // savepoints. Keep the lock until the enclosing transaction finishes.
        $release = $this->acquireNamedActorLock($actor);
        $connection->afterCommit($release);
        $connection->afterRollBack($release);
    }

    private function actorKey(ActorRef $actor): string
    {
        return 'vaulter:upload-actor:'.json_encode([$actor->type, (string) $actor->id], JSON_THROW_ON_ERROR);
    }

    /** @return Closure(): void */
    public function acquireNamedActorLock(ActorRef $actor): Closure
    {
        $connection = $this->database->connection();
        $name = hash('sha256', $this->actorKey($actor));
        $acquired = $connection->scalar('SELECT GET_LOCK(?, 10)', [$name], false);
        if (!in_array($acquired, [1, '1'], true)) {
            throw new TooManyRequestsHttpException(message: 'Upload session admission is busy for this actor.');
        }

        return static function () use ($connection, $name): void {
            $connection->selectOne('SELECT RELEASE_LOCK(?)', [$name], false);
        };
    }

    /**
     * @param array<string, mixed> $attributes
     */
    public function create(array $attributes): UploadSession
    {
        // forceFill: $attributes is a server-built literal array
        // from UploadSessionManager::initiate, never raw request input.
        $model = $this->driveConfig->model('upload_session');
        $session = new $model;
        $session->forceFill($attributes);
        $session->save();

        // Refresh so DB-default columns (received_bytes, status) are hydrated for the
        // caller (the manager returns the row straight back to the controller).
        return $session->refresh();
    }

    /**
     * Take the per-session lock as the FIRST statement of the tus PATCH transaction
     * and return the fresh, locked row. The lock is held for
     * the whole "read offset → append → advance received_bytes" window so two
     * concurrent PATCH can never both read the same offset and clobber each other's
     * bytes. Its received_bytes/status are the authoritative values the handler must
     * act on — never the possibly-stale argument model (that would take the lock but
     * act on old data, defeating it).
     *
     * The lock is NON-BLOCKING on every engine that has one, because "I could not take
     * the lock" is a first-class ANSWER here, not a delay to sit out: a PATCH turns it
     * into an immediate 409 instead of piling up blocked requests behind a retry storm
     * and the sweeper turns it into "skip, this session is alive".
     *
     *  - pgsql : pg_try_advisory_xact_lock keyed by upload_id (the same advisory-lock
     *            seam BlobStore uses, in its try_ form). Releases at COMMIT/ROLLBACK.
     *  - mysql : SELECT … FOR UPDATE NOWAIT on the row (MySQL 8 / MariaDB 10.3, the
     *            engines the compatibility guide declares). A plain blocking
     *            lockForUpdate() here silently broke the contract above on MySQL alone
     * the sweeper never got its UploadConflictException, it
     *            WAITED on the PATCH's row lock instead and, at innodb_lock_wait_timeout,
     *            threw a raw QueryException — which SweepUploadsCommand does not catch, so
     *            one live upload aborted the whole scheduled sweep and left every remaining
     *            stale session unswept. NOWAIT fails instantly and is mapped, below, onto
     *            the same conflict the other engines raise.
     *  - sqlite: no row lock, but the single-writer transaction serialises the
     *            critical section, so the fresh read alone is correct.
     *
     * The same seam is taken by every OTHER actor that touches those staged bytes, which is
     * the whole point: the sweeper/abort path (UploadSessionManager::expire / abort)
     * and the commit path (UploadSessionManager::commitAssembled, — an Assembled
     * session is reclaimable, so streaming its bytes into BlobStore must exclude the sweeper
     * exactly as a PATCH does). Reclaiming a session's staged bytes, appending to them and
     * committing them are ONE critical section; none of the three can interleave.
     *
     * The pgsql key is 64-bit (`hashtextextended`): the 32-bit `hashtext` shares
     * a key between two DIFFERENT upload_ids often enough to matter (birthday bound over
     * int4), and a collision there means a PATCH on session A is refused with a bogus 409
     * because an unrelated session B holds the lock.
     */
    public function acquireForPatch(UploadSession $session): UploadSession
    {
        $connection = $this->database->connection();
        $driver = $connection->getDriverName();

        if ($driver === 'pgsql') {
            // Non-blocking: pg_try_advisory_xact_lock returns false when another
            // PATCH already holds the upload_id lock → immediate conflict, no wait.
            $granted = $connection->selectOne(
                'SELECT pg_try_advisory_xact_lock(hashtextextended(?, 0)) AS granted',
                ['upload:'.$session->upload_id],
            );

            if (!is_object($granted) || ($granted->granted ?? false) !== true) {
                throw UploadConflictException::forSession($session->upload_id);
            }

            return $this->freshSession($session, lock: 'for update');
        }

        if ($driver === 'mysql' || $driver === 'mariadb') {
            try {
                return $this->freshSession($session, lock: 'for update nowait');
            } catch (QueryException $e) {
                if (!$this->isLockNotAvailable($e)) {
                    throw $e;
                }

                throw UploadConflictException::forSession($session->upload_id);
            }
        }

        // SQLite: single-writer serialises the critical section, so the fresh read is enough.
        return $this->freshSession($session, lock: null);
    }

    /**
     * Re-read the session row inside the current transaction, optionally under a lock
     * clause (a raw clause, not lockForUpdate(): NOWAIT has no builder shorthand).
     */
    private function freshSession(UploadSession $session, ?string $lock): UploadSession
    {
        $model = $this->driveConfig->model('upload_session');
        $query = $model::query()->whereKey($session->getKey());

        if ($lock !== null) {
            $query->lock($lock);
        }

        return $query->firstOrFail();
    }

    /**
     * Did MySQL/MariaDB refuse the row lock because someone else holds it — as opposed to
     * failing for a real reason (missing table, dead connection), which must NOT be dressed
     * up as a conflict and swallowed by the sweeper.
     *
     *  - 3572 ER_LOCK_NOWAIT      — MySQL 8: "lock(s) could not be acquired immediately".
     *  - 1205 ER_LOCK_WAIT_TIMEOUT — what MariaDB raises for the same NOWAIT refusal, and
     *    what a host that pinned an engine without NOWAIT would hit on its lock timeout.
     */
    private function isLockNotAvailable(QueryException $e): bool
    {
        $code = $e->errorInfo[1] ?? null;

        return $code === 3572 || $code === 1205;
    }

    /**
     * Move the session to a new lifecycle status. The legal transition is the
     * caller's responsibility (the manager guards it via UploadStatus::canTransitionTo).
     */
    public function transition(UploadSession $session, UploadStatus $status): UploadSession
    {
        $session->forceFill(['status' => $status])->save();

        return $session;
    }

    /**
     * Advance the authoritative server-side received_bytes offset after a tus PATCH
     * chunk has been appended. The session flips to Uploading on the first
     * write. The offset is SET (not incremented) from the staged temp's new length,
     * so a re-sent identical chunk is idempotent.
     *
     * COMPARE-AND-SET on the status: the write only lands while
     * the session is still OPEN. The previous unconditional `forceFill(status =>
     * Uploading)` could RESURRECT a session another actor had just moved to a terminal
     * state (Expired by the sweeper, Aborted by the client) — the row went back to
     * Uploading with a received_bytes that no longer described any real file. Zero rows
     * affected means someone else won the race → a conflict, not a silent overwrite.
     *
     * $totalSizeBytes, when not null, records a length on the same write (the staged
     * size a zero-length PATCH just finished). Null does not touch total_size_bytes,
     * so a length the client already declared is never replaced.
     */
    public function advanceReceived(UploadSession $session, int $receivedBytes, ?int $totalSizeBytes = null, ?int $expectedOffset = null): UploadSession
    {
        $model = $this->driveConfig->model('upload_session');

        $attributes = [
            'received_bytes' => $receivedBytes,
            'status' => UploadStatus::Uploading->value,
            'updated_at' => now(),
        ];

        if ($totalSizeBytes !== null) {
            $attributes['total_size_bytes'] = $totalSizeBytes;
        }

        $open = $model::query()
            ->whereKey($session->getKey())
            ->whereIn('status', [UploadStatus::Initiated->value, UploadStatus::Uploading->value]);
        if ($expectedOffset !== null) {
            $open->where('received_bytes', $expectedOffset);
        }

        // MySQL reports changed rows. A no-op is safe only while the same
        // open session still matches the expected offset.
        $mustAdvance = $expectedOffset !== null && $receivedBytes !== $expectedOffset;
        if ($open->update($attributes) === 0 && ($mustAdvance || !$open->exists())) {
            throw UploadConflictException::forClosedSession($session->upload_id);
        }

        return $session->refresh();
    }

    /**
     * Stamp the assembled blob id + flip to Committed once the assembled bytes have
     * gone through BlobStore.commit. The single writer of
     * assembled_blob_id.
     *
     * COMPARE-AND-SET on Assembled — the last writer that was still
     * a plain forceFill after gave one to advanceReceived(). It closes the same
     * resurrection hole on the OTHER end of the lifecycle: `scopeSweepable` includes an
     * Assembled session past its TTL, so a sweeper may reclaim the row (staged bytes
     * discarded, status → Expired) while the commit is streaming those very bytes into
     * BlobStore — and the unconditional forceFill then declared that terminal, byte-less
     * session Committed, with an assembled_blob_id pointing at whatever the CAS happened to
     * hash. Zero rows affected means someone else won → a conflict, never a silent
     * overwrite; the commit transaction rolls back with it.
     */
    public function markCommitted(UploadSession $session, int|string $assembledBlobId, int|string|null $resultNodeId = null, int|string|null $resultRevisionId = null, ?string $inputFingerprint = null): UploadSession
    {
        if ($session->status !== UploadStatus::Assembled || $resultNodeId === null || $resultRevisionId === null || $inputFingerprint === null || preg_match('/^[a-f0-9]{64}$/', $inputFingerprint) !== 1) {
            throw UploadConflictException::forClosedSession($session->upload_id);
        }
        $nodeClass = app(DriveOptions::class)->model('node');
        $node = $nodeClass::query()->where('drive_id', $session->drive_id)->whereKey($resultNodeId)->first();
        $file = $node?->file()->first();
        $revision = $file?->versions()->whereKey($resultRevisionId)->first();
        if ($revision === null || (string) $node->tenant_id !== (string) $session->tenant_id || (string) $revision->tenant_id !== (string) $session->tenant_id || (string) $revision->blob_id !== (string) $assembledBlobId || (string) $file->current_revision_id !== (string) $resultRevisionId) {
            throw UploadConflictException::forClosedSession($session->upload_id);
        }
        $model = $this->driveConfig->model('upload_session');

        $affected = $model::query()
            ->whereKey($session->getKey())
            ->where('status', UploadStatus::Assembled->value)
            ->update([
                'assembled_blob_id' => $assembledBlobId,
                'result_blob_id' => $assembledBlobId,
                'result_node_id' => $resultNodeId,
                'result_revision_id' => $resultRevisionId,
                'input_fingerprint' => $inputFingerprint,
                'cleanup_pending' => true,
                'cleanup_available_at' => now(),
                'status' => UploadStatus::Committed->value,
                'updated_at' => now(),
            ]);

        if ($affected === 0) {
            throw UploadConflictException::forClosedSession($session->upload_id);
        }

        return $session->refresh();
    }
}
