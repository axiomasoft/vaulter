<?php

declare(strict_types=1);

namespace Vaulter\Drive\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Override;
use Packman\Attributes\Internal;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Vaulter\Configuration\DatabaseOptions;
use Vaulter\Custody\NodeDeletionGuard;
use Vaulter\Drive\Configuration\DriveOptions;
use Vaulter\Drive\Database\Factories\FileRevisionFactory;
use Vaulter\Drive\Models\Concerns\StampsDriveTenant;
use Vaulter\Drive\Models\Content\ScanEvidenceRecord;
use Vaulter\Drive\Models\Content\ScanObligation;
use Vaulter\Drive\Models\Content\ScanUtcDateTime;
use Vaulter\Media\Configuration\MediaOptions;
use Vaulter\Media\Models\Cas\Blob;
use Vaulter\Models\Concerns\GuardsWrites;
use Vaulter\Models\Concerns\HasVaulterKeys;
use Vaulter\Models\Concerns\ResolvesVaulterConnection;

/**
 * An immutable file version: a monotonic number per file
 * pointing at a content-addressed blob (or a chunk manifest). The version ↔ blob
 * edges in v_file_revision_blobs carry the media pins. Swappable via
 * configuration key vaulter-drive.models.file_revision.
 *
 * @property int                  $scan_admission_sequence
 * @property CarbonImmutable|null $quarantined_at
 * @property int|string           $id
 * @property int|string|null      $tenant_id
 * @property int|string           $file_id
 * @property int                  $number
 * @property int|string|null      $blob_id
 * @property int|string|null      $manifest_blob_id
 * @property string               $sha256
 * @property int                  $size_bytes
 * @property string|null          $mime_type
 * @property string|null          $declared_mime_type
 * @property string               $scan_status
 * @property string               $original_name
 * @property string               $status
 * @property bool                 $keep_forever
 * @property int|string|null      $restored_from_revision_id
 * @property int|string|null      $created_by
 * @property Carbon|null          $created_at
 * @property Carbon|null          $committed_at
 * @property Carbon|null          $superseded_at
 * @property Carbon|null          $client_modified_at
 */
#[Internal]
class FileRevision extends Model
{
    use GuardsWrites;

    /** @use HasFactory<FileRevisionFactory> */
    use HasFactory;

    use HasVaulterKeys;
    use ResolvesVaulterConnection;
    use StampsDriveTenant;

    public const UPDATED_AT = null;

    /**
     * @param  Builder<$this> $query
     * @return Builder<$this>
     */
    public function scopeAfterScanPosition(Builder $query, int $sequence, int|string|null $revisionId): Builder
    {
        if ($revisionId === null) {
            return $query->where('scan_admission_sequence', '>=', $sequence);
        }

        // PostgreSQL can seek the full tuple even if thousands of legacy revisions share sequence zero.
        // MySQL's range optimizer seeks both key parts with an expanded predicate.
        if (in_array($this->getConnection()->getDriverName(), ['pgsql', 'sqlite'], true)) {
            return $query->whereRowValues(['scan_admission_sequence', 'id'], '>', [$sequence, $revisionId]);
        }

        return $query->where(static fn (Builder $next): Builder => $next->where('scan_admission_sequence', '>', $sequence)
            ->orWhere(static fn (Builder $tie): Builder => $tie->where('scan_admission_sequence', $sequence)->where('id', '>', $revisionId)));
    }

    /**
     * Closed allow-list: id/tenant_id/file_id/number/blob_id/
     * manifest_blob_id/sha256/size_bytes/status/created_by/committed_at
     * are content-addressed or lifecycle columns — every write path that sets
     * them already uses forceFill()/create() with a server-built literal array
     * (FileRevisionStoreRepository).
     *
     * @var list<string>
     */
    protected $fillable = [
        'mime_type',
        'original_name',
        'keep_forever',
    ];

    protected static function newFactory(): FileRevisionFactory
    {
        return FileRevisionFactory::new();
    }

    #[Override]
    public function getTable(): string
    {
        return app(DatabaseOptions::class)->table('file_revisions');
    }

    /**
     * @return BelongsTo<File, $this>
     */
    public function file(): BelongsTo
    {
        return $this->belongsTo(app(DriveOptions::class)->model('file'), 'file_id');
    }

    /**
     * The single-blob payload (when not chunked).
     *
     * @return BelongsTo<Blob, $this>
     */
    public function blob(): BelongsTo
    {
        return $this->belongsTo(app(MediaOptions::class)->blobModel, 'blob_id');
    }

    /**
     * Every blob this version references through the edge table (each edge pinned).
     *
     * @return BelongsToMany<Blob, $this, FileRevisionBlob>
     */
    public function blobs(): BelongsToMany
    {
        return $this->belongsToMany(
            related: app(MediaOptions::class)->blobModel,
            table: app(DatabaseOptions::class)->table('file_revision_blobs'),
            foreignPivotKey: 'file_revision_id',
            relatedPivotKey: 'blob_id',
        )
            ->using(app(DriveOptions::class)->model('file_revision_blob'))
            ->withPivot(['role', 'ordinal', 'offset_bytes', 'length_bytes']);
    }

    /** @return HasMany<ScanEvidenceRecord, $this> */
    public function scanEvidence(): HasMany
    {
        return $this->hasMany(app(DriveOptions::class)->model('scan_evidence'), 'revision_id');
    }

    /** @return HasMany<ScanObligation, $this> */
    public function scanObligations(): HasMany
    {
        return $this->hasMany(app(DriveOptions::class)->model('scan_obligation'), 'revision_id');
    }

    /**
     * Scope a Claim-Check lookup strictly to the calling tenant (and optionally drive),
     * preventing cross-tenant dereferencing of a guessed or leaked `revisionId`.
     *
     * @param  Builder<$this> $query
     * @return Builder<$this>
     */
    public function scopeForClaimCheck(
        Builder $query,
        int|string $revisionId,
        int|string $tenantId,
        int|string|null $driveId = null,
    ): Builder {
        $scoped = $query->whereKey($revisionId)->where('tenant_id', $tenantId);
        if ($driveId !== null) {
            $scoped->whereHas('file.node', static function (Builder $nodeQuery) use ($driveId): void {
                $nodeQuery->where('drive_id', $driveId);
            });
        }

        return $scoped;
    }

    /**
     * Assert that the calling tenant/drive holds an active grant to dereference this
     * Claim-Check `FileRevision` (blocks cross-tenant and post-handover/revoked reads).
     *
     * @throws HttpException with HTTP 403 Forbidden on tenant, drive, or grant mismatch.
     */
    public function assertClaimCheckAccess(
        int|string $callerTenantId,
        int|string|null $callerDriveId = null,
        bool $hasActiveGrant = true,
    ): void {
        if (! $hasActiveGrant) {
            throw new HttpException(
                statusCode: 403,
                message: 'ERR_CLAIM_CHECK_GRANT_REVOKED: caller does not hold an active grant for this revision.',
                code: 403,
            );
        }

        $ownerTenant = $this->tenant_id;
        if ($ownerTenant === null || (string) $ownerTenant !== (string) $callerTenantId) {
            throw new HttpException(
                statusCode: 403,
                message: 'ERR_CLAIM_CHECK_TENANT_MISMATCH: revision does not belong to the calling tenant.',
                code: 403,
            );
        }

        if ($callerDriveId !== null) {
            $ownerDriveId = $this->resolveOwnerDriveId();
            if ($ownerDriveId === null || (string) $ownerDriveId !== (string) $callerDriveId) {
                throw new HttpException(
                    statusCode: 403,
                    message: 'ERR_CLAIM_CHECK_DRIVE_MISMATCH: revision does not belong to the calling drive.',
                    code: 403,
                );
            }
        }
    }

    /**
     * Resolve and authorize a Claim-Check revision reference for a caller tenant/drive.
     */
    public static function resolveClaimCheck(
        self $revision,
        int|string $callerTenantId,
        int|string|null $callerDriveId = null,
        bool $hasActiveGrant = true,
    ): self {
        $revision->assertClaimCheckAccess($callerTenantId, $callerDriveId, $hasActiveGrant);

        return $revision;
    }

    /**
     * Resolve custody retention metadata from the owning node when available.
     *
     * @return array{
     *     retention_profile?: ?string,
     *     retention_until?: ?string,
     *     litigation_hold?: bool,
     *     open_ended_until_event?: bool,
     *     event_released_at?: ?string,
     *     anchor_at?: ?string
     * }
     */
    public function custodyState(): array
    {
        $file = $this->relationLoaded('file') ? $this->getRelation('file') : null;
        if ($file instanceof File) {
            $node = $file->relationLoaded('node') ? $file->getRelation('node') : null;
            if ($node instanceof Node) {
                return NodeDeletionGuard::extractFromProperties($node->properties);
            }
            if ($file->exists) {
                /** @var Node|null $loadedNode */
                $loadedNode = $file->node()->first();

                return NodeDeletionGuard::extractFromProperties($loadedNode?->properties);
            }
        }

        if ($this->exists) {
            /** @var File|null $loadedFile */
            $loadedFile = $this->file()->with('node')->first();
            $loadedNode = $loadedFile?->node;

            return NodeDeletionGuard::extractFromProperties($loadedNode instanceof Node ? $loadedNode->properties : null);
        }

        return [];
    }

    private function resolveOwnerDriveId(): int|string|null
    {
        if (array_key_exists('drive_id', $this->attributes) && $this->attributes['drive_id'] !== null) {
            $raw = $this->attributes['drive_id'];

            return is_int($raw) || is_string($raw) ? $raw : null;
        }

        $file = $this->relationLoaded('file') ? $this->getRelation('file') : null;
        if ($file instanceof File) {
            $node = $file->relationLoaded('node') ? $file->getRelation('node') : null;
            if ($node instanceof Node) {
                return $node->drive_id;
            }
            if ($file->exists) {
                /** @var Node|null $loadedNode */
                $loadedNode = $file->node()->first();

                return $loadedNode?->drive_id;
            }
        }

        if ($this->exists) {
            /** @var File|null $loadedFile */
            $loadedFile = $this->file()->with('node')->first();

            return $loadedFile?->node?->drive_id;
        }

        return null;
    }

    /**
     * @return array<string, string>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'scan_admission_sequence' => PHP_INT_SIZE === 8 ? 'integer' : 'string',
            'quarantined_at' => ScanUtcDateTime::class,
            'number' => 'integer',
            'size_bytes' => 'integer',
            'keep_forever' => 'boolean',
            'client_modified_at' => 'datetime',
            'committed_at' => 'datetime',
            'superseded_at' => 'datetime',
        ];
    }
}
