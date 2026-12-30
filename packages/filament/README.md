# axiomasoft/vaulter-filament

Filament 5 administration and CAS-backed form components for Vaulter drives, nodes, grants, share links, activity, and media attachments.
PHP 8.4+ and Laravel 13 are required. This is the only Vaulter package that depends on Filament.

```sh
composer require axiomasoft/vaulter-filament
```

## Admin Panel Plugin

Register `Vaulter\Filament\VaulterPlugin::make()` in your Filament panel's `plugins()` list.
The plugin implements Packman's `FilamentPanelPlugin`; resources use its shared authorization
hooks. Resource access requires an authenticated authorizable actor. Hosts can define Laravel
Gate abilities such as `vaulter.drive.view_any` to restrict entry. Drive handles separately
filter every listed snapshot and authorize each mutation against the acting user.

Configuration lives in `vaulter-filament.php`: `navigation_group` and the `resources` map
(`drive`, `node`, `grant`, `share`, `activity`). `FilamentOptions::fromArray()` produces an
immutable snapshot and rejects unknown keys. The package module can be disabled through
`vaulter.modules.filament`; its runtime bindings and hooks then remain inactive.

## Form Components

Use `VaulterFileUpload` and `VaulterMediaPicker` inside any Filament 5 form to upload, reorder,
edit metadata, set focal points, and reuse existing tenant CAS blobs via zero-copy selection:

```php
use Vaulter\Filament\Forms\Components\VaulterFileUpload;
use Vaulter\Filament\Forms\Components\VaulterMediaPicker;

VaulterFileUpload::make('cover')
    ->collection('cover')
    ->previewConversion('thumb')
    ->focalPoint();

VaulterMediaPicker::make('gallery')
    ->collection('gallery')
    ->multiple()
    ->reorderable()
    ->focalPoint();
```

Both components auto-inherit `singleFile()`, `maxFiles()`, `acceptedMimeTypes()`, and
`maxFileSize()` from `HasMedia::registerMediaCollections()`, and also support `standalone()`
blob-ID persistence without `HasMedia`.

See [the Filament guide](../../docs/guides/filament.md),
[the Media collections & conversions guide](../../docs/guides/media-collections.md), and
[the migration decision](../../docs/adr/0039-native-packman-extensions.md).
