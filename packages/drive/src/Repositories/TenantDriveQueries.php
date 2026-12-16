<?php

declare(strict_types=1);

namespace Vaulter\Drive\Repositories;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Query\JoinClause;
use Packman\Attributes\Internal;
use Vaulter\Configuration\DatabaseOptions;
use Vaulter\Drive\Enums\Uploads\UploadStatus;
use Vaulter\Media\Enums\Cas\BlobStatus;

/**
 * Read builders for a host's authorized tenant transaction. The caller supplies
 * access predicates before pagination. No model connection switch or extra I/O.
 */
#[Internal]
final readonly class TenantDriveQueries
{
    public function __construct(
        private Connection $connection,
        private int|string $tenant,
        private DatabaseOptions $tables,
        private ?string $schema = null,
    ) {}

    /** Live node candidates, aliased n. */
    public function liveNodes(int|string $drive): Builder
    {
        return $this->rows('nodes', 'n')
            ->where('n.drive_id', $drive)
            ->whereNull('n.trashed_at');
    }

    /** Active grants (g). The host supplies subjects, role versions and inheritance. */
    public function grants(): Builder
    {
        return $this->rows('node_grants', 'g')->where(fn (Builder $q) => $q
            ->whereNull('g.expires_at')->orWhere('g.expires_at', '>', $this->now()));
    }

    /** Include historical and trashed revisions for retention accounting. */
    public function revisions(): Builder
    {
        return $this->rows('file_revisions', 'r')
            ->join($this->table('files').' as f', static fn (JoinClause $join) => $join
                ->on('f.tenant_id', 'r.tenant_id')->on('f.id', 'r.file_id'))
            ->join($this->table('nodes').' as n', static fn (JoinClause $join) => $join
                ->on('n.tenant_id', 'f.tenant_id')->on('n.id', 'f.node_id'))
            ->select(['r.id', 'r.blob_id', 'r.manifest_blob_id', 'n.id as node_id', 'n.drive_id']);
    }

    /** Physical bytes are counted once per blob, including pending writes. */
    public function storedBlobs(): Builder
    {
        return $this->rows('blobs', 'b')
            ->whereIn('b.status', [BlobStatus::Pending->value, BlobStatus::Committed->value]);
    }

    public function reservedUploads(): Builder
    {
        return $this->rows('upload_sessions', 'u')->whereIn('u.status', [
            UploadStatus::Initiated->value,
            UploadStatus::Uploading->value,
            UploadStatus::Assembled->value,
        ])->where('u.expires_at', '>', $this->now());
    }

    private function rows(string $name, string $alias): Builder
    {
        return $this->connection->table($this->table($name).' as '.$alias)
            ->useWritePdo()->where($alias.'.tenant_id', $this->tenant);
    }

    private function table(string $name): string
    {
        return ($this->schema === null ? '' : $this->schema.'.').$this->tables->table($name);
    }

    /** @return Expression<string> */
    private function now(): Expression
    {
        return new Expression($this->connection->getDriverName() === 'pgsql' ? 'statement_timestamp()' : 'CURRENT_TIMESTAMP');
    }
}
