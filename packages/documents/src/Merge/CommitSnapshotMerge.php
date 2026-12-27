<?php

declare(strict_types=1);

namespace Vaulter\Documents\Merge;

use Packman\Attributes\Api;
use UnexpectedValueException;
use Vaulter\Documents\Contracts\AtomicDocumentMutation;
use Vaulter\Documents\Contracts\LockedDocumentMutation;
use Vaulter\Drive\Operations\DriveContext;

/**
 * Commits a pre-validated three-way snapshot merge inside an atomic locked mutation boundary.
 * Verifies scope, remote revision (R), permissions, and idempotent `operationId` receipt before
 * executing a single replace and recording the receipt.
 */
#[Api(since: '1.0')]
final class CommitSnapshotMerge
{
    /** @var array<string, array<string, mixed>> */
    private array $receipts = [];

    public function __construct(
        private readonly ThreeWayDocument $merger = new ThreeWayDocument,
        private readonly ?ReviewMergeGuard $reviewGuard = null,
        private readonly ?AtomicDocumentMutation $atomicMutation = null,
    ) {}

    /**
     * Executes the merge commit inside {@see AtomicDocumentMutation::run()} when configured.
     *
     * @param  array<string, mixed>|null                                                     $base
     * @param  array<string, mixed>                                                          $local
     * @param  array<string, mixed>                                                          $remote
     * @param  array<string, mixed>                                                          $options
     * @param  callable(array<string, mixed>, ?LockedDocumentMutation): array<string, mixed> $commitCallback
     * @return array<string, mixed>
     */
    public function commitLocked(
        DriveContext $context,
        int|string $nodeId,
        ?array $base,
        array $local,
        array $remote,
        array $options,
        callable $commitCallback,
    ): array {
        if ($this->atomicMutation === null) {
            return $this->commit(
                $base,
                $local,
                $remote,
                $options,
                static fn (array $candidate): array => $commitCallback($candidate, null),
            );
        }

        /** @var array<string, mixed> $result */
        $result = $this->atomicMutation->run(
            $context,
            $nodeId,
            fn (LockedDocumentMutation $locked): array => $this->commit(
                $base,
                $local,
                $remote,
                $options,
                static fn (array $candidate): array => $commitCallback($candidate, $locked),
            ),
        );

        return $result;
    }

    /**
     * @param  array<string, mixed>|null                            $base
     * @param  array<string, mixed>                                 $local
     * @param  array<string, mixed>                                 $remote
     * @param  array<string, mixed>                                 $context        Expected: operationId, expectedRemoteRevision, currentRemoteRevision, canEdit, workspaceId, ...
     * @param  callable(array<string, mixed>): array<string, mixed> $commitCallback
     * @return array<string, mixed>
     */
    public function commit(
        ?array $base,
        array $local,
        array $remote,
        array $context,
        callable $commitCallback,
    ): array {
        $operationId = isset($context['operationId']) && is_string($context['operationId']) && $context['operationId'] !== ''
            ? $context['operationId']
            : null;

        // Idempotency guard: if this operationId already produced a receipt, return it without re-writing.
        if ($operationId !== null) {
            $existing = $this->findReceipt($operationId, $context);
            if ($existing !== null) {
                return [
                    'decision' => 'merge',
                    'conflicts' => [],
                    'losses' => [],
                    'receipt' => $existing,
                    'replayed' => true,
                ];
            }
        }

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
        if ($result['decision'] !== 'merge') {
            return $result;
        }

        if (!isset($result['candidate'])) {
            throw new UnexpectedValueException('A merge decision requires a candidate.');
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
        if ($operationId !== null) {
            $this->storeReceipt($operationId, $receipt, $context);
        }

        return [...$result, 'receipt' => $receipt, 'replayed' => false];
    }

    /**
     * @param  array<string, mixed>      $context
     * @return array<string, mixed>|null
     */
    private function findReceipt(string $operationId, array $context): ?array
    {
        if (isset($context['receiptLookup']) && is_callable($context['receiptLookup'])) {
            $found = ($context['receiptLookup'])($operationId);

            if ($found === null) {
                return null;
            }
            if (!is_array($found)) {
                throw new UnexpectedValueException('Invalid snapshot receipt.');
            }
            $receipt = [];
            foreach ($found as $key => $value) {
                if (!is_string($key)) {
                    throw new UnexpectedValueException('Invalid snapshot receipt key.');
                }
                $receipt[$key] = $value;
            }

            return $receipt;
        }

        return $this->receipts[$operationId] ?? null;
    }

    /**
     * @param array<string, mixed> $receipt
     * @param array<string, mixed> $context
     */
    private function storeReceipt(string $operationId, array $receipt, array $context): void
    {
        if (isset($context['receiptStore']) && is_callable($context['receiptStore'])) {
            ($context['receiptStore'])($operationId, $receipt);
        }
        $this->receipts[$operationId] = $receipt;
    }
}
