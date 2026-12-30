# Vaulter · Media (`axiomasoft/vaulter-media`)

Content-addressed blob storage layer (CAS) and strictly typed model attachment DX for Vaulter (`axiomasoft/vaulter-media`): SHA-256 deduplication, race-free staging/commit promotion, pin references, two-phase garbage collection, scrubbing, named collections, image conversions, responsive `srcset` sets, and security-aware URL resolution on top of `axiomasoft/vaulter-core` and `axiomasoft/packman`.

## What It Owns

- **Configuration:** `config/vaulter-media.php` (`MediaOptions`, `AttachmentsOptions`, `ConversionsOptions`, `UrlsOptions`, validated by `OptionsFactory`)
- **Plugin Manifest:** `MediaModule` (`vaulter.media` `ExtensionPlugin` with `WithCapabilities`, `WithConfiguration`, `WithDiagnostics`, `WithSchema`, `WithSlots`)
- **Schema & Migrations:** `v_blobs`, `v_blob_references`, `v_media_attachments`, `v_media_conversions` (`MediaSchemaSets`, `VaulterMigration`)
- **Attachments & Collections:** `HasMedia`, `InteractsWithMedia`, `Media` facade (`MediaLibrary`), `MediaCollectionRegistry`, `MediaCollectionDefinition`, `MediaAttachmentBuilder`, `MediaBlobBuilder`, `SyncAttachmentItem`, `MimeTypeInspector`
- **Conversions & Responsive Images:** `ConversionSpec`, `ConversionFit`, `ImageFormat`, `MediaConversionRegistry`, `GdConversionDriver`, `NullConversionDriver`, `GenerateAttachmentConversionsJob`, `ResponsiveImageSet`
- **URL Resolution & Asset Browser:** `MediaUrlResolver`, `DefaultMediaUrlResolver`, `AssetQuery`, `FocalPoint`, `MediaInput`, immutable snapshots (`MediaAttachmentSnapshot`, `MediaConversionSnapshot`, `MediaAssetSnapshot`, `MediaUrlContext`)
- **Diagnostics & Errors:** `BlobPinsCheck`, `BlobIntegrityCheck`, `MediaErrorCode`, `MediaProblemDefinitions` (`urn:packman:problem:media.*`)
- **Contracts:** `BlobStore`, `ContentStore`, `StorageDriver`, `ContentScanner`, `BlobPins`, `MediaLibrary`, `MediaUrlResolver`, `ConversionDriver`, `HasMedia`

## Quick Example

```php
use Vaulter\Media\Facades\Media;
use Vaulter\Media\ValueObjects\Attachments\FocalPoint;
use Vaulter\Media\ValueObjects\Attachments\MediaInput;

$cover = $product
    ->attachMedia(MediaInput::fromUploadedFile($request->file('cover')))
    ->toCollection('cover')
    ->withFocalPoint(new FocalPoint(0.5, 0.3))
    ->save();

$thumbUrl = $product->firstMediaUrl('cover', 'thumb');
$srcset = $product->firstMediaSrcset('cover', 'hero');
```

See [the Media collections & conversions guide](../../docs/guides/media-collections.md) for full documentation and examples.

## Contracts

- Public PHP API snapshot: [`resources/contracts/php-api.json`](resources/contracts/php-api.json)
- Error catalog: [`resources/contracts/error-codes.json`](resources/contracts/error-codes.json)
- Configuration JSON schema: [`resources/schemas/config.schema.json`](resources/schemas/config.schema.json)
