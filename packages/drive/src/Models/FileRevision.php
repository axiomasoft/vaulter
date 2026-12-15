<?php

declare(strict_types=1);

namespace Vaulter\Drive\Models;

use Carbon\CarbonImmutable;
use Closure;
use DateTimeImmutable;
use Illuminate\Contracts\Auth\Access\Authorizable;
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
use Vaulter\Configuration\TenancyOptions;
use Vaulter\Custody\NodeDeletionGuard;
use Vaulter\Drive\Access\AccessResolver;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Access\ValueObjects\GrantSet;
use Vaulter\Drive\Access\ValueObjects\Subject;
use Vaulter\Drive\Configuration\DriveOptions;
use Vaulter\Drive\Database\Factories\FileRevisionFactory;
use Vaulter\Drive\Enums\Access\Ability;
use Vaulter\Drive\Enums\Access\GrantScope;
use Vaulter\Drive\Models\Access\NodeGrant;
use Vaulter\Drive\Models\Concerns\StampsDriveTenant;
use Vaulter\Drive\Models\Content\ScanEvidenceRecord;
use Vaulter\Drive\Models\Content\ScanObligation;
use Vaulter\Drive\Models\Content\ScanUtcDateTime;
use Vaulter\Media\Configuration\MediaOptions;
use Vaulter\Media\Models\Cas\Blob;
use Vaulter\Models\Concerns\GuardsWrites;
use Vaulter\Models\Concerns\HasVaulterKeys;
use Vaulter\Models\Concerns\ResolvesVaulterConnection;
use Vaulter\Support\Identity;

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
        return self::databaseOptions()->table('file_revisions');
    }

    /**
     * @return BelongsTo<File, $this>
     */
    public function file(): BelongsTo
    {
        return $this->belongsTo(self::driveOptions()->model('file'), 'file_id');
    }

    /**
     * The single-blob payload (when not chunked).
     *
     * @return BelongsTo<Blob, $this>
     */
    public function blob(): BelongsTo
    {
        return $this->belongsTo(self::mediaOptions()->blobModel, 'blob_id');
    }

    /**
     * Every blob this version references through the edge table (each edge pinned).
     *
     * @return BelongsToMany<Blob, $this, FileRevisionBlob>
     */
    public function blobs(): BelongsToMany
    {
        return $this->belongsToMany(
            related: self::mediaOptions()->blobModel,
            table: self::databaseOptions()->table('file_revision_blobs'),
            foreignPivotKey: 'file_revision_id',
            relatedPivotKey: 'blob_id',
        )
            ->using(self::driveOptions()->model('file_revision_blob'))
            ->withPivot(['role', 'ordinal', 'offset_bytes', 'length_bytes']);
    }

    /** @return HasMany<ScanEvidenceRecord, $this> */
    public function scanEvidence(): HasMany
    {
        return $this->hasMany(self::driveOptions()->model('scan_evidence'), 'revision_id');
    }

    /** @return HasMany<ScanObligation, $this> */
    public function scanObligations(): HasMany
    {
        return $this->hasMany(self::driveOptions()->model('scan_obligation'), 'revision_id');
    }

    /**
     * Scope a Claim-Check lookup strictly to the calling tenant and drive,
     * preventing cross-tenant or cross-drive dereferencing of a guessed or leaked `revisionId`.
     *
     * @param  Builder<$this> $query
     * @return Builder<$this>
     */
    public function scopeForClaimCheck(
        Builder $query,
        int|string $revisionId,
        int|string $tenantId,
        int|string $driveId,
    ): Builder {
        if ((is_string($tenantId) && trim($tenantId) === '') || (is_string($driveId) && trim($driveId) === '')) {
            return $query->whereRaw('1 = 0');
        }

        return $query
            ->whereKey($revisionId)
            ->where('tenant_id', $tenantId)
            ->whereHas('file.node', static function (Builder $nodeQuery) use ($driveId): void {
                $nodeQuery->where('drive_id', $driveId);
            });
    }

    /**
     * Assert that the calling tenant and drive hold a live, unrevoked grant to dereference this
     * Claim-Check `FileRevision` (blocks cross-tenant, cross-drive, and post-handover/revoked reads).
     *
     * Fails CLOSED when no active grant context (`Authorizable`, `Subject`, or explicit verifier
     * `Closure`) proves live access.
     *
     * @param Authorizable|Subject|(Closure(self, ?Node): bool)|null $grantContext
     *
     * @throws HttpException with HTTP 403 Forbidden on tenant, drive, or grant mismatch.
     */
    public function assertClaimCheckAccess(
        int|string $callerTenantId,
        int|string $callerDriveId,
        Authorizable|Subject|Closure|null $grantContext = null,
        ?AccessResolver $accessResolver = null,
        ?DateTimeImmutable $nowUtc = null,
    ): void {
        if (is_string($callerTenantId) && trim($callerTenantId) === '') {
            throw new HttpException(
                statusCode: 403,
                message: 'ERR_CLAIM_CHECK_TENANT_MISMATCH: calling tenant identifier is required.',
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

        if (is_string($callerDriveId) && trim($callerDriveId) === '') {
            throw new HttpException(
                statusCode: 403,
                message: 'ERR_CLAIM_CHECK_DRIVE_MISMATCH: calling drive identifier is required.',
                code: 403,
            );
        }

        $ownerDriveId = $this->resolveOwnerDriveId();
        if ($ownerDriveId === null || (string) $ownerDriveId !== (string) $callerDriveId) {
            throw new HttpException(
                statusCode: 403,
                message: 'ERR_CLAIM_CHECK_DRIVE_MISMATCH: revision does not belong to the calling drive.',
                code: 403,
            );
        }

        if ($grantContext === null) {
            throw new HttpException(
                statusCode: 403,
                message: 'ERR_CLAIM_CHECK_GRANT_REVOKED: active grant verification context is required.',
                code: 403,
            );
        }

        $ownerNode = $this->resolveOwnerNode();
        $granted = match (true) {
            $grantContext instanceof Closure => $grantContext($this, $ownerNode) === true,
            $grantContext instanceof Authorizable => $ownerNode instanceof Node
                && $ownerNode->exists
                && self::hasActiveAuthorizableGrant($ownerNode, $grantContext, $accessResolver, $nowUtc),
            $grantContext instanceof Subject => $ownerNode instanceof Node
                && $ownerNode->exists
                && self::hasActiveSubjectGrant($ownerNode, $grantContext, $nowUtc),
        };

        if (!$granted) {
            throw new HttpException(
                statusCode: 403,
                message: 'ERR_CLAIM_CHECK_GRANT_REVOKED: caller does not hold an active grant for this revision.',
                code: 403,
            );
        }
    }

    /**
     * Resolve and authorize a Claim-Check revision reference for a caller tenant/drive.
     *
     * @param Authorizable|Subject|(Closure(self, ?Node): bool)|null $grantContext
     */
    public static function resolveClaimCheck(
        self $revision,
        int|string $callerTenantId,
        int|string $callerDriveId,
        Authorizable|Subject|Closure|null $grantContext = null,
        ?AccessResolver $accessResolver = null,
        ?DateTimeImmutable $nowUtc = null,
    ): self {
        $revision->assertClaimCheckAccess(
            callerTenantId: $callerTenantId,
            callerDriveId: $callerDriveId,
            grantContext: $grantContext,
            accessResolver: $accessResolver,
            nowUtc: $nowUtc,
        );

        return $revision;
    }

    /**
     * Find and authorize a Claim-Check revision reference by ID with mandatory `tenant_id`,
     * `drive_id`, and live `NodeGrant` verification (fails closed with HTTP 403).
     *
     * @param Authorizable|Subject|(Closure(self, ?Node): bool)|null $grantContext
     *
     * @throws HttpException with HTTP 403 Forbidden on missing revision, tenant/drive mismatch, or missing/revoked grant.
     */
    public static function findForClaimCheck(
        int|string $revisionId,
        int|string $callerTenantId,
        int|string $callerDriveId,
        Authorizable|Subject|Closure|null $grantContext = null,
        ?AccessResolver $accessResolver = null,
        ?DateTimeImmutable $nowUtc = null,
    ): self {
        $modelClass = self::driveOptions()->model('file_revision');
        $query = $modelClass::query();
        if (!Identity::fitsKey($query->getModel(), $revisionId)) {
            throw new HttpException(
                statusCode: 403,
                message: 'ERR_CLAIM_CHECK_NOT_FOUND: revision claim-check could not be resolved.',
                code: 403,
            );
        }

        /** @var self|null $revision */
        $revision = $query->with('file.node')->whereKey($revisionId)->first();
        if (!$revision instanceof self) {
            throw new HttpException(
                statusCode: 403,
                message: 'ERR_CLAIM_CHECK_NOT_FOUND: revision claim-check could not be resolved.',
                code: 403,
            );
        }

        return self::resolveClaimCheck(
            revision: $revision,
            callerTenantId: $callerTenantId,
            callerDriveId: $callerDriveId,
            grantContext: $grantContext,
            accessResolver: $accessResolver,
            nowUtc: $nowUtc,
        );
    }

    /**
     * Resolve custody retention metadata from the owning node's persisted state when available.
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
        $ownerNode = $this->resolveOwnerNode(preferPersisted: true);

        return NodeDeletionGuard::extractFromProperties($ownerNode instanceof Node ? $ownerNode->properties : null);
    }

    private function resolveOwnerNode(bool $preferPersisted = true): ?Node
    {
        if ($preferPersisted && $this->exists) {
            /** @var File|null $loadedFile */
            $loadedFile = $this->file()->with('node')->first();
            $loadedNode = $loadedFile?->node;
            if ($loadedNode instanceof Node) {
                return $loadedNode;
            }
        }

        $file = $this->relationLoaded('file') ? $this->getRelation('file') : null;
        if ($file instanceof File) {
            if ($preferPersisted && $file->exists) {
                /** @var Node|null $persistedNode */
                $persistedNode = $file->node()->first();
                if ($persistedNode instanceof Node) {
                    return $persistedNode;
                }
            }

            $node = $file->relationLoaded('node') ? $file->getRelation('node') : null;
            if ($node instanceof Node) {
                if ($preferPersisted && $node->exists) {
                    /** @var Node|null $freshNode */
                    $freshNode = $node->newQuery()->whereKey($node->getKey())->first();
                    if ($freshNode instanceof Node) {
                        return $freshNode;
                    }
                }

                return $node;
            }
            if ($file->exists) {
                /** @var Node|null $loadedNode */
                $loadedNode = $file->node()->first();

                return $loadedNode;
            }
        }

        if ($this->exists) {
            /** @var File|null $loadedFile */
            $loadedFile = $this->file()->with('node')->first();
            $loadedNode = $loadedFile?->node;

            return $loadedNode instanceof Node ? $loadedNode : null;
        }

        return null;
    }

    /**
     * Require a live, unrevoked, unexpired `NodeGrant` row (grantId !== null) permitting
     * `Ability::View` for the `Authorizable` actor. Explicitly rejects access derived only
     * from host `override(Allow)`, `PermissionDriver` decisions, or `breakGlass` once the
     * last `NodeGrant` has been revoked.
     */
    private static function hasActiveAuthorizableGrant(
        Node $node,
        Authorizable $actor,
        ?AccessResolver $accessResolver = null,
        ?DateTimeImmutable $nowUtc = null,
    ): bool {
        $resolver = $accessResolver ?? app(AccessResolver::class);
        $explanation = $resolver->explain($actor, Ability::View, $node);
        if (!$explanation->allowed) {
            return false;
        }

        $roles = new RoleRegistry;
        foreach ($explanation->sources as $source) {
            if ($source->grantId === null) {
                continue;
            }
            if ($nowUtc !== null && $source->expiresAt !== null && $source->expiresAt->getTimestamp() <= $nowUtc->getTimestamp()) {
                continue;
            }
            $role = $roles->get($source->role, $source->roleVersion);
            if ((new GrantSet(allowedBits: $role->bits))->allows(Ability::View)) {
                return true;
            }
        }

        return false;
    }

    private static function hasActiveSubjectGrant(Node $node, Subject $subject, ?DateTimeImmutable $nowUtc = null): bool
    {
        $now = $nowUtc !== null ? Carbon::instance($nowUtc) : Carbon::now();
        $grantClass = self::driveOptions()->model('grant');
        $strictTenancy = app(TenancyOptions::class)->enabled;
        $visited = [];
        $current = $node;

        while ($current instanceof Node) {
            $key = (string) $current->id;
            if (isset($visited[$key])) {
                break;
            }
            $visited[$key] = true;

            /** @var Builder<NodeGrant> $query */
            $query = $grantClass::query()
                ->where('node_id', $current->getKey())
                ->forSubjects([$subject])
                ->notExpired($now);

            if ($current !== $node) {
                $query->where('scope', GrantScope::Subtree->value);
            }

            if ($node->tenant_id !== null) {
                if ($strictTenancy) {
                    $query->where('tenant_id', $node->tenant_id);
                } else {
                    $query->where(static function (Builder $tenantQuery) use ($node): void {
                        $tenantQuery->where('tenant_id', $node->tenant_id)->orWhereNull('tenant_id');
                    });
                }
            }

            /** @var iterable<int, NodeGrant> $grants */
            $grants = $query->get();
            foreach ($grants as $grant) {
                if ((new GrantSet(allowedBits: $grant->role()->bits))->allows(Ability::View)) {
                    return true;
                }
            }

            if (!$current->inherit_grants || $current->parent_id === null) {
                break;
            }

            /** @var Node|null $parent */
            $parent = $current->newQuery()
                ->whereKey($current->parent_id)
                ->where('drive_id', $node->drive_id)
                ->first();
            $current = $parent;
        }

        return false;
    }

    private function resolveOwnerDriveId(): int|string|null
    {
        if (array_key_exists('drive_id', $this->attributes) && $this->attributes['drive_id'] !== null) {
            $raw = $this->attributes['drive_id'];

            return is_int($raw) || is_string($raw) ? $raw : null;
        }

        return $this->resolveOwnerNode(preferPersisted: true)?->drive_id;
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

    private static function databaseOptions(): DatabaseOptions
    {
        return app(DatabaseOptions::class);
    }

    private static function driveOptions(): DriveOptions
    {
        return app(DriveOptions::class);
    }

    private static function mediaOptions(): MediaOptions
    {
        return app(MediaOptions::class);
    }
}
