<?php

declare(strict_types=1);

namespace Vaulter\Drive\Content;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use Packman\Attributes\Internal;
use RuntimeException;
use Vaulter\Configuration\DatabaseOptions;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Media\Contracts\Cas\BlobPins;

/**
 * Coordinates durable admission, quarantine, finalization, and pin release for
 * server-side derivative/conversion jobs.
 *
 * The source blob is pinned inside the admission transaction under this intent's
 * own reference key (`derivative:<operation_id>`). Finalization and cancellation
 * re-read the intent FOR UPDATE, refuse stale heads / failed scans / revoked
 * auth / exhausted quota without publishing a derivative revision, and release
 * only this intent's own pin key.
 */
#[Internal]
final readonly class DerivativeAdmission
{
    public const string PIN_OWNER_TYPE = 'drive.derivative_intent';

    public const string STATUS_ADMITTED = 'admitted';

    public const string STATUS_QUARANTINED = 'quarantined';

    public const string STATUS_COMMITTED = 'committed';

    public const string STATUS_FAILED = 'failed';

    public const string STATUS_CANCELLED = 'cancelled';

    public const string STATUS_STALE = 'stale';

    private const array TERMINAL_STATUSES = [
        self::STATUS_COMMITTED,
        self::STATUS_FAILED,
        self::STATUS_CANCELLED,
        self::STATUS_STALE,
    ];

    public function __construct(
        private VaulterDatabase $database,
        private BlobPins $pins,
        private DatabaseOptions $databaseOptions,
    ) {}

    /**
     * Admit a derivative job: persist its intent and pin the exact source blob
     * inside one transaction. Idempotent by operationId.
     *
     * @return array<string, mixed>
     */
    public function admit(
        string $operationId,
        int|string|null $tenantId,
        string $driveId,
        string $nodeId,
        string $sourceRevisionId,
        string $sourceBlobId,
        string $derivativeKind,
        string $actorType,
        ?string $actorId,
        int $reservedBytes = 0,
    ): array {
        $this->assertOperationId($operationId);

        if ($reservedBytes < 0) {
            throw new InvalidArgumentException('Reserved bytes for a derivative intent must be non-negative.');
        }

        return $this->database->transaction(function () use (
            $operationId,
            $tenantId,
            $driveId,
            $nodeId,
            $sourceRevisionId,
            $sourceBlobId,
            $derivativeKind,
            $actorType,
            $actorId,
            $reservedBytes,
        ): array {
            $existing = $this->query()->where('operation_id', $operationId)->lockForUpdate()->first();
            if ($existing !== null) {
                return self::attributes($existing);
            }

            $referenceKey = self::referenceKeyFor($operationId);
            $this->pins->pin($sourceBlobId, self::PIN_OWNER_TYPE, $referenceKey);

            $now = Carbon::now();
            $this->query()->insert([
                'operation_id' => $operationId,
                'tenant_id' => $tenantId,
                'drive_id' => $driveId,
                'node_id' => $nodeId,
                'source_revision_id' => $sourceRevisionId,
                'source_blob_id' => $sourceBlobId,
                'derivative_kind' => $derivativeKind,
                'pin_owner_type' => self::PIN_OWNER_TYPE,
                'pin_reference_key' => $referenceKey,
                'actor_type' => $actorType,
                'actor_id' => $actorId,
                'status' => self::STATUS_ADMITTED,
                'reserved_bytes' => $reservedBytes,
                'admitted_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            return $this->find($operationId) ?? throw new RuntimeException('Missing derivative intent after write.');
        });
    }

    /**
     * Record a quarantined derivative output before re-authorization and quota verification.
     *
     * @return array<string, mixed>
     */
    public function quarantine(
        string $operationId,
        string $quarantineBlobId,
        int $resultSizeBytes,
        ?string $resultMimeType,
        string $scanStatus,
    ): array {
        $this->assertOperationId($operationId);

        if ($resultSizeBytes < 0) {
            throw new InvalidArgumentException('Result size bytes must be non-negative.');
        }

        return $this->database->transaction(function () use (
            $operationId,
            $quarantineBlobId,
            $resultSizeBytes,
            $resultMimeType,
            $scanStatus,
        ): array {
            $row = $this->lockIntent($operationId);
            $status = self::field($row, 'status');

            if (in_array($status, self::TERMINAL_STATUSES, true)) {
                return $row;
            }

            $now = Carbon::now();
            $this->query()->where('operation_id', $operationId)->update([
                'status' => self::STATUS_QUARANTINED,
                'quarantine_blob_id' => $quarantineBlobId,
                'result_size_bytes' => $resultSizeBytes,
                'result_mime_type' => $resultMimeType,
                'scan_status' => $scanStatus,
                'updated_at' => $now,
            ]);

            return $this->find($operationId) ?? throw new RuntimeException('Missing derivative intent after write.');
        });
    }

    /**
     * Finalize a derivative intent inside a short transaction.
     *
     * Re-checks authorization, expected source revision vs current head, quota,
     * and scan result. On any refusal, no result_revision_id is attached. In all
     * terminal transitions, only this intent's own pin key is released.
     *
     * @return array<string, mixed>
     */
    public function finalize(
        string $operationId,
        string $expectedSourceRevisionId,
        string $currentHeadRevisionId,
        bool $authorized,
        bool $quotaAvailable,
        bool $scanClean,
        ?string $resultRevisionId = null,
        ?string $failureReason = null,
    ): array {
        $this->assertOperationId($operationId);

        return $this->database->transaction(function () use (
            $operationId,
            $expectedSourceRevisionId,
            $currentHeadRevisionId,
            $authorized,
            $quotaAvailable,
            $scanClean,
            $resultRevisionId,
            $failureReason,
        ): array {
            $row = $this->lockIntent($operationId);
            if (in_array(self::field($row, 'status'), self::TERMINAL_STATUSES, true)) {
                return $row;
            }

            $now = Carbon::now();
            $targetStatus = self::STATUS_COMMITTED;
            $reason = $failureReason;

            if (self::field($row, 'source_revision_id') !== $expectedSourceRevisionId || $currentHeadRevisionId !== $expectedSourceRevisionId) {
                $targetStatus = self::STATUS_STALE;
                $reason ??= 'source_head_changed';
            } elseif (!$authorized) {
                $targetStatus = self::STATUS_FAILED;
                $reason ??= 'authorization_revoked';
            } elseif (!$scanClean) {
                $targetStatus = self::STATUS_FAILED;
                $reason ??= 'scan_rejected';
            } elseif (!$quotaAvailable) {
                $targetStatus = self::STATUS_FAILED;
                $reason ??= 'quota_exceeded';
            }

            $publishedRevisionId = $targetStatus === self::STATUS_COMMITTED ? $resultRevisionId : null;

            $this->query()->where('operation_id', $operationId)->update([
                'status' => $targetStatus,
                'result_revision_id' => $publishedRevisionId,
                'failure_reason' => $reason,
                'completed_at' => $now,
                'released_at' => $now,
                'updated_at' => $now,
            ]);

            $this->pins->unpin(
                self::field($row, 'source_blob_id'),
                self::field($row, 'pin_owner_type'),
                self::field($row, 'pin_reference_key'),
            );

            return $this->find($operationId) ?? throw new RuntimeException('Missing derivative intent after write.');
        });
    }

    /**
     * Cancel an active intent and release only its own pin key.
     *
     * @return array<string, mixed>
     */
    public function cancel(string $operationId, string $reason = 'cancelled'): array
    {
        $this->assertOperationId($operationId);

        return $this->database->transaction(function () use ($operationId, $reason): array {
            $row = $this->lockIntent($operationId);
            if (in_array(self::field($row, 'status'), self::TERMINAL_STATUSES, true)) {
                return $row;
            }

            $now = Carbon::now();
            $this->query()->where('operation_id', $operationId)->update([
                'status' => self::STATUS_CANCELLED,
                'result_revision_id' => null,
                'failure_reason' => $reason,
                'completed_at' => $now,
                'released_at' => $now,
                'updated_at' => $now,
            ]);

            $this->pins->unpin(
                self::field($row, 'source_blob_id'),
                self::field($row, 'pin_owner_type'),
                self::field($row, 'pin_reference_key'),
            );

            return $this->find($operationId) ?? throw new RuntimeException('Missing derivative intent after write.');
        });
    }

    /** @return array<string, mixed>|null */
    public function find(string $operationId): ?array
    {
        $row = $this->query()->where('operation_id', $operationId)->first();

        return $row === null ? null : self::attributes($row);
    }

    /**
     * Reconcile a receipt by operationId (e.g. after a lost response or during rollback).
     *
     * @return array<string, mixed>|null
     */
    public function reconcile(string $operationId): ?array
    {
        return $this->find($operationId);
    }

    public static function referenceKeyFor(string $operationId): string
    {
        return 'derivative:'.$operationId;
    }

    /** @return array<string, mixed> */
    private static function attributes(object $row): array
    {
        $attributes = [];
        foreach (get_object_vars($row) as $name => $value) {
            if (!is_string($name)) {
                throw new RuntimeException('Invalid derivative intent column.');
            }
            $attributes[$name] = $value;
        }

        return $attributes;
    }

    /** @param array<string, mixed> $row */
    private static function field(array $row, string $key): string
    {
        $value = $row[$key] ?? null;
        if (!is_string($value) || $value === '') {
            throw new RuntimeException("Invalid derivative intent field [{$key}].");
        }

        return $value;
    }

    /** @return array<string, mixed> */
    private function lockIntent(string $operationId): array
    {
        $row = $this->query()->where('operation_id', $operationId)->lockForUpdate()->first();
        if ($row === null) {
            throw new RuntimeException("Derivative intent not found for operation_id [{$operationId}].");
        }

        return self::attributes($row);
    }

    private function assertOperationId(string $operationId): void
    {
        if ($operationId === '' || strlen($operationId) > 128) {
            throw new InvalidArgumentException('Derivative operation_id must be 1 to 128 characters.');
        }
    }

    private function query(): Builder
    {
        return $this->database->connection()->table($this->databaseOptions->table('derivative_intents'));
    }
}
