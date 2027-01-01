<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Drive\Quota\QuotaCalculator;
use Vaulter\Schema\VaulterMigration;
use Vaulter\Support\Identity;

return new class extends VaulterMigration
{
    public $withinTransaction = false;

    public function up(): void
    {
        $container = Container::getInstance();
        $database = $container->make(VaulterDatabase::class);
        $quota = $container->make(QuotaCalculator::class);
        $connection = $database->connection();
        $drives = $connection->table($this->table('drives'));
        $nodes = $connection->table($this->table('nodes'));
        $affected = $connection->table($this->table('documents').' as d')
            ->join($this->table('nodes').' as n', 'n.id', '=', 'd.node_id')
            ->select('n.drive_id')->distinct();

        foreach ((clone $drives)->whereIn('id', $affected)->select('id')->lazyById(100) as $drive) {
            $database->transaction(function () use ($database, $connection, $drives, $nodes, $drive, $quota): void {
                $driveId = Identity::stringify($drive->id);
                $database->lockAggregate('drives', $driveId);
                $row = (clone $drives)->where('id', $driveId);
                (clone $row)->lockForUpdate()->first(['id']);

                $documents = $connection->table($this->table('nodes').' as n')
                    ->join($this->table('documents').' as d', 'd.node_id', '=', 'n.id')
                    ->leftJoin($this->table('document_payloads').' as p', 'p.document_id', '=', 'd.id')
                    ->where('n.drive_id', $driveId)->select('n.id', 'n.size_bytes', 'p.content_size');
                foreach ($documents->lazyById(500, 'n.id', 'id') as $document) {
                    $size = is_numeric($document->content_size) ? (int) $document->content_size : 0;
                    if (!is_numeric($document->size_bytes) || (int) $document->size_bytes !== $size) {
                        (clone $nodes)->where('id', $document->id)->update(['size_bytes' => $size]);
                    }
                }

                // Recount even when existing content already exceeds the configured limit.
                $row->update(['used_bytes' => $quota->usedBytes($driveId)]);
            });
        }
    }

    public function down(): void
    {
        // Previous stale node sizes cannot be reconstructed.
    }
};
