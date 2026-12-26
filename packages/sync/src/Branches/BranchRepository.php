<?php

declare(strict_types=1);

namespace Vaulter\Sync\Branches;

use Illuminate\Database\Query\Builder;
use InvalidArgumentException;
use RuntimeException;
use Vaulter\Database\VaulterDatabase;

/**
 * Persistence for offline sync branches holding a pinned base revision B.
 *
 * State transitions enforce atomic issuance:
 *   issuing -> pinned -> active
 *   issuing -> aborted (on failure before local commit)
 *   active  -> expired | released
 *   pinned  -> aborted | expired
 *
 * Edits are forbidden until the branch reaches `active` (after content + metadata
 * are atomically confirmed on the device).
 */
final readonly class BranchRepository
{
    public const string TABLE = 'sync_branches';

    public const string STATE_ISSUING = 'issuing';

    public const string STATE_PINNED = 'pinned';

    public const string STATE_ACTIVE = 'active';

    public const string STATE_EXPIRED = 'expired';

    public const string STATE_RELEASED = 'released';

    public const string STATE_ABORTED = 'aborted';

    /** @var list<string> */
    private const array HOLDING_STATES = [
        self::STATE_ISSUING,
        self::STATE_PINNED,
        self::STATE_ACTIVE,
    ];

    public function __construct(
        private VaulterDatabase $database,
    ) {}

    /**
     * Begin issuing a branch in `issuing` state. Editing is disallowed until `activate()`.
     *
     * @param  array{
     *     branch_id: string,
     *     tenant: string,
     *     actor: string,
     *     client_binding: string,
     *     document_id: string,
     *     external_name?: ?string,
     *     base_revision_id: string,
     *     base_digest: string,
     *     backup_epoch?: ?string,
     *     created_at: string,
     *     expires_at: string,
     * }  $data
     */
    public function createIssuing(array $data): void
    {
        if (!str_starts_with($data['base_digest'], 'sha256:')) {
            throw new InvalidArgumentException('base_digest must use sha256:<hex> format.');
        }

        $this->query()->insert([
            'branch_id' => $data['branch_id'],
            'tenant' => $data['tenant'],
            'actor' => $data['actor'],
            'client_binding' => $data['client_binding'],
            'document_id' => $data['document_id'],
            'external_name' => $data['external_name'] ?? null,
            'base_revision_id' => $data['base_revision_id'],
            'base_digest' => $data['base_digest'],
            'local_revision_id' => null,
            'local_operation_id' => null,
            'remote_revision_id' => null,
            'state' => self::STATE_ISSUING,
            'backup_epoch' => $data['backup_epoch'] ?? null,
            'pin_reference_key' => null,
            'created_at' => $data['created_at'],
            'expires_at' => $data['expires_at'],
            'committed_at' => null,
        ]);
    }

    /**
     * Record that base revision B has been pinned with verified digest.
     */
    public function markPinned(string $branchId, string $pinReferenceKey, string $verifiedDigest): void
    {
        $row = $this->find($branchId);
        if ($row === null) {
            throw new RuntimeException("Branch not found: {$branchId}");
        }
        $state = self::stringField($row, 'state');
        if ($state !== self::STATE_ISSUING) {
            throw new RuntimeException("Cannot pin branch {$branchId} from state {$state}");
        }
        $baseDigest = self::stringField($row, 'base_digest');
        if (!hash_equals($baseDigest, $verifiedDigest)) {
            throw new RuntimeException("Base digest mismatch for branch {$branchId}");
        }

        $this->query()
            ->where('branch_id', $branchId)
            ->update([
                'state' => self::STATE_PINNED,
                'pin_reference_key' => $pinReferenceKey,
            ]);
    }

    /**
     * Atomically confirm the device copy and unlock editing for this branch.
     */
    public function activate(string $branchId, string $committedAt): void
    {
        $row = $this->find($branchId);
        if ($row === null) {
            throw new RuntimeException("Branch not found: {$branchId}");
        }
        $state = self::stringField($row, 'state');
        if ($state !== self::STATE_PINNED) {
            throw new RuntimeException("Cannot activate branch {$branchId} from state {$state}");
        }

        $this->query()
            ->where('branch_id', $branchId)
            ->update([
                'state' => self::STATE_ACTIVE,
                'committed_at' => $committedAt,
            ]);
    }

    /**
     * Abort an incomplete issuance so no partial copy is ever exposed as active.
     */
    public function abort(string $branchId): void
    {
        $row = $this->find($branchId);
        if ($row === null) {
            return;
        }
        $state = self::stringField($row, 'state');
        if (!in_array($state, [self::STATE_ISSUING, self::STATE_PINNED], true)) {
            throw new RuntimeException("Cannot abort branch {$branchId} from state {$state}");
        }

        $this->query()
            ->where('branch_id', $branchId)
            ->update([
                'state' => self::STATE_ABORTED,
            ]);
    }

    /**
     * Renew retention only for the specified branch without touching sibling branches.
     */
    public function renewExpiry(string $branchId, string $newExpiresAt): void
    {
        $this->query()
            ->where('branch_id', $branchId)
            ->whereIn('state', self::HOLDING_STATES)
            ->update(['expires_at' => $newExpiresAt]);
    }

    /**
     * Mark expired holding branches as `expired`.
     */
    public function expireBefore(string $nowIso): int
    {
        return $this->query()
            ->whereIn('state', self::HOLDING_STATES)
            ->where('expires_at', '<=', $nowIso)
            ->update(['state' => self::STATE_EXPIRED]);
    }

    public function release(string $branchId): void
    {
        $this->query()
            ->where('branch_id', $branchId)
            ->update(['state' => self::STATE_RELEASED]);
    }

    /** @return array<string, mixed>|null */
    public function find(string $branchId): ?array
    {
        $row = $this->query()->where('branch_id', $branchId)->first();
        if ($row === null) {
            return null;
        }

        $result = [];
        foreach (get_object_vars($row) as $key => $value) {
            if (is_string($key)) {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    /**
     * Return unique base_revision_ids held by active/issuing/pinned branches for a document.
     *
     * @return list<string>
     */
    public function protectedBaseRevisions(string $documentId): array
    {
        $rows = $this->query()
            ->where('document_id', $documentId)
            ->whereIn('state', self::HOLDING_STATES)
            ->distinct()
            ->pluck('base_revision_id')
            ->all();

        $result = [];
        foreach ($rows as $revisionId) {
            if (is_string($revisionId) && $revisionId !== '') {
                $result[] = $revisionId;
            }
        }

        return $result;
    }

    /**
     * Check whether a branch is editable (only when fully activated).
     */
    public function isEditable(string $branchId): bool
    {
        $row = $this->find($branchId);

        return $row !== null && $row['state'] === self::STATE_ACTIVE;
    }

    private function query(): Builder
    {
        return $this->database->connection()->table(self::TABLE);
    }

    /** @param array<string, mixed> $row */
    private static function stringField(array $row, string $field): string
    {
        $value = $row[$field] ?? null;

        return is_string($value) ? $value : '';
    }
}
