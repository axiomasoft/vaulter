<?php

declare(strict_types=1);

namespace Vaulter\Media\Repositories\Attachments;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\PostgresConnection;
use Packman\Attributes\Internal;
use Vaulter\Media\Configuration\MediaOptions;
use Vaulter\Media\Enums\Cas\BlobStatus;
use Vaulter\Media\Models\Attachments\MediaAttachment;
use Vaulter\Media\Models\Cas\Blob;
use Vaulter\Media\ValueObjects\Attachments\FocalPoint;

/**
 * Persistence queries and mutations for `v_media_attachments`. Every write runs inside the caller's
 * `VaulterDatabase::transaction()` alongside `BlobPins` pinning/unpinning.
 */
#[Internal]
final readonly class MediaAttachmentRepository
{
    public function __construct(private MediaOptions $mediaOptions) {}

    /**
     * @param array<string, mixed> $customProperties
     */
    public function create(
        int|string|null $tenantId,
        string $modelType,
        int|string $modelId,
        string $collection,
        int|string $blobId,
        string $name,
        string $fileName,
        string $mimeType,
        int $sizeBytes,
        ?int $width,
        ?int $height,
        ?FocalPoint $focalPoint,
        int $sortOrder,
        array $customProperties,
    ): MediaAttachment {
        $attachment = new MediaAttachment;
        $attachment->forceFill([
            'tenant_id' => $tenantId,
            'model_type' => $modelType,
            'model_id' => $modelId,
            'collection' => $collection,
            'blob_id' => $blobId,
            'name' => $name,
            'file_name' => $fileName,
            'mime_type' => $mimeType,
            'size_bytes' => $sizeBytes,
            'width' => $width,
            'height' => $height,
            'focal_x' => $focalPoint !== null ? number_format($focalPoint->x, 4, '.', '') : null,
            'focal_y' => $focalPoint !== null ? number_format($focalPoint->y, 4, '.', '') : null,
            'sort_order' => $sortOrder,
            'custom_properties' => $customProperties === [] ? null : $customProperties,
        ]);
        $attachment->save();

        return $attachment;
    }

    public function findById(int|string $id, int|string|null $tenantId = null, bool $enforceTenant = false): ?MediaAttachment
    {
        $query = MediaAttachment::query()->with(['blob', 'conversions.blob'])->whereKey($id);

        if ($enforceTenant) {
            $this->applyTenantFilter($query, $tenantId);
        }

        return $query->first();
    }

    public function findForUpdate(int|string $id, int|string|null $tenantId = null, bool $enforceTenant = false): ?MediaAttachment
    {
        $query = MediaAttachment::query()->whereKey($id)->lockForUpdate();

        if ($enforceTenant) {
            $this->applyTenantFilter($query, $tenantId);
        }

        return $query->first();
    }

    /** @return list<MediaAttachment> */
    public function listForOwner(
        string $modelType,
        int|string $modelId,
        ?string $collection = null,
        int|string|null $tenantId = null,
        bool $enforceTenant = false,
        bool $forUpdate = false,
    ): array {
        $query = $this->slotQuery($forUpdate)
            ->with(['blob', 'conversions.blob'])
            ->where('model_type', $modelType)
            ->where('model_id', $modelId);

        if ($collection !== null) {
            $query->where('collection', $collection);
        }

        if ($enforceTenant) {
            $this->applyTenantFilter($query, $tenantId);
        }

        /** @var list<MediaAttachment> $rows */
        $rows = $query->orderBy('sort_order')->orderBy('id')->get()->all();

        return $rows;
    }

    public function countForSlot(string $modelType, int|string $modelId, string $collection): int
    {
        return $this->slotQuery(true)
            ->where('model_type', $modelType)
            ->where('model_id', $modelId)
            ->where('collection', $collection)
            ->count();
    }

    public function nextSortOrder(string $modelType, int|string $modelId, string $collection): int
    {
        $max = $this->slotQuery(true)
            ->where('model_type', $modelType)
            ->where('model_id', $modelId)
            ->where('collection', $collection)
            ->max('sort_order');

        return is_numeric($max) ? ((int) $max) + 1 : 0;
    }

    /** @return Builder<MediaAttachment> */
    private function slotQuery(bool $forUpdate): Builder
    {
        $query = MediaAttachment::query();
        // A surrounding InnoDB transaction may already have a repeatable-read snapshot
        // from before the slot lock. Locking reads see the writer we just waited for.
        if ($forUpdate && $query->getConnection() instanceof MySqlConnection) {
            $query->lockForUpdate();
        }

        return $query;
    }

    public function updateSortOrder(MediaAttachment $attachment, int $sortOrder): void
    {
        $attachment->forceFill(['sort_order' => $sortOrder])->save();
    }

    public function updateFocalPoint(MediaAttachment $attachment, ?FocalPoint $focalPoint): void
    {
        $attachment->forceFill([
            'focal_x' => $focalPoint !== null ? number_format($focalPoint->x, 4, '.', '') : null,
            'focal_y' => $focalPoint !== null ? number_format($focalPoint->y, 4, '.', '') : null,
        ])->save();
    }

    /** @param array<string, mixed> $customProperties */
    public function updateMetadata(MediaAttachment $attachment, ?string $name, array $customProperties): void
    {
        $attributes = ['custom_properties' => $customProperties === [] ? null : $customProperties];
        if ($name !== null) {
            $attributes['name'] = $name;
        }
        $attachment->forceFill($attributes)->save();
    }

    public function delete(MediaAttachment $attachment): void
    {
        $attachment->delete();
    }

    public function latestForBlob(int|string $blobId, int|string|null $tenantId, bool $enforceTenant): ?MediaAttachment
    {
        $query = MediaAttachment::query()->with('blob')->where('blob_id', $blobId);

        if ($enforceTenant) {
            $this->applyTenantFilter($query, $tenantId);
        }

        return $query->orderByDesc('created_at')->orderByDesc('id')->first();
    }

    /**
     * @param  list<string>                                                                                $mimeTypes
     * @return array{items: list<array{attachment: MediaAttachment, count: int}>, nextId: int|string|null}
     */
    public function queryLibraryAttachments(
        int|string|null $tenantId,
        bool $enforceTenant,
        ?string $search,
        array $mimeTypes,
        ?string $collection,
        int $perPage,
        int|string|null $beforeId,
        int $offset,
    ): array {
        $blobModel = $this->mediaOptions->blobModel();
        $eligible = $blobModel::query()->select('id as eligible_id')
            ->where('status', BlobStatus::Committed->value)
            ->whereNull('quarantined_at')
            ->whereNull('integrity_failed_at');
        $query = MediaAttachment::query()->joinSub($eligible, 'eligible', 'blob_id', '=', 'eligible.eligible_id');

        if ($enforceTenant) {
            $this->applyTenantFilter($query, $tenantId);
        }

        if ($collection !== null && $collection !== '') {
            $query->where('collection', $collection);
        }

        if ($search !== null && trim($search) !== '') {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower(trim($search)));
            $needle = '%'.$escaped.'%';
            $query->where(static function (Builder $nested) use ($needle): void {
                $nested->whereRaw('LOWER(name) LIKE ?', [$needle])
                    ->orWhereRaw('LOWER(file_name) LIKE ?', [$needle]);
            });
        }

        if ($mimeTypes !== []) {
            $query->where(static function (Builder $nested) use ($mimeTypes): void {
                foreach ($mimeTypes as $pattern) {
                    $normalized = strtolower(trim($pattern));
                    if ($normalized === '' || $normalized === '*/*') {
                        continue;
                    }
                    if (str_ends_with($normalized, '/*')) {
                        $prefix = substr($normalized, 0, -1);
                        $nested->orWhere('mime_type', 'like', $prefix.'%');
                    } else {
                        $nested->orWhere('mime_type', $normalized);
                    }
                }
            });
        }

        // Apply the cursor after grouping so older uses of a previously returned blob cannot reappear.
        $connection = $query->getConnection();
        if ($connection instanceof PostgresConnection) {
            // PostgreSQL has no MAX(uuid).
            $query->selectRaw('blob_id, id AS latest_id, COUNT(*) OVER (PARTITION BY blob_id) AS attachment_count,
                ROW_NUMBER() OVER (PARTITION BY blob_id ORDER BY id DESC) AS position_in_blob');
            $groups = $query->getQuery()->newQuery()->fromSub($query, 'ranked')->where('position_in_blob', 1);
        } else {
            $query->selectRaw('blob_id, MAX(id) AS latest_id, COUNT(*) AS attachment_count')->groupBy('blob_id');
            $groups = $query->getQuery()->newQuery()->fromSub($query, 'grouped');
        }

        if ($beforeId !== null) {
            $groups->where('latest_id', '<', $beforeId);
        } elseif ($offset > 0) {
            $groups->offset($offset);
        }

        /** @var array<int|string, int|string> $counts */
        $counts = $groups->orderByDesc('latest_id')->limit($perPage + 1)
            ->pluck('attachment_count', 'latest_id')->all();
        $hasMore = count($counts) > $perPage;
        if ($hasMore) {
            array_pop($counts);
        }

        $attachments = MediaAttachment::query()->with(['blob', 'conversions.blob'])
            ->whereIn('id', array_keys($counts))->get()->keyBy('id');
        $items = [];
        foreach ($counts as $id => $count) {
            $attachment = $attachments->get($id);
            $blob = $attachment?->blob;
            // A blob may have become unavailable between selecting the page and loading relations.
            if ($attachment === null || !$blob instanceof Blob || $blob->isQuarantined() || !$blob->isIntact() || $blob->status !== BlobStatus::Committed) {
                continue;
            }
            $items[] = ['attachment' => $attachment, 'count' => (int) $count];
        }

        return ['items' => $items, 'nextId' => $hasMore ? array_key_last($counts) : null];
    }

    /** @param Builder<MediaAttachment> $query */
    private function applyTenantFilter(Builder $query, int|string|null $tenantId): void
    {
        if ($tenantId === null) {
            $query->whereNull('tenant_id');
        } else {
            $query->where('tenant_id', $tenantId);
        }
    }
}
