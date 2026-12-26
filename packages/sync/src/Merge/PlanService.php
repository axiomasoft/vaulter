<?php

declare(strict_types=1);

namespace Vaulter\Sync\Merge;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use stdClass;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Sync\CommandLedger;
use Vaulter\Sync\OperationStatus;

/**
 * Two-phase merge preview and conditional commit service.
 * Side effects must run outside the retryable owner callback.
 */
final class PlanService
{
    public const string TABLE = 'sync_merge_plans';

    public const int DEFAULT_TTL_SECONDS = 900;

    public const string RULES_VERSION = '1';

    /** @var array<string, int> */
    private array $metrics = [];

    public function __construct(
        private readonly VaulterDatabase $database,
        private readonly CommandLedger $ledger,
        private readonly int $ttlSeconds = self::DEFAULT_TTL_SECONDS,
    ) {}

    /**
     * Create an immutable preview plan pinned to B, L, and expected R.
     *
     * @param array{
     *     tenant: string,
     *     actor: string,
     *     client_binding: string,
     *     document_id: string,
     *     base_revision_id: string,
     *     local_revision_id: string,
     *     expected_remote_revision_id: string,
     *     mode?: string,
     *     conflict_ids?: list<string>,
     *     rules_version?: string,
     *     plan_id?: string,
     * } $input
     * @return array<string, mixed>
     */
    public function preview(array $input): array
    {
        $now = Carbon::now();
        $expiresAt = $now->copy()->addSeconds($this->ttlSeconds);
        $planId = $input['plan_id'] ?? ('plan-'.Str::uuid()->toString());
        $mode = $input['mode'] ?? 'snapshot';
        $rulesVersion = $input['rules_version'] ?? self::RULES_VERSION;
        $conflictIds = array_values(array_unique($input['conflict_ids'] ?? []));
        sort($conflictIds);

        $digest = 'sha256:'.hash('sha256', json_encode([
            $planId,
            $input['tenant'], $input['actor'], $input['client_binding'],
            $input['document_id'],
            $input['base_revision_id'],
            $input['local_revision_id'],
            $input['expected_remote_revision_id'],
            $rulesVersion,
            $mode,
            $conflictIds,
        ], JSON_THROW_ON_ERROR));

        $row = [
            'plan_id' => $planId,
            'tenant' => $input['tenant'],
            'actor' => $input['actor'],
            'client_binding' => $input['client_binding'],
            'document_id' => $input['document_id'],
            'base_revision_id' => $input['base_revision_id'],
            'local_revision_id' => $input['local_revision_id'],
            'expected_remote_revision_id' => $input['expected_remote_revision_id'],
            'digest' => $digest,
            'rules_version' => $rulesVersion,
            'mode' => $mode,
            'conflict_ids' => json_encode($conflictIds, JSON_THROW_ON_ERROR),
            'state' => 'previewed',
            'merged_revision_id' => null,
            'operation_id' => null,
            'created_at' => $now->toIso8601String(),
            'expires_at' => $expiresAt->toIso8601String(),
            'committed_at' => null,
        ];

        $this->connection()->table(self::TABLE)->insert($row);
        $this->recordMetric('merge.preview.created');

        return [
            ...$row,
            'conflict_ids' => $conflictIds,
        ];
    }

    /**
     * Commit a preview plan conditionally via the owner callback.
     * Checks access and prior receipt BEFORE checking expected remote revision R.
     *
     * @param  (Closure(string): void)|null $afterCommit Non-retryable side effect run outside the owner callback.
     * @return array<string, mixed>
     */
    public function commit(CommitPlan $plan, MergeOwner $owner, ?Closure $afterCommit = null): array
    {
        $stored = $this->findPlan($plan->planId);
        if ($stored === null) {
            return $this->reject('foreign_plan', 404);
        }

        if ($stored->tenant !== $plan->tenant
            || $stored->actor !== $plan->actor
            || $stored->client_binding !== $plan->clientBinding) {
            return $this->reject('foreign_plan', 403);
        }

        $decisionError = $this->validateDecisions($stored, $plan);
        if ($decisionError !== null) {
            return $this->reject($decisionError, 422);
        }

        if (!hash_equals(self::stringValue($stored->digest ?? null), $plan->digest)) {
            return $this->reject('digest_mismatch', 409);
        }

        $documentId = self::stringValue($stored->document_id ?? null);
        $payloadDigest = 'sha256:'.hash('sha256', json_encode([
            $plan->digest, $plan->mode, $plan->expectedRemoteRevisionId, $plan->decisionsDigest(),
        ], JSON_THROW_ON_ERROR));

        $result = $owner->execute($documentId, function () use ($stored, $plan, $owner, $documentId, $payloadDigest): array {
            if (!$owner->canCommit($plan->tenant, $plan->actor, $documentId)) {
                return $this->reject('access_denied', 403);
            }

            $prior = $this->ledger->status([
                'installation' => $plan->installation,
                'tenant' => $plan->tenant,
                'actor' => $plan->actor,
                'client_binding' => $plan->clientBinding,
                'operation_id' => $plan->operationId,
            ]);

            if ($prior !== null) {
                if ($prior['status'] === OperationStatus::Unknown->value) {
                    return $this->reject(self::stringValue($prior['error_code'] ?? null, 'sync_window_expired'), 410);
                }
                if (!hash_equals(self::stringValue($prior['payload_digest'] ?? null), $payloadDigest)) {
                    return $this->reject('payload_digest_mismatch', 409);
                }

                if ($prior['status'] !== OperationStatus::Applied->value || $prior['owner_revision'] === null) {
                    return $this->reject('operation_pending', 202);
                }
                $this->recordMetric('merge.commit.duplicate');

                return [
                    'ok' => true,
                    'http_status' => 200,
                    'status' => OperationStatus::Duplicate->value,
                    'error_code' => null,
                    'plan_id' => $plan->planId,
                    'operation_id' => $plan->operationId,
                    'merged_revision_id' => $prior['owner_revision'],
                    'digest' => $plan->digest,
                ];
            }

            // Re-read under the owner lock. Only a matching receipt can replay a consumed plan.
            $current = $this->findPlan($plan->planId);
            if ($current === null || $current->state !== 'previewed') {
                return $this->reject('plan_consumed', 410);
            }
            $expiresAt = Carbon::parse(self::stringValue($stored->expires_at ?? null));
            if ($expiresAt->lessThanOrEqualTo(Carbon::now())) {
                return $this->reject('plan_expired', 410);
            }

            $currentMode = $owner->currentMode($documentId);
            if ($stored->mode !== $plan->mode || $stored->mode !== $currentMode) {
                return $this->reject('mode_mismatch', 409);
            }

            $expectedRemote = self::stringValue($stored->expected_remote_revision_id ?? null);
            $currentRemote = $owner->currentRemoteRevision($documentId);
            if ($currentRemote !== $expectedRemote
                || $plan->expectedRemoteRevisionId !== $expectedRemote) {
                return $this->reject('stale_remote', 412);
            }

            $mergedRevisionId = 'rev-m-'.substr(hash('sha256', $plan->planId.':'.$plan->operationId.':'.$payloadDigest), 0, 12);

            $receipt = $this->ledger->submit([
                'installation' => $plan->installation,
                'tenant' => $plan->tenant,
                'actor' => $plan->actor,
                'client_binding' => $plan->clientBinding,
                'operation_id' => $plan->operationId,
                'action' => 'merge.commit',
                'payload_digest' => $payloadDigest,
                'base_remote_revision' => $expectedRemote,
            ], static function () use ($owner, $documentId, $plan, $mergedRevisionId): string {
                $owner->recordMergedRevision($documentId, $plan, $mergedRevisionId);

                return $mergedRevisionId;
            });

            if ($receipt['status'] !== OperationStatus::Applied->value) {
                return $this->reject(self::stringValue($receipt['error_code'] ?? null, 'commit_conflict'), 409);
            }

            $this->connection()->table(self::TABLE)
                ->where('plan_id', $plan->planId)
                ->update([
                    'state' => 'committed',
                    'merged_revision_id' => $mergedRevisionId,
                    'operation_id' => $plan->operationId,
                    'committed_at' => Carbon::now()->toIso8601String(),
                ]);

            $this->recordMetric('merge.commit.applied');

            return [
                'ok' => true,
                'http_status' => 201,
                'status' => OperationStatus::Applied->value,
                'error_code' => null,
                'plan_id' => $plan->planId,
                'operation_id' => $plan->operationId,
                'merged_revision_id' => $mergedRevisionId,
                'digest' => $plan->digest,
            ];
        });

        if (($result['ok'] ?? false) === true
            && ($result['status'] ?? null) === OperationStatus::Applied->value
            && $afterCommit !== null) {
            $afterCommit(self::stringValue($result['merged_revision_id'] ?? null));
        }

        return $result;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function status(string $planId, string $tenant, string $actor, string $clientBinding): ?array
    {
        $row = $this->findPlan($planId);
        if ($row === null
            || $row->tenant !== $tenant
            || $row->actor !== $actor
            || $row->client_binding !== $clientBinding) {
            return null;
        }

        return [
            'plan_id' => $row->plan_id,
            'document_id' => $row->document_id,
            'base_revision_id' => $row->base_revision_id,
            'local_revision_id' => $row->local_revision_id,
            'expected_remote_revision_id' => $row->expected_remote_revision_id,
            'digest' => $row->digest,
            'rules_version' => $row->rules_version,
            'mode' => $row->mode,
            'state' => $row->state,
            'merged_revision_id' => $row->merged_revision_id,
            'operation_id' => $row->operation_id,
            'created_at' => $row->created_at,
            'expires_at' => $row->expires_at,
            'committed_at' => $row->committed_at,
        ];
    }

    /**
     * @return array<string, int>
     */
    public function metrics(): array
    {
        return $this->metrics;
    }

    private function validateDecisions(stdClass $stored, CommitPlan $plan): ?string
    {
        /** @var list<string> $expected */
        $expected = json_decode(self::stringValue($stored->conflict_ids ?? null, '[]'), true, flags: JSON_THROW_ON_ERROR);
        $expectedSet = array_flip($expected);
        $seen = [];

        foreach ($plan->decisions as $decision) {
            $id = $decision['conflict_id'];
            if (!isset($expectedSet[$id])) {
                return 'unknown_conflict';
            }
            if (isset($seen[$id])) {
                return 'duplicate_decision';
            }
            if (!in_array($decision['choice'], ['local', 'remote', 'manual'], true)
                || ($decision['choice'] === 'manual' && trim($decision['content_digest'] ?? '') === '')) {
                return 'invalid_decision';
            }
            $seen[$id] = true;
        }

        if (count($seen) !== count($expectedSet)) {
            return 'incomplete_decisions';
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function reject(string $errorCode, int $httpStatus): array
    {
        $this->recordMetric('merge.reject.'.$errorCode);

        return [
            'ok' => false,
            'http_status' => $httpStatus,
            'status' => OperationStatus::Conflict->value,
            'error_code' => $errorCode,
            'code' => match ($errorCode) {
                'access_denied' => 'access_revoked',
                'foreign_plan' => 'not_found',
                'mode_mismatch' => 'mode_changed',
                'payload_digest_mismatch' => 'duplicate_payload',
                default => $errorCode,
            },
            'plan_id' => null,
            'operation_id' => null,
            'merged_revision_id' => null,
        ];
    }

    private function recordMetric(string $code): void
    {
        $this->metrics[$code] = ($this->metrics[$code] ?? 0) + 1;
    }

    private function findPlan(string $planId): ?stdClass
    {
        $row = $this->connection()->table(self::TABLE)
            ->where('plan_id', $planId)
            ->first();

        return $row instanceof stdClass ? $row : null;
    }

    private function connection(): Connection
    {
        return $this->database->connection();
    }

    private static function stringValue(mixed $value, string $fallback = ''): string
    {
        return is_string($value) ? $value : $fallback;
    }
}
