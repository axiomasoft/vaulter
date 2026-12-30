---
title: Media collections & conversions
description: Attach files to Eloquent models with named collections, magic-byte MIME validation, zero-copy CAS reuse, focal-point image conversions, responsive srcset sets, and security-aware URL resolution.
outline: deep
---

# Media collections & conversions

`axiomasoft/vaulter-media` provides a strictly typed Developer Experience (DX) layer for attaching
files directly to Eloquent models on top of Vaulter's content-addressed blob store (`v_blobs`,
`BlobStore`, `BlobPins`, two-phase GC, stream encryption, `ContentScanner`, and multi-tenant scope
isolation) — without requiring `axiomasoft/vaulter-drive`.

Every public read method returns immutable snapshots (`MediaAttachmentSnapshot`,
`MediaConversionSnapshot`, `MediaAssetSnapshot`, `ResponsiveImageSet`, `MediaUrlContext`) so no
Eloquent model ever leaks across package boundaries.

::: tip Related reading
For low-level CAS deduplication, scrubbing, and garbage collection, see
[Blob integrity & GC](/guides/blob-integrity) and [Storage & Blobs](/concepts/storage-and-blobs).
For Filament 5 form integration, see
[Form components in the Filament guide](/guides/filament#form-components).
:::

## Schema

In addition to `v_blobs` and `v_blob_references`, the media module owns two attachment tables:

| Table | Purpose |
|-------|---------|
| `v_media_attachments` | Polymorphic slots (`model_type`, `model_id`, `collection`, `sort_order`, `focal_x`, `focal_y`, `custom_properties`, `tenant_id`) referencing `v_blobs` (`ON DELETE RESTRICT`) with automatic `BlobPins` lifecycle management. |
| `v_media_conversions` | Materialized derivative blobs (`attachment_id`, `blob_id`, `conversion`, `spec_hash`, `mime_type`, `size_bytes`, `width`, `height`) deduplicated by deterministic `spec_hash` and pinned independently. |

## Configuration

Publish `config/vaulter-media.php` and configure attachments, conversions, and URL resolution:

<!-- snippet: config -->

```php
return [
    // Model attachment collections: owner deletion cascade, strict slot checks, optional upload scanning.
    'attachments' => [
        'delete_with_owner' => true,
        'strict_collections' => false,
        'scan_uploads' => true,
        'default_max_file_size' => null,
    ],

    // Derived media conversions (GD driver by default; swap for Imagick/vips or NullConversionDriver for CDN transforms).
    'conversions' => [
        'driver' => \Vaulter\Media\Conversions\GdConversionDriver::class,
        'auto_generate_on_attach' => false,
        'queue' => null,
        'max_source_bytes' => 33_554_432,
        'max_source_pixels' => 25_000_000,
        'presets' => [],
    ],

    // Media URL resolution (public disk URLs, signed temporary URLs, DirectContentUrlSigner, or optional host route).
    'urls' => [
        'resolver' => \Vaulter\Media\Attachments\DefaultMediaUrlResolver::class,
        'default_temporary_ttl_seconds' => 900,
        'prefer_temporary' => false,
        'route_name' => null,
    ],
];
```

Example global conversion presets under `vaulter-media.conversions.presets`:

<!-- snippet: host -->

```php
$presets = [
    'thumb' => [
        'width' => 320,
        'height' => 320,
        'fit' => 'cover',
        'format' => 'webp',
        'quality' => 82,
    ],
    'hero' => [
        'width' => 1600,
        'height' => 900,
        'fit' => 'cover',
        'format' => 'webp',
        'quality' => 85,
        'collections' => ['gallery', 'cover'],
        'responsive_widths' => [480, 960, 1600],
        'queued' => true,
    ],
];
```

| Section | Key | Purpose |
|---------|-----|---------|
| `attachments` | `delete_with_owner` | Automatically detaches attachments and releases `BlobPins` when the owning model is permanently deleted (`forceDeleted` if soft-deletable, otherwise `deleted`). |
| `attachments` | `strict_collections` | Rejects writes to collection names not declared in `HasMedia::registerMediaCollections()`. |
| `attachments` | `scan_uploads` | Runs the configured `ContentScanner` before pinning new uploads; throws `InfectedMediaException` on infected content. |
| `attachments` | `default_max_file_size` | Global fallback byte limit when a collection does not define `maxFileSize()`. |
| `conversions` | `driver` | `ConversionDriver` class (`GdConversionDriver` by default, or `NullConversionDriver` when delegating transforms to a CDN/imgproxy). |
| `conversions` | `auto_generate_on_attach` | Automatically materializes (or dispatches queued jobs for) matching conversions when attaching a file. |
| `conversions` | `queue` | Optional queue name for `GenerateAttachmentConversionsJob`. |
| `conversions` | `max_source_bytes` / `max_source_pixels` | Safety caps protecting memory during image decoding. |
| `conversions` | `presets` | Global named conversion presets validated strictly (`width`, `height`, `fit`, `format`, `quality`, `collections`, `responsive_widths`, `queued`). |
| `urls` | `resolver` | `MediaUrlResolver` implementation (`DefaultMediaUrlResolver` by default). |
| `urls` | `default_temporary_ttl_seconds` | Default expiry window (seconds) for fallback temporary URLs. |
| `urls` | `prefer_temporary` | Prefer temporary signed URLs over public disk URLs even when the disk exposes a `url`. |
| `urls` | `route_name` | Optional host-mounted Laravel named route used by `DefaultMediaUrlResolver::temporarySignedRoute()` (receives `attachment` and optional `conversion` parameters). |

## Declaring collections and conversions on a model

Implement `HasMedia` and use the `InteractsWithMedia` trait on any Eloquent model:

<!-- snippet: host -->

```php
use Illuminate\Database\Eloquent\Model;
use Vaulter\Media\Attachments\MediaCollectionRegistry;
use Vaulter\Media\Concerns\InteractsWithMedia;
use Vaulter\Media\Contracts\Attachments\HasMedia;
use Vaulter\Media\Conversions\MediaConversionRegistry;
use Vaulter\Media\Enums\Conversions\ConversionFit;
use Vaulter\Media\Enums\Conversions\ImageFormat;

final class Product extends Model implements HasMedia
{
    use InteractsWithMedia;

    public function registerMediaCollections(MediaCollectionRegistry $collections): void
    {
        $collections->add('cover')
            ->singleFile()
            ->acceptsMimeTypes(['image/jpeg', 'image/png', 'image/webp'])
            ->maxFileSize(10 * 1024 * 1024)
            ->fallbackUrl('/images/product-placeholder.webp')
            ->fallbackForConversion('thumb', '/images/product-thumb-placeholder.webp');

        $collections->add('gallery')
            ->maxFiles(12)
            ->acceptsMimeTypes(['image/*'])
            ->maxFileSize(15 * 1024 * 1024)
            ->disk('public');

        $collections->add('manuals')
            ->acceptsMimeTypes(['application/pdf'])
            ->maxFileSize(25 * 1024 * 1024);
    }

    public function registerMediaConversions(MediaConversionRegistry $conversions): void
    {
        $conversions->add('thumb')
            ->width(320)
            ->height(320)
            ->fit(ConversionFit::Cover)
            ->format(ImageFormat::Webp)
            ->quality(82)
            ->nonQueued();

        $conversions->add('hero')
            ->width(1600)
            ->height(900)
            ->fit(ConversionFit::Cover)
            ->format(ImageFormat::Webp)
            ->quality(85)
            ->onlyCollections(['cover', 'gallery'])
            ->responsiveWidths([480, 960, 1600])
            ->queued();
    }
}
```

### Collection options (`MediaCollectionDefinition`)

- `singleFile(bool $single = true)` — replaces the existing slot item on attach and sets `maxFiles` to `1`.
- `maxFiles(?int $max)` — caps items in a multi-file collection (`null` = unlimited).
- `acceptsMimeTypes(array $mimeTypes)` — exact MIME types (`image/webp`) or wildcards (`image/*`, `*/*`). Validated against magic bytes via `MimeTypeInspector`, not only client headers. (`image/jpg` is normalized to `image/jpeg`.)
- `maxFileSize(?int $bytes)` — maximum allowed byte size per file.
- `disk(?string $disk)` — overrides the default CAS Flysystem disk for uploads into this slot.
- `fallbackUrl(?string $url)` — fallback URL returned when the collection is empty.
- `fallbackForConversion(string $conversion, string $url)` — conversion-specific fallback URL.

## Attaching files

Create a typed `MediaInput` from any source and attach it via the fluent builder:

<!-- snippet: host -->

```php
use Vaulter\Media\Facades\Media;
use Vaulter\Media\ValueObjects\Attachments\FocalPoint;
use Vaulter\Media\ValueObjects\Attachments\MediaInput;

// 1. From an HTTP UploadedFile
$cover = $product
    ->attachMedia(MediaInput::fromUploadedFile($request->file('cover')))
    ->toCollection('cover')
    ->withName('Front view')
    ->withFocalPoint(new FocalPoint(0.5, 0.3))
    ->withProperties(['alt' => 'Front angle of the product'])
    ->save();

// 2. From a local path, PHP stream, raw string, or PSR-7 StreamInterface
$manual = $product
    ->attachMedia(MediaInput::fromPath('/path/to/manual.pdf', name: 'manual.pdf'))
    ->toCollection('manuals')
    ->onDisk('s3')
    ->save();

$fromBytes = MediaInput::fromString($pngBytes, name: 'badge.png', declaredMimeType: 'image/png');
$fromStream = MediaInput::fromStream($resource, name: 'report.pdf', declaredMimeType: 'application/pdf');
$fromPsr = MediaInput::fromPsrStream($psrStream, name: 'export.bin');

// 3. Zero-copy attach from an existing CAS blob (no bytes copied)
$reused = $product
    ->attachExistingBlob($existingBlobId)
    ->toCollection('gallery')
    ->withName('Shared hero')
    ->withFileName('hero.webp')
    ->withFocalPoint(FocalPoint::center())
    ->withProperties(['source' => 'library'])
    ->save();

// 4. Standalone upload into CAS without attaching to a model (returns BlobSnapshot)
$blobSnapshot = Media::uploadStandalone(MediaInput::fromUploadedFile($request->file('asset')));
```

## Reading attachments, URLs, and responsive images

All read methods return immutable snapshots or strings — never Eloquent models:

<!-- snippet: host -->

```php
use Vaulter\Media\Facades\Media;

// Check and fetch snapshots
if ($product->hasMedia('cover')) {
    $cover = $product->firstMedia('cover'); // ?MediaAttachmentSnapshot

    $originalUrl = $cover->url();
    $thumbUrl = $cover->url('thumb');
    $hasHero = $cover->hasConversion('hero');
    $heroMeta = $cover->conversion('hero'); // ?MediaConversionSnapshot
    $alt = $cover->property('alt', '');
    $isImage = $cover->isImage();
    $objectPosition = $cover->focalPointCss(); // e.g. '50.00% 30.00%'
}

$gallery = $product->media('gallery'); // list<MediaAttachmentSnapshot>
$allAttachments = $product->media();   // all collections

// Convenience URL helpers (respecting collection fallback URLs)
$url = $product->firstMediaUrl('cover');
$thumb = $product->firstMediaUrl('cover', 'thumb');
$signed = $product->firstMediaTemporaryUrl('manuals', now()->addMinutes(15));

// Responsive image sets (ascending srcset + focal-point CSS object-position)
$responsive = $product->firstMediaResponsiveImages('cover', 'hero');
$srcset = $product->firstMediaSrcset('cover', 'hero'); // ?string

// Facade lookups by attachment ID
$snapshot = Media::find($attachmentId);
$attachmentUrl = Media::url($attachmentId, 'thumb');
$tempUrl = Media::temporaryUrl($attachmentId, now()->addMinutes(10));
$set = Media::responsiveImages($attachmentId, 'hero');
```

Render a `ResponsiveImageSet` directly in Blade:

```html
<img
    src="{{ $responsive->src }}"
    srcset="{{ $responsive->srcset() }}"
    sizes="(max-width: 768px) 100vw, 1600px"
    style="object-fit: cover; object-position: {{ $responsive->focalPointCss }};"
    alt="{{ $cover->property('alt', '') }}"
/>
```

## Ordering, syncing, focal points, and cleanup

<!-- snippet: host -->

```php
use Vaulter\Media\Attachments\SyncAttachmentItem;
use Vaulter\Media\Facades\Media;
use Vaulter\Media\ValueObjects\Attachments\FocalPoint;
use Vaulter\Media\ValueObjects\Attachments\MediaInput;

// Reorder items in a collection
$product->reorderMedia('gallery', [$thirdId, $firstId, $secondId]);

// Atomically synchronize a collection (keep existing, reuse blobs, upload new, detach omitted)
$synced = $product->syncMediaCollection('gallery', [
    SyncAttachmentItem::keep(
        attachmentId: $existingId,
        name: 'Updated caption',
        focalPoint: new FocalPoint(0.25, 0.4),
        updateFocalPoint: true,
        customProperties: ['alt' => 'Side view'],
    ),
    SyncAttachmentItem::fromBlob(
        blobId: $sharedBlobId,
        name: 'Library image',
        fileName: 'shared.webp',
    ),
    SyncAttachmentItem::fromInput(
        input: MediaInput::fromUploadedFile($uploadedFile),
        name: 'New upload',
    ),
]);

// Update focal point or custom properties on a single attachment
$product->setMediaFocalPoint($attachmentId, new FocalPoint(0.8, 0.2));
Media::updateProperties($attachmentId, ['alt' => 'Updated alt'], name: 'Renamed');

// Detach one item or clear a collection (releases BlobPins for GC)
$product->detachMedia($attachmentId);
$removedFromGallery = $product->clearMediaCollection('gallery');
$removedAll = $product->clearMediaCollection(); // clears every collection
```

## Conversions & responsive presets

`ConversionSpec` supports four resizing modes (`ConversionFit`) and five output formats (`ImageFormat`):

| Fit mode | Behavior | Uses focal point |
|----------|----------|------------------|
| `ConversionFit::Contain` | Fit completely inside the target box preserving aspect ratio (no upscaling). | No |
| `ConversionFit::Cover` | Fill the target box preserving aspect ratio and crop overflow around the focal point. | Yes |
| `ConversionFit::Crop` | Crop strictly to the target dimensions anchored on the focal point. | Yes |
| `ConversionFit::Scale` | Scale to exact target dimensions. | No |

Output formats: `ImageFormat::Original`, `ImageFormat::Jpeg`, `ImageFormat::Png`, `ImageFormat::Webp`, `ImageFormat::Avif`.
`GdConversionDriver` automatically checks runtime `gd_info()` capabilities for WebP/AVIF encoding.
Set `vaulter-media.conversions.driver` to `NullConversionDriver::class` when transformations are handled externally by a CDN or imgproxy.

Conversions are deduplicated by `specHash` (incorporating scope key, source SHA-256, dimensions, fit, format, quality, and focal point when applicable) and pinned separately in `v_media_conversions`:

<!-- snippet: host -->

```php
// Generate all matching conversions for an attachment, or only specific names
$all = $product->generateMediaConversions($attachmentId);
$subset = $product->generateMediaConversions($attachmentId, ['thumb', 'hero']);
```

When `queued()` is enabled on a conversion preset (or when `vaulter-media.conversions.auto_generate_on_attach`
is `true`), Vaulter dispatches `GenerateAttachmentConversionsJob` onto the configured queue
(`vaulter-media.conversions.queue`).

## Browsing the tenant asset library

Query reusable CAS blobs within the current tenant scope (deduplicated by `blobId`):

<!-- snippet: host -->

```php
use Vaulter\Media\Facades\Media;
use Vaulter\Media\ValueObjects\Attachments\AssetQuery;

$page = Media::browseAssets(new AssetQuery(
    search: 'hero',
    mimeTypes: ['image/*'],
    collection: 'gallery',
    perPage: 24,
    cursor: $request->query('cursor'),
));

foreach ($page->items as $asset) {
    // MediaAssetSnapshot: blobId, sha256, name, fileName, mimeType, sizeBytes,
    // width, height, url, previewUrl, attachmentCount, latestAttachedAt
}

$singleAsset = Media::assetForBlob($blobId); // ?MediaAssetSnapshot
```

## Custom `MediaUrlResolver`

Bind a custom `MediaUrlResolver` via `vaulter-media.urls.resolver` to integrate a CDN, imgproxy,
or custom signed endpoint.

::: warning Security invariant
A `MediaUrlResolver` MUST never return a direct object-store URL for encrypted or non-intact blobs
(or blobs in `deleting` / `deleted` status). `DefaultMediaUrlResolver` enforces this automatically:
encrypted blobs are only served through a configured `temporarySignedRoute()` (`vaulter-media.urls.route_name`).
:::

<!-- snippet: host -->

```php
use DateTimeInterface;
use Vaulter\Media\Contracts\Attachments\MediaUrlResolver;
use Vaulter\Media\Data\Snapshots\MediaUrlContext;
use Vaulter\Media\Enums\Cas\BlobStatus;

final class CdnMediaUrlResolver implements MediaUrlResolver
{
    public function url(MediaUrlContext $context): ?string
    {
        if (!$context->blob->intact || $context->encrypted) {
            return null;
        }
        if (in_array($context->blob->status, [BlobStatus::Deleting, BlobStatus::Deleted], true)) {
            return null;
        }

        $query = array_filter([
            'preset' => $context->conversion,
            'fp' => $context->focalPoint?->canonicalKey(),
        ]);

        return 'https://cdn.example.com/media/'.$context->blob->id
            .($query === [] ? '' : '?'.http_build_query($query));
    }

    public function temporaryUrl(MediaUrlContext $context, DateTimeInterface $expiresAt): ?string
    {
        $base = $this->url($context);

        return $base === null ? null : $base.(str_contains($base, '?') ? '&' : '?').'exp='.$expiresAt->getTimestamp();
    }
}
```

## Error codes

All attachment, validation, scanning, and conversion errors map to typed exceptions and RFC 9457
problem definitions (`urn:packman:problem:media.*`):

| Error code | Exception / Cause |
|------------|-------------------|
| `media_attachment_not_found` | `AttachmentNotFoundException` — attachment ID does not exist in the current scope. |
| `media_invalid_collection` | `MediaCollectionConstraintException` — invalid or undeclared collection name (when `strict_collections` is `true`). |
| `media_mime_type_not_allowed` | `MediaCollectionConstraintException` — sniffed magic-byte MIME type is not in the collection allowlist. |
| `media_file_too_large` | `MediaCollectionConstraintException` — file exceeds the collection or global `default_max_file_size` limit. |
| `media_collection_limit_exceeded` | `MediaCollectionConstraintException` — attaching would exceed `maxFiles()`. |
| `media_infected_content` | `InfectedMediaException` — `ContentScanner` flagged the upload as infected. |
| `media_conversion_failed` | `MediaConversionException` — decoding, encoding, source limit, or driver failure during conversion generation. |

See [Error codes](/reference/errors) for full HTTP status and translation details.
