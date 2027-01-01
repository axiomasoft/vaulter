<?php

declare(strict_types=1);

namespace Vaulter\Documents\Merge;

use LogicException;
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
     * AtomicDocumentMutation authorizes the edit. The caller must supply an integer
     * expectedStateVersion in $options. The locked snapshot supersedes $remote.
     *
     * @param  array<string, mixed>|null                                                    $base
     * @param  array<string, mixed>                                                         $local
     * @param  array<string, mixed>                                                         $remote
     * @param  array<string, mixed>                                                         $options
     * @param  callable(array<string, mixed>, LockedDocumentMutation): array<string, mixed> $commitCallback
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
            throw new LogicException('A locked merge requires AtomicDocumentMutation.');
        }

        $key = $this->receiptKey($options, ['locked', $context->driveId(), $context->actor->ref(), (string) $nodeId]);
        $result = $this->atomicMutation->run(
            $context,
            $nodeId,
            function (LockedDocumentMutation $locked) use ($base, $local, $options, $commitCallback, $key): array {
                $snapshot = $locked->snapshot();
                if (($options['expectedStateVersion'] ?? null) !== $snapshot->position) {
                    return $this->staleRevision();
                }

                $remote = $snapshot->content->toArray();
                unset($remote['canEdit']);

                return $this->commitAuthorized(
                    $base,
                    $local,
                    $remote,
                    $options,
                    static fn (array $candidate): array => $commitCallback($candidate, $locked),
                    $key,
                    checkRemoteRevision: false,
                );
            },
        );

        // A rolled-back transaction attempt must never leave a replayable receipt.
        $this->rememberReceipt($key, $result);

        return $result;
    }

    /**
     * Unlocked callers must explicitly authorize the edit with canEdit=true.
     * Default receipts live only on this instance. Supply scoped receiptLookup
     * and receiptStore callbacks for durable replay across workers.
     *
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
        if (($context['canEdit'] ?? null) !== true) {
            return ['decision' => 'blocked', 'reason' => 'permission_denied', 'conflicts' => [], 'losses' => []];
        }

        $key = $this->receiptKey($context, [
            'unlocked',
            $context['workspaceId'] ?? null,
            $context['actorId'] ?? null,
            $context['nodeId'] ?? null,
        ]);
        $result = $this->commitAuthorized($base, $local, $remote, $context, $commitCallback, $key, checkRemoteRevision: true);
        $this->rememberReceipt($key, $result);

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
    private function commitAuthorized(
        ?array $base,
        array $local,
        array $remote,
        array $context,
        callable $commitCallback,
        ?string $key,
        bool $checkRemoteRevision,
    ): array {
        $operationId = $context['operationId'] ?? null;

        // Idempotency guard: if this operationId already produced a receipt, return it without re-writing.
        if ($key !== null && is_string($operationId)) {
            $existing = $this->findReceipt($operationId, $context, $key);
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

        if (
            $checkRemoteRevision
            && isset($context['expectedRemoteRevision'], $context['currentRemoteRevision'])
            && $context['expectedRemoteRevision'] !== $context['currentRemoteRevision']
        ) {
            return $this->staleRevision();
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
        if ($key !== null && is_string($operationId) && is_callable($context['receiptStore'] ?? null)) {
            ($context['receiptStore'])($operationId, $receipt);
        }

        return [...$result, 'receipt' => $receipt, 'replayed' => false];
    }

    /**
     * @param  array<string, mixed>      $context
     * @return array<string, mixed>|null
     */
    private function findReceipt(string $operationId, array $context, string $receiptKey): ?array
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

        return $this->receipts[$receiptKey] ?? null;
    }

    /**
     * @param array<string, mixed> $context
     * @param list<mixed>          $scope
     */
    private function receiptKey(array $context, array $scope): ?string
    {
        $id = $context['operationId'] ?? null;

        return is_string($id) && $id !== '' ? serialize([$scope, $id]) : null;
    }

    /** @param array<string, mixed> $result */
    private function rememberReceipt(?string $key, array $result): void
    {
        if ($key !== null && ($result['replayed'] ?? null) === false) {
            /** @var array<string, mixed> $receipt */
            $receipt = $result['receipt'];
            $this->receipts[$key] = $receipt;
        }
    }

    /** @return array<string, mixed> */
    private function staleRevision(): array
    {
        return [
            'decision' => 'conflict',
            'reason' => 'stale_remote_revision',
            'conflicts' => [['code' => 'stale_remote_revision']],
            'losses' => [],
        ];
    }
}
