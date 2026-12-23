<?php

declare(strict_types=1);

namespace Vaulter\Sync\Merge;

use Closure;

/**
 * Owner boundary for conditional merge commits. Implementations run $callback
 * inside the owner's transaction/lock so access checks, receipt lookup, CAS on
 * expected remote revision R, and outbox recording happen atomically.
 */
interface MergeOwner
{
    /**
     * Execute a retryable owner callback for the given document.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function execute(string $documentId, Closure $callback): mixed;

    public function canCommit(string $tenant, string $actor, string $documentId): bool;

    public function currentRemoteRevision(string $documentId): ?string;

    public function currentMode(string $documentId): string;

    public function recordMergedRevision(string $documentId, CommitPlan $plan, string $mergedRevisionId): void;
}
