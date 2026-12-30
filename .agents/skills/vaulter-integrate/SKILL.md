---
name: vaulter-integrate
description: Integrate Vaulter packages (drive, media collections/conversions, documents, Filament 5 forms/admin, @vaulter/vue) into a host Laravel application without scanning monorepo internals or heavy generated files.
---

# Integrating Vaulter into a host app

## Where to go (and skip the rest)

| Goal | Read | Entry point |
| --- | --- | --- |
| Install & configure | `docs/getting-started/installation.md`, `docs/reference/config.md` | `composer require axiomasoft/vaulter-drive` (or `vaulter-media` standalone) |
| Folders, files, uploads, ACL, shares | `docs/reference/php-api.md`, `docs/guides/uploads.md`, `docs/guides/sharing.md` | `Vaulter::drive($owner)->actingAs($user)` |
| Model attachments, collections, conversions, responsive `srcset`, URLs | `docs/guides/media-collections.md` | `HasMedia` + `InteractsWithMedia`, `Vaulter\Media\Facades\Media` |
| Filament 5 admin panel OR upload/media picker fields | `docs/guides/filament.md` | `VaulterPlugin::make()`, `VaulterFileUpload`, `VaulterMediaPicker` |
| Vue 3 UI / typed API client | `docs/guides/vue.md` | `@vaulter/vue` |
| Documents, revisions, comments, export | `docs/guides/documents.md`, `docs/guides/comments.md`, `docs/guides/export.md` | `Vaulter::drive(...)->documents()` |
| REST API / error codes | `docs/reference/rest-api.md`, `docs/reference/errors.md` | RFC 9457 `urn:packman:problem:*` |

**Do NOT scan when integrating:**
- `packages/*/src/` internals unless debugging a specific method signature (prefer the guides above)
- `packages/*/tests/`, `tests/Repo/`
- `packages/core/tests/Fixtures/Schema/expected/**`, `surface.json`, `php-api.json`, `error-codes.json` (read only via targeted `grep`)
- `openapi/vaulter-v1.yaml` whole (search specific route/error code with `grep`)

## Quick mental model

1. **Drive vs Media:**
   - Use **`Vaulter::drive($owner)->actingAs($user)`** for ACL-protected folders/files/documents/sharing/activity.
   - Use **`Media` facade / `InteractsWithMedia`** for Eloquent model attachment slots (`cover`, `gallery`, `manuals`), CAS dedup, zero-copy `attachExistingBlob()`, focal-point conversions, and responsive `srcset` — works without `vaulter-drive`.
2. **Snapshots, never Eloquent leaks:** public read methods return immutable DTOs (`MediaAttachmentSnapshot`, `MediaConversionSnapshot`, `MediaAssetSnapshot`, `ResponsiveImageSet`, Drive snapshots).
3. **Filament 5 forms:** `VaulterFileUpload` and `VaulterMediaPicker` automatically inherit `singleFile()`, `maxFiles()`, `acceptsMimeTypes()`, and `maxFileSize()` from `HasMedia::registerMediaCollections()`. Use `->standalone()` to store `?string` / `list<string>` CAS blob IDs without `HasMedia`.
4. **Encrypted blobs & URLs:** `DefaultMediaUrlResolver` never returns direct object-store URLs for encrypted or non-intact blobs — configure `vaulter-media.urls.route_name` for signed downloads.
5. **Security:** MIME types are sniffed from magic bytes (`MimeTypeInspector`), uploads are scanned when `vaulter-media.attachments.scan_uploads` is `true`, and `delete_with_owner` releases `BlobPins` on permanent delete.

## Minimal snippets

```php
// Model attachment + conversion + responsive URL
$cover = $product
    ->attachMedia(MediaInput::fromUploadedFile($request->file('cover')))
    ->toCollection('cover')
    ->withFocalPoint(new FocalPoint(0.5, 0.3))
    ->save();

$thumbUrl = $product->firstMediaUrl('cover', 'thumb');
$srcset = $product->firstMediaSrcset('cover', 'hero');

// Filament 5 form picker
VaulterMediaPicker::make('gallery')
    ->collection('gallery')
    ->multiple()
    ->reorderable()
    ->previewConversion('thumb')
    ->focalPoint();
```

See `docs/guides/media-collections.md` and `docs/guides/filament.md` for full configuration and examples.
