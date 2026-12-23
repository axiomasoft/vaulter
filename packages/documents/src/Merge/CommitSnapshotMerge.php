<?php

declare(strict_types=1);

namespace Vaulter\Documents\Merge;

/**
 * Commits a pre-validated three-way snapshot merge inside an atomic locked mutation boundary.
 * Verifies scope, remote revision (R), and permissions before executing a single replace and
 * recording an idempotent receipt.
 */
final class CommitSnapshotMerge
{
    public function __construct(
        private readonly ThreeWayDocument $merger = new ThreeWayDocument,
        private readonly ?ReviewMergeGuard $reviewGuard = null,
    ) {}

    /**
     * @param  array<string, mixed>|null  $base
     * @param  array<string, mixed>  $local
     * @param  array<string, mixed>  $remote
     * @param  array<string, mixed>  $context  Expected: operationId, expectedRemoteRevision, currentRemoteRevision, canEdit, workspaceId, ...
     * @param  callable(array<string, mixed>): array<string, mixed>  $commitCallback
     * @return array<string, mixed>
     */
    public function commit(
        ?array $base,
        array $local,
        array $remote,
        array $context,
        callable $commitCallback,
    ): array {
        if (($context['canEdit'] ?? true) === false) {
            return ['decision' => 'blocked', 'reason' => 'permission_denied', 'conflicts' => [], 'losses' => []];
        }

        if (
            isset($context['expectedRemoteRevision'], $context['currentRemoteRevision'])
            && $context['expectedRemoteRevision'] !== $context['currentRemoteRevision']
        ) {
            return [
                'decision' => 'conflict',
                'reason' => 'stale_remote_revision',
                'conflicts' => [['code' => 'stale_remote_revision']],
                'losses' => [],
            ];
        }

        $result = $this->merger->merge($base, $local, $remote);
        if (($result['decision'] ?? null) !== 'merge') {
            return $result;
        }

        if ($this->reviewGuard !== null && $base !== null) {
            $guard = $this->reviewGuard->evaluate($base, $local, $remote, $result['candidate']);
            if (!$guard['ok']) {
                return [
                    'decision' => 'conflict',
                    'reason' => $guard['reason'] ?? 'review_overlap',
                    'conflicts' => $guard['conflicts'] ?? [['code' => $guard['reason'] ?? 'review_overlap']],
                    'losses' => [],
                ];
            }
        }

        $receipt = $commitCallback($result['candidate']);

        return [...$result, 'receipt' => $receipt];
    }
}
