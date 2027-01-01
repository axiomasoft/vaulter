<?php

declare(strict_types=1);

namespace Vaulter\Drive\Actions\Drives;

use Packman\Attributes\Internal;
use Vaulter\Configuration\DatabaseOptions;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Drive\Support\NodeName;

#[Internal]
final readonly class RecomputeNameKeysAction
{
    public function __construct(private VaulterDatabase $database, private DatabaseOptions $tables) {}

    /** @return array{changed: int, collisions: list<array{parent: int|string, first: int|string, second: int|string}>} */
    public function execute(int|string $driveId, bool $dryRun): array
    {
        return $this->database->transaction(function () use ($driveId, $dryRun): array {
            $this->database->lockAggregate('drives', $driveId);
            $nodes = $this->database->connection()->table($this->tables->table('nodes'))->where('drive_id', $driveId);
            $rows = (clone $nodes)->select(['id', 'parent_id', 'name', 'name_key', 'trashed_at'])
                ->orderBy('parent_id')->orderBy('id')->cursor();

            // Compare proposed keys even when both siblings have stale stored keys.
            $parent = null;
            $seen = $changes = $collisions = [];
            /** @var \stdClass&object{id: int|string, parent_id: int|string|null, name: string, name_key: string, trashed_at: mixed} $row */
            foreach ($rows as $row) {
                $key = NodeName::key($row->name);
                if ($key !== $row->name_key) {
                    $changes[$row->id] = $key;
                }
                if ($row->trashed_at !== null || $row->parent_id === null) {
                    continue;
                }
                if ($parent !== $row->parent_id) {
                    $parent = $row->parent_id;
                    $seen = [];
                }
                if (isset($seen[$key])) {
                    $collisions[] = ['parent' => $parent, 'first' => $seen[$key], 'second' => $row->id];
                } else {
                    $seen[$key] = $row->id;
                }
            }

            if (!$dryRun && $collisions === []) {
                foreach ($changes as $id => $key) {
                    (clone $nodes)->where('id', $id)->update(['name_key' => $key]);
                }
            }

            return ['changed' => count($changes), 'collisions' => $collisions];
        });
    }
}
