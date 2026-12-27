<?php

declare(strict_types=1);

namespace Vaulter\Sync\Merge;

/**
 * Owner-side three-way file-tree merge evaluator for profile `file-tree@1`.
 *
 * Separates stable resource ID from mutable name, parent, and blob digest.
 * Pure and deterministic: never mutates B, L, or R and never uses device clocks.
 */
final class FileMergeOwner
{
    public const PROFILE = 'file-tree@1';

    /**
     * @param array{id: string, name: string, parent: string, blob: string, deleted: bool} $base
     * @param array{id: string, name: string, parent: string, blob: string, deleted: bool} $local
     * @param array<string, mixed>                                                         $remote
     * @return array{
     *     decision: string,
     *     reason?: string,
     *     candidate?: array{id: string, name: string, parent: string, blob: string, deleted: bool},
     *     conflicts: list<array{code: string}>,
     *     losses: list<string>
     * }
     */
    public function compare(array $base, array $local, array $remote): array
    {
        // 1. Owner-side access, volume, digest, retention, and policy checks.
        if (($remote['access'] ?? true) === false) {
            return $this->blocked('revoked');
        }
        if (($remote['volume'] ?? null) === 'missing') {
            return $this->blocked('unavailable');
        }
        if (($remote['digestVerified'] ?? true) === false) {
            return $this->blocked('invalid_digest');
        }
        if (($remote['held'] ?? false) === true) {
            return $this->blocked('retention');
        }
        if (($remote['newPolicyVerified'] ?? true) === false) {
            return $this->blocked('revalidate');
        }
        if (($remote['targetWritable'] ?? true) === false) {
            return $this->blocked('destination_denied');
        }

        // 2. Identity replacement check (ID separated from path/name/size).
        if ($remote['id'] !== $base['id'] || $local['id'] !== $base['id']) {
            if (($remote['export'] ?? true) === false) {
                return $this->blocked('copy_denied');
            }

            return $this->copy('replaced_identity');
        }

        // 3. Cross-drive move requires separate copy.
        if (($remote['crossDrive'] ?? false) === true) {
            if (($remote['export'] ?? true) === false) {
                return $this->blocked('copy_denied');
            }

            return $this->copy('cross_drive');
        }

        // 4. No-op checks.
        if ($this->coreEquals($local, $base) || $this->coreEquals($local, $remote)) {
            return $this->noop();
        }

        // 5. Tombstone / delete handling.
        $localDeleted = $local['deleted'];
        $remoteDeleted = ($remote['deleted'] ?? false) === true;
        if ($localDeleted && $remoteDeleted) {
            return $this->noop();
        }
        if ($localDeleted !== $remoteDeleted) {
            return $this->conflict('delete_edit');
        }

        // 6. Destination name collision check.
        if (($remote['targetOccupied'] ?? false) === true) {
            return $this->conflict('name_occupied');
        }

        // 7. Independent field deltas relative to base.
        $localNameChanged = $local['name'] !== $base['name'];
        $remoteNameChanged = $remote['name'] !== $base['name'];
        $localParentChanged = $local['parent'] !== $base['parent'];
        $remoteParentChanged = $remote['parent'] !== $base['parent'];
        $localBlobChanged = $local['blob'] !== $base['blob'];
        $remoteBlobChanged = $remote['blob'] !== $base['blob'];

        if ($localBlobChanged && $remoteBlobChanged && $local['blob'] !== $remote['blob']) {
            if (($remote['export'] ?? true) === false) {
                return $this->blocked('copy_denied');
            }

            return $this->copy('binary_diverged');
        }

        if ($localNameChanged && $remoteNameChanged && $local['name'] !== $remote['name']) {
            return $this->conflict('rename_rename');
        }

        if ($localParentChanged && $remoteParentChanged && $local['parent'] !== $remote['parent']) {
            return $this->conflict('move_move');
        }

        // 8. Build merged candidate from independent changes.
        return [
            'decision' => 'merge',
            'candidate' => [
                'id' => $base['id'],
                'name' => $localNameChanged ? $local['name'] : self::stringField($remote, 'name'),
                'parent' => $localParentChanged ? $local['parent'] : self::stringField($remote, 'parent'),
                'blob' => $localBlobChanged ? $local['blob'] : self::stringField($remote, 'blob'),
                'deleted' => false,
            ],
            'conflicts' => [],
            'losses' => [],
        ];
    }

    /** @param array<string, mixed> $record */
    private static function stringField(array $record, string $key): string
    {
        $value = $record[$key] ?? null;

        return is_string($value) ? $value : '';
    }

    /**
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     */
    private function coreEquals(array $a, array $b): bool
    {
        return $a['id'] === $b['id']
            && $a['name'] === $b['name']
            && $a['parent'] === $b['parent']
            && $a['blob'] === $b['blob']
            && (bool) $a['deleted'] === (bool) $b['deleted'];
    }

    /**
     * @return array{decision: string, conflicts: list<array{code: string}>, losses: list<string>}
     */
    private function noop(): array
    {
        return [
            'decision' => 'noop',
            'conflicts' => [],
            'losses' => [],
        ];
    }

    /**
     * @return array{decision: string, reason: string, conflicts: list<array{code: string}>, losses: list<string>}
     */
    private function copy(string $reason): array
    {
        return [
            'decision' => 'copy',
            'reason' => $reason,
            'conflicts' => [],
            'losses' => [],
        ];
    }

    /**
     * @return array{decision: string, reason: string, conflicts: list<array{code: string}>, losses: list<string>}
     */
    private function conflict(string $code): array
    {
        return [
            'decision' => 'conflict',
            'reason' => $code,
            'conflicts' => [['code' => $code]],
            'losses' => [],
        ];
    }

    /**
     * @return array{decision: string, reason: string, conflicts: list<array{code: string}>, losses: list<string>}
     */
    private function blocked(string $reason): array
    {
        return [
            'decision' => 'blocked',
            'reason' => $reason,
            'conflicts' => [],
            'losses' => [],
        ];
    }
}
