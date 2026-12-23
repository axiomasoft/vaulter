<?php

declare(strict_types=1);

namespace Vaulter\Sync;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Support\Carbon;
use RuntimeException;
use stdClass;
use Vaulter\Database\VaulterDatabase;

/**
 * Persistent sync command ledger scoped by (installation, tenant, actor, client_binding, operation_id).
 * Uses a 30-day confirmation window (separate from core IdempotencyClaim's 86400s TTL) and retains
 * minimal expired markers so unknown outcomes never silently permit automatic re-writes.
 */
final class CommandLedger
{
    public const string TABLE = 'sync_command_ledger';

    public const int DEFAULT_WINDOW_SECONDS = 2_592_000; // 30 days

    /** @var list<string> */
    public const array ALLOWED_ACTIONS = [
        'folder.create',
        'file.commit',
        'node.rename',
        'node.move',
        'merge.commit',
    ];

    public function __construct(
        private readonly VaulterDatabase $database,
        private readonly int $windowSeconds = self::DEFAULT_WINDOW_SECONDS,
    ) {}

    /**
     * Submit a command idempotently. Runs $effect inside the same transaction as the ledger receipt.
     *
     * @param array{
     *     installation: string,
     *     tenant: string,
     *     actor: string,
     *     client_binding: string,
     *     operation_id: string,
     *     action: string,
     *     payload_digest: string,
     *     base_remote_revision?: string|null,
     *     upload_handle?: string|null,
     * } $command
     * @param  Closure(): string    $effect Returns the resulting owner revision.
     * @return array<string, mixed>
     */
    public function submit(array $command, Closure $effect): array
    {
        if (!in_array($command['action'], self::ALLOWED_ACTIONS, true)) {
            throw new RuntimeException(sprintf('Unsupported sync action "%s".', $command['action']));
        }

        return $this->database->transaction(function () use ($command, $effect): array {
            $now = Carbon::now();
            // Reserve the full key before executing the owner mutation. A concurrent
            // PostgreSQL insert waits for this transaction to commit or roll back.
            $expiresAt = $now->copy()->addSeconds($this->windowSeconds);

            $claimed = $this->connection()->table(self::TABLE)->insertOrIgnore([
                'installation' => $command['installation'],
                'tenant' => $command['tenant'],
                'actor' => $command['actor'],
                'client_binding' => $command['client_binding'],
                'operation_id' => $command['operation_id'],
                'action' => $command['action'],
                'payload_digest' => $command['payload_digest'],
                'base_remote_revision' => $command['base_remote_revision'] ?? null,
                'upload_handle' => $command['upload_handle'] ?? null,
                'status' => OperationStatus::InProgress->value,
                'owner_revision' => null,
                'error_code' => null,
                'recorded_at' => $now->toIso8601String(),
                'expires_at' => $expiresAt->toIso8601String(),
            ]);

            $key = array_intersect_key($command, array_flip([
                'installation', 'tenant', 'actor', 'client_binding', 'operation_id',
            ]));
            $existing = $claimed === 0 ? $this->findRow($command) : null;
            if ($claimed === 0 && $existing === null) {
                throw new RuntimeException('Sync receipt could not be reserved.');
            }

            if ($existing !== null) {
                $existingStatus = is_string($existing->status ?? null) ? $existing->status : OperationStatus::Unknown->value;
                $existingDigest = is_string($existing->payload_digest ?? null) ? $existing->payload_digest : '';
                $expiresAt = is_string($existing->expires_at ?? null) ? Carbon::parse($existing->expires_at) : null;

                if ($expiresAt !== null && $expiresAt->lessThanOrEqualTo($now)) {
                    return [
                        'operation_id' => $command['operation_id'],
                        'status' => OperationStatus::Unknown->value,
                        'payload_digest' => $existingDigest,
                        'owner_revision' => null,
                        'error_code' => 'sync_window_expired',
                        'recorded_at' => is_string($existing->recorded_at ?? null) ? $existing->recorded_at : $now->toIso8601String(),
                        'expires_at' => $expiresAt->toIso8601String(),
                    ];
                }

                if (!hash_equals($existingDigest, $command['payload_digest'])
                    || $existing->action !== $command['action']
                    || $existing->base_remote_revision !== ($command['base_remote_revision'] ?? null)
                    || $existing->upload_handle !== ($command['upload_handle'] ?? null)) {
                    return [
                        'operation_id' => $command['operation_id'],
                        'status' => OperationStatus::Conflict->value,
                        'payload_digest' => $existingDigest,
                        'owner_revision' => is_string($existing->owner_revision ?? null) ? $existing->owner_revision : null,
                        'error_code' => 'payload_digest_mismatch',
                        'recorded_at' => is_string($existing->recorded_at ?? null) ? $existing->recorded_at : $now->toIso8601String(),
                        'expires_at' => $expiresAt?->toIso8601String(),
                    ];
                }

                if ($existingStatus === OperationStatus::InProgress->value) {
                    return [
                        'operation_id' => $command['operation_id'],
                        'status' => OperationStatus::InProgress->value,
                        'payload_digest' => $existingDigest,
                        'owner_revision' => null,
                        'error_code' => null,
                        'recorded_at' => is_string($existing->recorded_at ?? null) ? $existing->recorded_at : $now->toIso8601String(),
                        'expires_at' => $expiresAt?->toIso8601String(),
                    ];
                }

                return [
                    'operation_id' => $command['operation_id'],
                    'status' => OperationStatus::Duplicate->value,
                    'payload_digest' => $existingDigest,
                    'owner_revision' => is_string($existing->owner_revision ?? null) ? $existing->owner_revision : null,
                    'error_code' => null,
                    'recorded_at' => is_string($existing->recorded_at ?? null) ? $existing->recorded_at : $now->toIso8601String(),
                    'expires_at' => $expiresAt?->toIso8601String(),
                ];
            }

            $ownerRevision = $effect();
            if ($ownerRevision === '' || $this->connection()->table(self::TABLE)->where($key)->update([
                'owner_revision' => $ownerRevision,
                'status' => OperationStatus::Applied->value,
            ]) !== 1) {
                throw new RuntimeException('Sync mutation did not produce a durable receipt.');
            }

            return [
                'operation_id' => $command['operation_id'],
                'status' => OperationStatus::Applied->value,
                'payload_digest' => $command['payload_digest'],
                'owner_revision' => $ownerRevision,
                'error_code' => null,
                'recorded_at' => $now->toIso8601String(),
                'expires_at' => $expiresAt->toIso8601String(),
            ];
        });
    }

    /**
     * Look up an operation receipt within the caller's full scope key.
     *
     * @param array{
     *     installation: string,
     *     tenant: string,
     *     actor: string,
     *     client_binding: string,
     *     operation_id: string,
     * } $scope
     * @return array<string, mixed>|null
     */
    public function status(array $scope): ?array
    {
        $row = $this->findRow($scope);
        if ($row === null) {
            return null;
        }

        $now = Carbon::now();
        $expiresAt = is_string($row->expires_at ?? null) ? Carbon::parse($row->expires_at) : null;
        $status = is_string($row->status ?? null) ? $row->status : OperationStatus::Unknown->value;
        $errorCode = is_string($row->error_code ?? null) ? $row->error_code : null;
        $ownerRevision = is_string($row->owner_revision ?? null) ? $row->owner_revision : null;

        if ($expiresAt !== null && $expiresAt->lessThanOrEqualTo($now)) {
            $status = OperationStatus::Unknown->value;
            $errorCode = 'sync_window_expired';
            $ownerRevision = null;
        }

        return [
            'operation_id' => $scope['operation_id'],
            'status' => $status,
            'payload_digest' => is_string($row->payload_digest ?? null) ? $row->payload_digest : '',
            'owner_revision' => $ownerRevision,
            'error_code' => $errorCode,
            'recorded_at' => is_string($row->recorded_at ?? null) ? $row->recorded_at : $now->toIso8601String(),
            'expires_at' => $expiresAt?->toIso8601String(),
        ];
    }

    /**
     * @param array{
     *     installation: string,
     *     tenant: string,
     *     actor: string,
     *     client_binding: string,
     *     operation_id: string,
     * } $scope
     */
    private function findRow(array $scope): ?stdClass
    {
        $row = $this->connection()->table(self::TABLE)
            ->where('installation', $scope['installation'])
            ->where('tenant', $scope['tenant'])
            ->where('actor', $scope['actor'])
            ->where('client_binding', $scope['client_binding'])
            ->where('operation_id', $scope['operation_id'])
            ->first();

        return $row instanceof stdClass ? $row : null;
    }

    private function connection(): Connection
    {
        return $this->database->connection();
    }
}
