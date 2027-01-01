<?php

declare(strict_types=1);

namespace Vaulter\Filament\Support;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\ValidationException;
use Packman\Attributes\Internal;
use Vaulter\Filament\Forms\Components\VaulterFileUpload;
use Vaulter\Filament\Forms\Components\VaulterMediaPicker;
use Vaulter\Media\Attachments\SyncAttachmentItem;
use Vaulter\Media\Contracts\Cas\BlobStore;
use Vaulter\Media\Contracts\Cas\ContentStore;
use Vaulter\Media\Data\Snapshots\BlobSnapshot;
use Vaulter\Media\Data\Snapshots\MediaAssetSnapshot;
use Vaulter\Media\Data\Snapshots\MediaAttachmentSnapshot;
use Vaulter\Media\Exceptions\Attachments\MediaCollectionConstraintException;
use Vaulter\Media\Facades\Media;
use Vaulter\Media\ValueObjects\Attachments\FocalPoint;
use Vaulter\Media\ValueObjects\Attachments\MediaInput;

/**
 * State normalization, authorization and synchronization for {@see VaulterFileUpload}
 * and {@see VaulterMediaPicker}.
 *
 * @phpstan-type MediaItem array{
 *     key: string,
 *     attachment_id: string|null,
 *     blob_id: string|null,
 *     blob_ref?: string|null,
 *     name: string,
 *     file_name: string,
 *     mime_type: string,
 *     size_bytes: int,
 *     width: int|null,
 *     height: int|null,
 *     url: string|null,
 *     preview_url: string|null,
 *     focal_x: float|null,
 *     focal_y: float|null,
 *     custom_properties: array<string, mixed>,
 * }
 */
#[Internal]
final class MediaFieldState
{
    public static function issueBlobRef(string $blobId, string $statePath, string $referenceScope, int $ttlSeconds = 86400): string
    {
        return Crypt::encryptString(json_encode([
            'blob_id' => $blobId,
            'state_path' => $statePath,
            'scope' => $referenceScope,
            'exp' => now()->getTimestamp() + $ttlSeconds,
        ], JSON_THROW_ON_ERROR));
    }

    public static function verifyBlobRef(?string $token, string $blobId, string $statePath, string $referenceScope): bool
    {
        if ($token === null || $token === '') {
            return false;
        }

        try {
            $payload = json_decode(Crypt::decryptString($token), true);
        } catch (DecryptException) {
            return false;
        }

        return is_array($payload)
            && is_int($payload['exp'] ?? null) && $payload['exp'] > now()->getTimestamp()
            && is_string($payload['blob_id'] ?? null) && hash_equals($blobId, $payload['blob_id'])
            && is_string($payload['state_path'] ?? null) && hash_equals($statePath, $payload['state_path'])
            && is_string($payload['scope'] ?? null) && hash_equals($referenceScope, $payload['scope']);
    }

    /**
     * Hydrate field state from persisted collection attachment snapshots.
     *
     * @param  list<MediaAttachmentSnapshot> $snapshots
     * @return list<MediaItem>
     */
    public static function fromSnapshots(array $snapshots, ?string $previewConversion = null): array
    {
        $items = [];
        foreach ($snapshots as $snapshot) {
            $previewUrl = $previewConversion !== null
                ? ($snapshot->url($previewConversion) ?? $snapshot->url)
                : $snapshot->url;

            $items[] = [
                'key' => 'att:'.$snapshot->id,
                'attachment_id' => $snapshot->id,
                'blob_id' => $snapshot->blobId,
                'name' => $snapshot->name,
                'file_name' => $snapshot->fileName,
                'mime_type' => $snapshot->mimeType,
                'size_bytes' => $snapshot->sizeBytes,
                'width' => $snapshot->width,
                'height' => $snapshot->height,
                'url' => $snapshot->url,
                'preview_url' => $previewUrl,
                'focal_x' => $snapshot->focalPoint?->x,
                'focal_y' => $snapshot->focalPoint?->y,
                'custom_properties' => $snapshot->customProperties,
            ];
        }

        return $items;
    }

    /**
     * Build one UI item from an existing tenant library asset (zero-copy reuse).
     *
     * @return MediaItem
     */
    public static function fromAsset(MediaAssetSnapshot $asset): array
    {
        return [
            'key' => 'blob:'.$asset->blobId.':'.bin2hex(random_bytes(4)),
            'attachment_id' => null,
            'blob_id' => $asset->blobId,
            'name' => $asset->name,
            'file_name' => $asset->fileName,
            'mime_type' => $asset->mimeType,
            'size_bytes' => $asset->sizeBytes,
            'width' => $asset->width,
            'height' => $asset->height,
            'url' => $asset->url,
            'preview_url' => $asset->previewUrl ?? $asset->url,
            'focal_x' => null,
            'focal_y' => null,
            'custom_properties' => [],
        ];
    }

    /**
     * Hydrate standalone attribute values (single blob ID or list of blob IDs) into UI items.
     *
     * @return list<MediaItem>
     */
    public static function fromStandaloneValue(mixed $value): array
    {
        if ($value === null || $value === '' || $value === []) {
            return [];
        }

        if (self::isItemArray($value)) {
            return [self::normalizeItem($value)];
        }

        $entries = is_array($value) ? array_values($value) : [$value];
        $items = [];

        foreach ($entries as $entry) {
            if (self::isItemArray($entry)) {
                $items[] = self::normalizeItem($entry);

                continue;
            }

            if (is_int($entry) || (is_string($entry) && trim($entry) !== '')) {
                $blobId = trim((string) $entry);
                $asset = Media::assetForBlob($blobId);
                if ($asset !== null) {
                    $items[] = self::fromAsset($asset);
                } else {
                    $items[] = [
                        'key' => 'blob:'.$blobId.':'.bin2hex(random_bytes(4)),
                        'attachment_id' => null,
                        'blob_id' => $blobId,
                        'name' => $blobId,
                        'file_name' => $blobId,
                        'mime_type' => 'application/octet-stream',
                        'size_bytes' => 0,
                        'width' => null,
                        'height' => null,
                        'url' => null,
                        'preview_url' => null,
                        'focal_x' => null,
                        'focal_y' => null,
                        'custom_properties' => [],
                    ];
                }
            }
        }

        return $items;
    }

    /**
     * Normalize arbitrary Livewire state into a well-typed list of UI items.
     *
     * @return list<MediaItem>
     */
    public static function normalizeItems(mixed $raw): array
    {
        if ($raw === null || $raw === '' || $raw === []) {
            return [];
        }

        if (self::isItemArray($raw)) {
            return [self::normalizeItem($raw)];
        }

        if (!is_array($raw)) {
            $raw = [$raw];
        }

        $items = [];
        foreach ($raw as $entry) {
            if (self::isItemArray($entry)) {
                $items[] = self::normalizeItem($entry);
            } elseif (is_int($entry) || (is_string($entry) && trim($entry) !== '')) {
                // Never resolve URLs from raw Livewire state.
                $items[] = self::normalizeItem(['blob_id' => trim((string) $entry)]);
            }
        }

        return $items;
    }

    /**
     * Commit a freshly uploaded file into CAS via {@see Media::uploadStandalone()} after enforcing
     * field MIME / size constraints, returning a JSON-serializable UI item.
     *
     * @param  list<string> $acceptedMimeTypes
     * @return MediaItem
     */
    public static function uploadFileToItem(
        UploadedFile $file,
        string $collection,
        array $acceptedMimeTypes = [],
        ?int $maxFileSizeBytes = null,
        ?string $disk = null,
    ): array {
        self::assertFileConstraints($file, $collection, $acceptedMimeTypes, $maxFileSizeBytes);

        $input = self::uploadedFileToInput($file);
        $blob = Media::uploadStandalone($input, $disk);

        return self::fromUploadedBlob($blob, $file);
    }

    /**
     * Convert raw field state (normalized items, raw blob IDs, UploadedFiles, or MediaInputs)
     * into an ordered list of {@see SyncAttachmentItem} objects for {@see Media::syncCollection()}.
     *
     * @param  array<int|string, string> $allowedBlobIds
     * @param  list<string>              $acceptedMimeTypes
     * @return list<SyncAttachmentItem>
     */
    public static function toSyncItems(
        mixed $rawState,
        bool $multiple,
        ?string $statePath = null,
        ?string $referenceScope = null,
        array $allowedBlobIds = [],
        bool $requireSignedRef = false,
        array $acceptedMimeTypes = [],
        ?int $maxFileSizeBytes = null,
        ?int $maxFiles = null,
    ): array {
        if ($rawState === null || $rawState === '' || $rawState === []) {
            return [];
        }

        $entries = self::boundedEntries($rawState, $multiple, $maxFiles, $statePath);
        if ($requireSignedRef) {
            self::checkReferences($entries, $statePath, $referenceScope, $allowedBlobIds, $acceptedMimeTypes, $maxFileSizeBytes);
        }

        $syncItems = [];

        foreach ($entries as $entry) {
            if ($entry instanceof SyncAttachmentItem) {
                $syncItems[] = $entry;

                continue;
            }

            if ($entry instanceof MediaInput) {
                $syncItems[] = SyncAttachmentItem::fromInput($entry);

                continue;
            }

            if ($entry instanceof UploadedFile) {
                $syncItems[] = SyncAttachmentItem::fromInput(self::uploadedFileToInput($entry));

                continue;
            }

            if (is_int($entry) || (is_string($entry) && trim($entry) !== '')) {
                $syncItems[] = SyncAttachmentItem::fromBlob(trim((string) $entry));

                continue;
            }

            if (!self::isItemArray($entry)) {
                continue;
            }

            $item = self::normalizeItem($entry);
            $focal = FocalPoint::fromNullable($item['focal_x'], $item['focal_y']);

            if ($item['attachment_id'] !== null && $item['attachment_id'] !== '') {
                $syncItems[] = SyncAttachmentItem::keep(
                    attachmentId: $item['attachment_id'],
                    name: $item['name'] !== '' ? $item['name'] : null,
                    focalPoint: $focal,
                    updateFocalPoint: true,
                    customProperties: $item['custom_properties'],
                );

                continue;
            }

            if ($item['blob_id'] !== null && $item['blob_id'] !== '') {
                $syncItems[] = SyncAttachmentItem::fromBlob(
                    blobId: $item['blob_id'],
                    name: $item['name'] !== '' ? $item['name'] : null,
                    fileName: $item['file_name'] !== '' ? $item['file_name'] : null,
                    focalPoint: $focal,
                    customProperties: $item['custom_properties'],
                );
            }
        }

        return $syncItems;
    }

    /**
     * Dehydrate standalone field state into a single blob ID (`?string`) or ordered `list<string>`.
     *
     * @param  list<string>              $acceptedMimeTypes
     * @param  array<int|string, string> $allowedBlobIds
     * @return string|list<string>|null
     */
    public static function dehydrateStandalone(
        mixed $rawState,
        bool $multiple,
        string $collection,
        array $acceptedMimeTypes = [],
        ?int $maxFileSizeBytes = null,
        ?string $disk = null,
        ?string $statePath = null,
        ?string $referenceScope = null,
        array $allowedBlobIds = [],
        bool $requireSignedRef = false,
        ?int $maxFiles = null,
    ): string|array|null {
        if ($rawState === null || $rawState === '' || $rawState === []) {
            return $multiple ? [] : null;
        }

        $entries = self::boundedEntries($rawState, $multiple, $maxFiles, $statePath);
        if ($requireSignedRef) {
            self::checkReferences($entries, $statePath, $referenceScope, $allowedBlobIds, $acceptedMimeTypes, $maxFileSizeBytes);
        }

        $blobIds = [];
        foreach ($entries as $entry) {
            if ($entry instanceof UploadedFile) {
                $uploaded = self::uploadFileToItem($entry, $collection, $acceptedMimeTypes, $maxFileSizeBytes, $disk);
                if ($uploaded['blob_id'] !== null) {
                    $blobIds[] = $uploaded['blob_id'];
                }

                continue;
            }

            if ($entry instanceof MediaInput) {
                $blob = Media::uploadStandalone($entry, $disk);
                $blobIds[] = $blob->id;

                continue;
            }

            if (is_int($entry) || (is_string($entry) && trim($entry) !== '')) {
                $blobIds[] = trim((string) $entry);

                continue;
            }

            if (self::isItemArray($entry)) {
                $item = self::normalizeItem($entry);
                if ($item['blob_id'] !== null && $item['blob_id'] !== '') {
                    $blobIds[] = $item['blob_id'];
                }
            }
        }

        if ($multiple) {
            return $blobIds;
        }

        return $blobIds !== [] ? array_last($blobIds) : null;
    }

    /** @return list<mixed> */
    private static function boundedEntries(mixed $rawState, bool $multiple, ?int $maxFiles, ?string $statePath): array
    {
        $entries = self::isItemArray($rawState) || !is_array($rawState)
            ? [$rawState]
            : array_values($rawState);

        if (!$multiple && count($entries) > 1) {
            $entries = [array_last($entries)];
        }
        if ($maxFiles !== null && count($entries) > $maxFiles) {
            throw ValidationException::withMessages([$statePath => "You may select at most {$maxFiles} files."]);
        }

        return $entries;
    }

    /**
     * @param list<mixed>               $entries
     * @param array<int|string, string> $allowedBlobIds    Persisted attachments are keyed by "att:<id>".
     * @param list<string>              $acceptedMimeTypes
     */
    private static function checkReferences(array $entries, ?string $statePath, ?string $referenceScope, array $allowedBlobIds, array $acceptedMimeTypes, ?int $maxFileSizeBytes): void
    {
        if ($statePath === null || $referenceScope === null) {
            throw ValidationException::withMessages([$statePath => 'Invalid media reference.']);
        }

        $ids = [];
        foreach ($entries as $entry) {
            if ($entry instanceof UploadedFile || $entry instanceof MediaInput) {
                continue;
            }

            $item = self::isItemArray($entry) ? self::normalizeItem($entry) : [];
            $id = is_string($entry) || is_int($entry) ? trim((string) $entry) : ($item['blob_id'] ?? null);
            $attachment = $item['attachment_id'] ?? null;
            if ($attachment !== null) {
                $persisted = $allowedBlobIds['att:'.$attachment] ?? null;
                if ($persisted === null || ($id !== null && $id !== $persisted)) {
                    throw ValidationException::withMessages([$statePath => 'Invalid media attachment.']);
                }
                $id = $persisted;
            }

            if ($id === null || (!in_array($id, $allowedBlobIds, true)
                && !self::verifyBlobRef($item['blob_ref'] ?? null, $id, $statePath, $referenceScope))) {
                throw ValidationException::withMessages([$statePath => 'Invalid media reference.']);
            }

            $ids[$id] = $id;
        }

        foreach ($ids as $id) {
            try {
                self::checkBlobConstraints($id, $statePath, $acceptedMimeTypes, $maxFileSizeBytes);
            } catch (MediaCollectionConstraintException $e) {
                throw ValidationException::withMessages([$statePath => $e->getMessage()]);
            }
        }
    }

    /** @param list<string> $acceptedMimeTypes */
    private static function checkBlobConstraints(string $id, string $statePath, array $acceptedMimeTypes, ?int $maxFileSizeBytes): void
    {
        if (Media::availableBlob($id) === null) {
            throw ValidationException::withMessages([$statePath => 'Media unavailable.']);
        }
        if ($acceptedMimeTypes === [] && $maxFileSizeBytes === null) {
            return;
        }

        $asset = Media::assetForBlob($id);
        if ($asset !== null) {
            self::assertConstraints($asset->sizeBytes, $asset->mimeType, $statePath, $acceptedMimeTypes, $maxFileSizeBytes);

            return;
        }

        // Standalone uploads have no attachment metadata. Inspect only authorized bytes.
        $stream = app(BlobStore::class)->read($id);
        if ($stream === null) {
            throw ValidationException::withMessages([$statePath => 'Media unavailable.']);
        }
        try {
            $staged = app(ContentStore::class)->stage($stream);
            try {
                $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($staged->path());
                self::assertConstraints($staged->sizeBytes(), is_string($mime) ? $mime : 'application/octet-stream', $statePath, $acceptedMimeTypes, $maxFileSizeBytes);
            } finally {
                $staged->discard();
            }
        } finally {
            fclose($stream);
        }
    }

    /**
     * Remove one item by key.
     *
     * @param  list<MediaItem> $items
     * @return list<MediaItem>
     */
    public static function removeByKey(array $items, string $key): array
    {
        return array_values(array_filter(
            $items,
            static fn (array $item): bool => $item['key'] !== $key,
        ));
    }

    /**
     * Move one item up or down by one position.
     *
     * @param  list<MediaItem> $items
     * @return list<MediaItem>
     */
    public static function shiftByKey(array $items, string $key, int $delta): array
    {
        $index = null;
        foreach ($items as $i => $item) {
            if ($item['key'] === $key) {
                $index = $i;

                break;
            }
        }

        if ($index === null) {
            return $items;
        }

        $target = $index + $delta;
        if ($target < 0 || $target >= count($items)) {
            return $items;
        }

        $moved = $items[$index];
        $items[$index] = $items[$target];
        $items[$target] = $moved;

        return $items;
    }

    /**
     * Reorder items according to the supplied key sequence; any omitted existing keys keep relative order at the end.
     *
     * @param  list<MediaItem> $items
     * @param  list<string>    $orderedKeys
     * @return list<MediaItem>
     */
    public static function reorderByKeys(array $items, array $orderedKeys): array
    {
        $byKey = [];
        foreach ($items as $item) {
            $byKey[$item['key']] = $item;
        }

        $result = [];
        $seen = [];
        foreach ($orderedKeys as $key) {
            if (isset($byKey[$key]) && !isset($seen[$key])) {
                $result[] = $byKey[$key];
                $seen[$key] = true;
            }
        }

        foreach ($items as $item) {
            if (!isset($seen[$item['key']])) {
                $result[] = $item;
            }
        }

        return $result;
    }

    /**
     * Update focal point coordinates (0.0..1.0) on one item by key.
     *
     * @param  list<MediaItem> $items
     * @return list<MediaItem>
     */
    public static function updateFocalPoint(array $items, string $key, ?FocalPoint $focalPoint): array
    {
        foreach ($items as $index => $item) {
            if ($item['key'] === $key) {
                $items[$index]['focal_x'] = $focalPoint?->x;
                $items[$index]['focal_y'] = $focalPoint?->y;

                break;
            }
        }

        return $items;
    }

    /**
     * Update display name, alt custom property, and focal point on one item by key.
     *
     * @param  list<MediaItem> $items
     * @return list<MediaItem>
     */
    public static function updateItemMetadata(
        array $items,
        string $key,
        ?string $name,
        ?string $alt,
        ?FocalPoint $focalPoint,
    ): array {
        foreach ($items as $index => $item) {
            if ($item['key'] === $key) {
                if ($name !== null && trim($name) !== '') {
                    $items[$index]['name'] = mb_substr(trim($name), 0, 255);
                }
                $props = $item['custom_properties'];
                if ($alt === null || trim($alt) === '') {
                    unset($props['alt']);
                } else {
                    $props['alt'] = trim($alt);
                }
                $items[$index]['custom_properties'] = $props;
                $items[$index]['focal_x'] = $focalPoint?->x;
                $items[$index]['focal_y'] = $focalPoint?->y;

                break;
            }
        }

        return $items;
    }

    /** Format byte size into a compact human-readable string for UI badges. */
    public static function humanSize(int $bytes): string
    {
        if ($bytes < 1024) {
            return $bytes.' B';
        }
        if ($bytes < 1_048_576) {
            return number_format($bytes / 1024, 1).' KB';
        }

        return number_format($bytes / 1_048_576, 1).' MB';
    }

    /**
     * @param list<string> $acceptedMimeTypes
     */
    private static function assertFileConstraints(
        UploadedFile $file,
        string $collection,
        array $acceptedMimeTypes,
        ?int $maxFileSizeBytes,
    ): void {
        self::assertConstraints($file->getSize(), $file->getMimeType() ?? 'application/octet-stream', $collection, $acceptedMimeTypes, $maxFileSizeBytes);
    }

    /** @param list<string> $acceptedMimeTypes */
    private static function assertConstraints(int|false $size, string $mime, string $collection, array $acceptedMimeTypes, ?int $maxFileSizeBytes): void
    {
        if ($maxFileSizeBytes !== null && is_int($size) && $size > $maxFileSizeBytes) {
            throw MediaCollectionConstraintException::fileTooLarge($collection, $size, $maxFileSizeBytes);
        }

        if ($acceptedMimeTypes === []) {
            return;
        }

        $detectedMime = strtolower($mime);
        foreach ($acceptedMimeTypes as $pattern) {
            $normalized = strtolower(trim($pattern));
            if ($normalized === '' || $normalized === '*/*' || $normalized === $detectedMime) {
                return;
            }
            if (str_ends_with($normalized, '/*')) {
                $prefix = substr($normalized, 0, -1);
                if (str_starts_with($detectedMime, $prefix)) {
                    return;
                }
            }
        }

        throw MediaCollectionConstraintException::mimeTypeNotAllowed($collection, $detectedMime);
    }

    private static function uploadedFileToInput(UploadedFile $file): MediaInput
    {
        $realPath = $file->getRealPath();
        if (is_string($realPath) && $realPath !== '' && is_file($realPath)) {
            return MediaInput::fromUploadedFile($file);
        }

        $contents = $file->get();

        return MediaInput::fromString(
            bytes: is_string($contents) ? $contents : '',
            name: $file->getClientOriginalName() !== '' ? $file->getClientOriginalName() : 'upload.bin',
            declaredMimeType: $file->getClientMimeType(),
        );
    }

    /** @return MediaItem */
    private static function fromUploadedBlob(BlobSnapshot $blob, UploadedFile $file): array
    {
        $fileName = $file->getClientOriginalName();
        if (trim($fileName) === '') {
            $fileName = substr($blob->sha256, 0, 16);
        }
        $displayName = pathinfo($fileName, PATHINFO_FILENAME);
        if ($displayName === '') {
            $displayName = $fileName;
        }
        $mime = strtolower($file->getMimeType() ?? 'application/octet-stream');
        $width = null;
        $height = null;
        $realPath = $file->getRealPath();
        if (str_starts_with($mime, 'image/') && is_string($realPath) && is_file($realPath)) {
            $dimensions = @getimagesize($realPath);
            if (is_array($dimensions) && $dimensions[0] > 0 && $dimensions[1] > 0) {
                $width = $dimensions[0];
                $height = $dimensions[1];
            }
        }

        $asset = Media::assetForBlob($blob->id);
        $url = $asset?->url;
        $previewUrl = $asset->previewUrl ?? $url;

        return [
            'key' => 'blob:'.$blob->id.':'.bin2hex(random_bytes(4)),
            'attachment_id' => null,
            'blob_id' => $blob->id,
            'name' => mb_substr($displayName, 0, 255),
            'file_name' => mb_substr($fileName, 0, 255),
            'mime_type' => $mime,
            'size_bytes' => $blob->sizeBytes,
            'width' => $width ?? $asset?->width,
            'height' => $height ?? $asset?->height,
            'url' => $url,
            'preview_url' => $previewUrl,
            'focal_x' => null,
            'focal_y' => null,
            'custom_properties' => [],
        ];
    }

    /**
     * @phpstan-assert-if-true array<string, mixed> $value
     */
    private static function isItemArray(mixed $value): bool
    {
        return is_array($value)
            && (array_key_exists('blob_id', $value) || array_key_exists('attachment_id', $value) || array_key_exists('key', $value));
    }

    /**
     * @param  array<string, mixed> $raw
     * @return MediaItem
     */
    private static function normalizeItem(array $raw): array
    {
        $attachmentId = isset($raw['attachment_id']) && (is_string($raw['attachment_id']) || is_int($raw['attachment_id'])) && (string) $raw['attachment_id'] !== ''
            ? (string) $raw['attachment_id']
            : null;
        $blobId = isset($raw['blob_id']) && (is_string($raw['blob_id']) || is_int($raw['blob_id'])) && (string) $raw['blob_id'] !== ''
            ? (string) $raw['blob_id']
            : null;
        $key = isset($raw['key']) && is_string($raw['key']) && $raw['key'] !== ''
            ? $raw['key']
            : ($attachmentId !== null ? 'att:'.$attachmentId : 'blob:'.($blobId ?? bin2hex(random_bytes(4))));
        $fileName = isset($raw['file_name']) && is_string($raw['file_name']) ? $raw['file_name'] : ($blobId ?? 'file');
        $name = isset($raw['name']) && is_string($raw['name']) && $raw['name'] !== '' ? $raw['name'] : $fileName;
        $mimeType = isset($raw['mime_type']) && is_string($raw['mime_type']) && $raw['mime_type'] !== '' ? $raw['mime_type'] : 'application/octet-stream';
        $sizeBytes = isset($raw['size_bytes']) && is_numeric($raw['size_bytes']) ? max(0, (int) $raw['size_bytes']) : 0;
        $width = isset($raw['width']) && is_numeric($raw['width']) ? (int) $raw['width'] : null;
        $height = isset($raw['height']) && is_numeric($raw['height']) ? (int) $raw['height'] : null;
        $url = isset($raw['url']) && is_string($raw['url']) && $raw['url'] !== '' ? $raw['url'] : null;
        $previewUrl = isset($raw['preview_url']) && is_string($raw['preview_url']) && $raw['preview_url'] !== '' ? $raw['preview_url'] : $url;
        $focalX = isset($raw['focal_x']) && is_numeric($raw['focal_x']) ? (float) $raw['focal_x'] : null;
        $focalY = isset($raw['focal_y']) && is_numeric($raw['focal_y']) ? (float) $raw['focal_y'] : null;
        $rawProps = $raw['custom_properties'] ?? [];
        $props = [];
        if (is_array($rawProps)) {
            foreach ($rawProps as $propKey => $propValue) {
                $props[(string) $propKey] = $propValue;
            }
        }

        return [
            'key' => $key,
            'attachment_id' => $attachmentId,
            'blob_id' => $blobId,
            'blob_ref' => is_string($raw['blob_ref'] ?? null) ? $raw['blob_ref'] : null,
            'name' => $name,
            'file_name' => $fileName,
            'mime_type' => $mimeType,
            'size_bytes' => $sizeBytes,
            'width' => $width,
            'height' => $height,
            'url' => $url,
            'preview_url' => $previewUrl,
            'focal_x' => $focalX,
            'focal_y' => $focalY,
            'custom_properties' => $props,
        ];
    }
}
