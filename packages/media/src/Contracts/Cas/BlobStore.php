<?php

declare(strict_types=1);

namespace Vaulter\Media\Contracts\Cas;

use Packman\Attributes\Api;
use Vaulter\Media\Data\Snapshots\BlobSnapshot;
use Vaulter\Media\ValueObjects\Cas\BlobScope;

/**
 * The high-level content-addressed blob lifecycle: the race-free CAS.
 *
 * commit() stages bytes; commitStaged() reserves the address, promotes or
 * verifies the object, then publishes under the address lock. At transaction
 * level zero, normal promotion and verification run outside SQL transactions.
 * Destructive repairs hold the address lock. A caller's outer transaction
 * remains open throughout the commit.
 * The liveness truth is the pins of the blob
 * ({@see BlobPins}), and ref_count is a reconciled cache of them. An owner
 * pins the committed blob in the same transaction that records its reference.
 */
#[Api]
interface BlobStore
{
    /**
     * Stage the incoming stream, recompute its sha256, and find-or-create the
     * blob for the resolved dedup scope, returning a snapshot of the committed
     * blob (its bytes durable at the canonical key; the id is the committed or
     * deduplicated row's, never derived from the digest). Concurrency-safe: concurrent identical
     * uploads converge on one row via the UNIQUE (scope_key, sha256) backbone (PG
     * advisory lock first; MySQL SELECT…FOR UPDATE; SQLite single-writer). At fixed snapshot isolation
     * a concurrent insert can require a fresh outer transaction. When composing writes, stage the stream
     * before the outer Vaulter transaction and use commitStaged() so every attempt can read the bytes.
     *
     * @param resource $stream
     */
    public function commit(mixed $stream, BlobScope $scope, ?string $disk = null): BlobSnapshot;

    /** Commit prepared bytes without discarding them; the staging caller owns cleanup. */
    public function commitStaged(StagedObject $staged, BlobScope $scope, ?string $disk = null): BlobSnapshot;

    /**
     * A read stream over a committed blob's canonical bytes, or null when absent. The current row is read by the
     * id of $blob (a snapshot or its key); the snapshot's own location is never trusted.
     *
     * @return resource|null
     */
    public function read(BlobSnapshot|int|string $blob): mixed;
}
