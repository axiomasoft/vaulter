<?php

declare(strict_types=1);

namespace Vaulter\Drive\Quota;

use Illuminate\Database\Query\Builder;
use Packman\Attributes\Internal;
use Vaulter\Configuration\DatabaseOptions;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Support\Identity;

/**
 * Charge every retained file revision, working document payload and retained
 * document checkpoint, including trash. Count logical bytes without deduplication.
 * v_drives.used_bytes caches this sum inside the same transaction as each change.
 *
 * Reads the tables directly (no Eloquent scopes), so it works inside migrations and
 * for system maintenance alike.
 *
 * The public quota view is DriveHandle::quota().
 */
#[Internal]
final readonly class QuotaCalculator
{
    public function __construct(
        private VaulterDatabase $database,
        private DatabaseOptions $tables,
    ) {}

    public function usedBytes(int|string $driveId): int
    {
        return $this->usedBytesByDrive([$driveId])[Identity::stringify($driveId)] ?? 0;
    }

    /** The part of usedBytes() held by nodes in the trash. */
    public function trashedBytes(int|string $driveId): int
    {
        return array_sum($this->totals([$driveId], trashedOnly: true));
    }

    /** SUM() comes back as an int, a numeric string (PostgreSQL bigint sums) or null. */
    private static function bytes(mixed $sum): int
    {
        return is_numeric($sum) ? (int) $sum : 0;
    }

    /**
     * @param  list<int|string>   $driveIds
     * @return array<string, int> drive id (as a string) => used bytes; drives without revisions are absent
     */
    public function usedBytesByDrive(array $driveIds): array
    {
        return $this->totals($driveIds);
    }

    /** @param list<int|string> $nodeIds */
    public function documentBytes(array $nodeIds): int
    {
        $bytes = 0;
        foreach ($this->documentPayloads() as $query) {
            $bytes += self::bytes($query->whereIn('n.id', $nodeIds)->sum('p.content_size'));
        }

        return $bytes;
    }

    /**
     * @param  list<int|string>   $driveIds
     * @return array<string, int>
     */
    private function totals(array $driveIds, bool $trashedOnly = false): array
    {
        if ($driveIds === []) {
            return [];
        }

        $files = $this->database->connection()->table($this->tables->table('file_revisions').' as r')
            ->join($this->tables->table('files').' as f', 'f.id', '=', 'r.file_id')
            ->join($this->tables->table('nodes').' as n', 'n.id', '=', 'f.node_id');

        $used = [];
        foreach ([$files, ...$this->documentPayloads()] as $query) {
            if ($trashedOnly) {
                $query->whereNotNull('n.trashed_at');
            }
            $column = $query === $files ? 'r.size_bytes' : 'p.content_size';
            $rows = $query->whereIn('n.drive_id', $driveIds)->groupBy('n.drive_id')
                ->selectRaw("n.drive_id as drive_id, sum({$column}) as used")->get();
            foreach ($rows as $row) {
                $id = Identity::stringify($row->drive_id);
                $used[$id] = ($used[$id] ?? 0) + self::bytes($row->used);
            }
        }

        return $used;
    }

    /** @return list<Builder> */
    private function documentPayloads(): array
    {
        $connection = $this->database->connection();
        // Documents is optional. Its tables can outlive the package itself.
        if (!$connection->getSchemaBuilder()->hasTable($this->tables->table('document_revision_payloads'))) {
            return [];
        }

        // Separate sums avoid multiplying the working payload by the history length.
        $documents = $connection->table($this->tables->table('documents').' as d')
            ->join($this->tables->table('nodes').' as n', 'n.id', '=', 'd.node_id');

        return [
            (clone $documents)->join($this->tables->table('document_payloads').' as p', 'p.document_id', '=', 'd.id'),
            $documents->join($this->tables->table('document_revisions').' as r', 'r.document_id', '=', 'd.id')
                ->join($this->tables->table('document_revision_payloads').' as p', 'p.revision_id', '=', 'r.id'),
        ];
    }
}
