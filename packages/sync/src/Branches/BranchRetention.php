<?php

declare(strict_types=1);

namespace Vaulter\Sync\Branches;

use Vaulter\Documents\Contracts\RevisionPruneProtection;

/**
 * Protects base revisions B held by open offline sync branches during document pruning.
 *
 * Implements {@see RevisionPruneProtection} so GC cannot drop a revision while any
 * branch in `issuing`, `pinned`, or `active` state references it — even when two
 * branches share the same external name or were restored from different backups.
 */
final readonly class BranchRetention implements RevisionPruneProtection
{
    public function __construct(
        private BranchRepository $branches,
    ) {}

    /** @return list<string> */
    public function protectedRevisionIds(string $documentId): array
    {
        return $this->branches->protectedBaseRevisions($documentId);
    }

    /**
     * Renew retention for a single branch only.
     */
    public function renewBranch(string $branchId, string $newExpiresAt): void
    {
        $this->branches->renewExpiry($branchId, $newExpiresAt);
    }

    /**
     * Expire branches whose retention window has elapsed.
     */
    public function expireElapsed(string $nowIso): int
    {
        return $this->branches->expireBefore($nowIso);
    }
}
