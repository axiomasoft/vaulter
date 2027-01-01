<?php

declare(strict_types=1);

namespace Vaulter\Filament\Forms\Components;

use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\Size;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;
use Packman\Attributes\Api;
use ReflectionClass;
use Throwable;
use Vaulter\Configuration\TenancyOptions;
use Vaulter\Contracts\Tenancy\TenantResolver;
use Vaulter\Exceptions\VaulterException;
use Vaulter\Filament\Support\MediaFieldState;
use Vaulter\Media\Attachments\MediaCollectionDefinition;
use Vaulter\Media\Attachments\SyncAttachmentItem;
use Vaulter\Media\Contracts\Attachments\HasMedia;
use Vaulter\Media\Facades\Media;
use Vaulter\Media\ValueObjects\Attachments\AssetQuery;
use Vaulter\Media\ValueObjects\Attachments\FocalPoint;

/**
 * Filament 5 form field backed by Vaulter CAS ({@see Media}), supporting single/multiple
 * named model collections, gallery reordering, preview conversions, focal-point picking,
 * optional tenant asset library reuse, and standalone blob-ID persistence.
 *
 * @phpstan-import-type MediaItem from MediaFieldState
 */
#[Api(since: '1.0')]
class VaulterFileUpload extends Field
{
    private const array DEFAULT_IMAGE_MIMES = [
        'image/jpeg',
        'image/png',
        'image/webp',
        'image/gif',
        'image/avif',
    ];

    protected string $view = 'vaulter-filament::forms.components.vaulter-media-picker';

    /** @var string|(Closure(mixed...): (string|null))|null */
    protected string|Closure|null $collectionName = null;

    /** @var bool|(Closure(mixed...): bool) */
    protected bool|Closure $isStandalone = false;

    /** @var bool|(Closure(mixed...): bool)|null */
    protected bool|Closure|null $isMultiple = null;

    /** @var bool|(Closure(mixed...): bool)|null */
    protected bool|Closure|null $isReorderable = null;

    /** @var bool|(Closure(mixed...): bool) */
    protected bool|Closure $isImageOnly = false;

    /** @var list<string>|(Closure(mixed...): (list<string>|null))|null */
    protected array|Closure|null $acceptedMimeTypes = null;

    /** @var int|(Closure(mixed...): (int|null))|null */
    protected int|Closure|null $maxFileSizeBytes = null;

    /** @var int|(Closure(mixed...): (int|null))|null */
    protected int|Closure|null $maxFiles = null;

    /** @var string|(Closure(mixed...): (string|null))|null */
    protected string|Closure|null $previewConversion = null;

    /** @var bool|(Closure(mixed...): bool) */
    protected bool|Closure $hasFocalPoint = false;

    /** @var string|(Closure(mixed...): (string|null))|null */
    protected string|Closure|null $diskName = null;

    /** @var bool|(Closure(mixed...): bool) */
    protected bool|Closure $allowLibraryPicker = false;

    /** @var int|(Closure(mixed...): int) */
    protected int|Closure $libraryPageSize = 24;

    /** @var bool|(Closure(mixed...): bool) */
    protected bool|Closure $isDeletable = true;

    private bool $validatedForCreation = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->default([]);

        $this->dehydrated(static fn (self $component): bool => $component->isStandalone());

        $this->loadStateFromRelationshipsUsing(static function (self $component, ?Model $record): void {
            if ($component->isStandalone() || !$record instanceof Model || !$record->exists) {
                return;
            }

            $snapshots = Media::list($record, $component->getCollection());
            $component->state($component->signItems(MediaFieldState::fromSnapshots($snapshots, $component->getPreviewConversion())));
        });

        $this->afterStateHydrated(static function (self $component, mixed $state, ?Model $record): void {
            if ($component->isStandalone()) {
                $allowed = $component->persistedBlobIds();
                $items = [];
                foreach (MediaFieldState::normalizeItems($state) as $item) {
                    if (in_array($item['blob_id'], $allowed, true)) {
                        array_push($items, ...$component->signItems(MediaFieldState::fromStandaloneValue($item['blob_id'])));
                    } else {
                        $items[] = $item;
                    }
                }
                $component->state($items);

                return;
            }

            if (($state === null || $state === []) && $record instanceof Model && $record->exists) {
                $snapshots = Media::list($record, $component->getCollection());
                $component->state($component->signItems(MediaFieldState::fromSnapshots($snapshots, $component->getPreviewConversion())));

                return;
            }

            if ($state === null) {
                $component->state([]);

                return;
            }

            if (!($state instanceof UploadedFile)) {
                $component->state(MediaFieldState::normalizeItems($state));
            }
        });

        $this->dehydrateStateUsing(static function (self $component, mixed $state): string|array|null {
            return MediaFieldState::dehydrateStandalone(
                rawState: $state,
                multiple: $component->isMultiple(),
                collection: $component->getCollection(),
                acceptedMimeTypes: $component->getAcceptedMimeTypes(),
                maxFileSizeBytes: $component->getMaxFileSize(),
                disk: $component->getDiskName(),
                statePath: $component->getStatePath(),
                referenceScope: $component->referenceScope(),
                allowedBlobIds: $component->persistedBlobIds(),
                requireSignedRef: true,
                maxFiles: $component->getMaxFiles(),
            );
        });

        $this->saveRelationshipsUsing(static function (self $component, ?Model $record): void {
            if ($component->isStandalone() || !$record instanceof Model || !$record->exists) {
                return;
            }

            // A create form acquires its key after validation, before relationship sync.
            $creating = $component->validatedForCreation && $record->wasRecentlyCreated;
            $component->validatedForCreation = false;
            $items = $component->checkedItems($component->getRawState(), $creating);
            $synced = Media::syncCollection($record, $component->getCollection(), $items);
            $component->state($component->signItems(MediaFieldState::fromSnapshots($synced, $component->getPreviewConversion())));
        });

        $this->rule(static function (self $component): Closure {
            return static function (string $attribute, mixed $value, Closure $fail) use ($component): void {
                try {
                    $component->checkedItems($value);
                    $record = $component->getRecord();
                    $component->validatedForCreation = !$record instanceof Model || !$record->exists;
                } catch (ValidationException $exception) {
                    $fail($exception->getMessage());
                }
            };
        });
    }

    private function referenceScope(bool $creating = false): string
    {
        $tenant = app(TenancyOptions::class)->enabled ? app(TenantResolver::class)->current() : null;

        $record = $this->getRecord();

        return json_encode([
            $tenant,
            auth()->id() ?? 'guest:'.Session::getId(),
            $this->getLivewire()::class,
            !$creating && $record instanceof Model && $record->exists ? [$record::class, $record->getKey()] : 'new',
            $this->getCollection(),
        ], JSON_THROW_ON_ERROR);
    }

    /**
     * @param  list<MediaItem> $items
     * @return list<MediaItem>
     */
    private function signItems(array $items): array
    {
        foreach ($items as $index => $item) {
            if ($item['blob_id'] !== null) {
                $items[$index]['blob_ref'] = MediaFieldState::issueBlobRef($item['blob_id'], (string) $this->getStatePath(), $this->referenceScope());
            }
        }

        return $items;
    }

    /** @return array<int|string, string> */
    private function persistedBlobIds(): array
    {
        $record = $this->getRecord();
        if (!$record instanceof Model || !$record->exists) {
            return [];
        }

        $ids = [];
        if ($this->isStandalone()) {
            foreach ((array) $record->getOriginal($this->getName()) as $id) {
                if (is_string($id) || is_int($id)) {
                    $ids[] = (string) $id;
                }
            }
        } else {
            foreach (Media::list($record, $this->getCollection()) as $attachment) {
                $ids['att:'.$attachment->id] = $attachment->blobId;
            }
        }

        return $ids;
    }

    /** @return list<SyncAttachmentItem> */
    private function checkedItems(mixed $state, bool $creating = false): array
    {
        return MediaFieldState::toSyncItems(
            $state,
            $this->isMultiple(),
            statePath: $this->getStatePath(),
            referenceScope: $this->referenceScope($creating),
            maxFiles: $this->getMaxFiles(),
            allowedBlobIds: $this->persistedBlobIds(),
            requireSignedRef: true,
            acceptedMimeTypes: $this->getAcceptedMimeTypes(),
            maxFileSizeBytes: $this->getMaxFileSize(),
        );
    }

    /**
     * Bind this field to a named media collection on the record (defaults to the field name).
     *
     * @param string|(Closure(mixed...): (string|null)) $collection
     */
    public function collection(string|Closure $collection): static
    {
        $this->collectionName = $collection;

        return $this;
    }

    /**
     * Persist the selected CAS blob ID (`?string` or `list<string>`) directly onto the form attribute.
     *
     * @param bool|(Closure(mixed...): bool) $condition
     */
    public function standalone(bool|Closure $condition = true): static
    {
        $this->isStandalone = $condition;

        return $this;
    }

    /**
     * Allow multiple files in this field (auto-inherited from `HasMedia` collection when unset).
     *
     * @param bool|(Closure(mixed...): bool) $condition
     */
    public function multiple(bool|Closure $condition = true): static
    {
        $this->isMultiple = $condition;

        return $this;
    }

    /** Force single-file selection mode. */
    public function single(): static
    {
        $this->isMultiple = false;

        return $this;
    }

    /**
     * Enable or disable ordering controls (defaults to enabled when multiple).
     *
     * @param bool|(Closure(mixed...): bool) $condition
     */
    public function reorderable(bool|Closure $condition = true): static
    {
        $this->isReorderable = $condition;

        return $this;
    }

    /**
     * Restrict uploads and library picker results to raster images.
     *
     * @param bool|(Closure(mixed...): bool) $condition
     */
    public function image(bool|Closure $condition = true): static
    {
        $this->isImageOnly = $condition;

        return $this;
    }

    /**
     * Restrict allowed MIME types (exact or `type/*`). Overrides the collection definition when set.
     *
     * @param list<string>|(Closure(mixed...): (list<string>|null))|null $mimeTypes
     */
    public function acceptedMimeTypes(array|Closure|null $mimeTypes): static
    {
        $this->acceptedMimeTypes = $mimeTypes;

        return $this;
    }

    /**
     * Restrict maximum upload size in bytes. Overrides the collection definition when set.
     *
     * @param int|(Closure(mixed...): (int|null))|null $bytes
     */
    public function maxFileSize(int|Closure|null $bytes): static
    {
        $this->maxFileSizeBytes = $bytes;

        return $this;
    }

    /**
     * Restrict maximum number of files. Overrides the collection definition when set.
     *
     * @param int|(Closure(mixed...): (int|null))|null $max
     */
    public function maxFiles(int|Closure|null $max): static
    {
        $this->maxFiles = $max;

        return $this;
    }

    /**
     * Named conversion to display in preview thumbnails (falls back to original URL).
     *
     * @param string|(Closure(mixed...): (string|null))|null $conversion
     */
    public function previewConversion(string|Closure|null $conversion): static
    {
        $this->previewConversion = $conversion;

        return $this;
    }

    /**
     * Enable interactive focal-point selection on image previews.
     *
     * @param bool|(Closure(mixed...): bool) $condition
     */
    public function focalPoint(bool|Closure $condition = true): static
    {
        $this->hasFocalPoint = $condition;

        return $this;
    }

    /**
     * Override the CAS Flysystem disk used when uploading new files.
     *
     * @param string|(Closure(mixed...): (string|null))|null $disk
     */
    public function disk(string|Closure|null $disk): static
    {
        $this->diskName = $disk;

        return $this;
    }

    /**
     * Show or hide the "Choose from Library" zero-copy asset picker modal.
     *
     * @param bool|(Closure(mixed...): bool) $condition
     */
    public function allowLibraryPicker(bool|Closure $condition = true): static
    {
        $this->allowLibraryPicker = $condition;

        return $this;
    }

    /**
     * Number of tenant library assets fetched per search page inside the picker modal.
     *
     * @param int|(Closure(mixed...): int) $limit
     */
    public function libraryPageSize(int|Closure $limit): static
    {
        $this->libraryPageSize = $limit;

        return $this;
    }

    /**
     * Control whether attached items can be removed from the field.
     *
     * @param bool|(Closure(mixed...): bool) $condition
     */
    public function deletable(bool|Closure $condition = true): static
    {
        $this->isDeletable = $condition;

        return $this;
    }

    public function getCollection(): string
    {
        $evaluated = $this->evaluate($this->collectionName);

        return is_string($evaluated) && trim($evaluated) !== '' ? trim($evaluated) : $this->getName();
    }

    public function isStandalone(): bool
    {
        return $this->evaluate($this->isStandalone);
    }

    public function isMultiple(): bool
    {
        if ($this->isMultiple !== null) {
            return $this->evaluate($this->isMultiple);
        }

        $definition = $this->resolveCollectionDefinition();
        if ($definition !== null) {
            return !$definition->isSingleFile();
        }

        return false;
    }

    public function isReorderable(): bool
    {
        if (!$this->isMultiple()) {
            return false;
        }

        if ($this->isReorderable !== null) {
            return $this->evaluate($this->isReorderable);
        }

        return true;
    }

    public function isDeletable(): bool
    {
        return $this->evaluate($this->isDeletable) && !$this->isDisabled();
    }

    public function hasFocalPoint(): bool
    {
        return $this->evaluate($this->hasFocalPoint);
    }

    public function allowsLibraryPicker(): bool
    {
        return $this->evaluate($this->allowLibraryPicker);
    }

    public function isImageOnly(): bool
    {
        return $this->evaluate($this->isImageOnly);
    }

    /** @return list<string> */
    public function getAcceptedMimeTypes(): array
    {
        $evaluated = $this->evaluate($this->acceptedMimeTypes);
        if (is_array($evaluated)) {
            $result = [];
            foreach ($evaluated as $mime) {
                $trimmed = trim($mime);
                if ($trimmed !== '') {
                    $result[] = $trimmed;
                }
            }

            return $result;
        }

        $definition = $this->resolveCollectionDefinition();
        if ($definition !== null && $definition->acceptedMimeTypes() !== []) {
            return $definition->acceptedMimeTypes();
        }

        return $this->isImageOnly() ? self::DEFAULT_IMAGE_MIMES : [];
    }

    public function getMaxFileSize(): ?int
    {
        $evaluated = $this->evaluate($this->maxFileSizeBytes);
        if (is_int($evaluated) && $evaluated > 0) {
            return $evaluated;
        }

        return $this->resolveCollectionDefinition()?->maxFileSizeBytes();
    }

    public function getMaxFiles(): ?int
    {
        if (!$this->isMultiple()) {
            return 1;
        }

        $evaluated = $this->evaluate($this->maxFiles);
        if (is_int($evaluated) && $evaluated > 0) {
            return $evaluated;
        }

        return $this->resolveCollectionDefinition()?->maxFilesLimit();
    }

    public function getPreviewConversion(): ?string
    {
        $evaluated = $this->evaluate($this->previewConversion);

        return is_string($evaluated) && trim($evaluated) !== '' ? trim($evaluated) : null;
    }

    public function getDiskName(): ?string
    {
        $evaluated = $this->evaluate($this->diskName);
        if (is_string($evaluated) && trim($evaluated) !== '') {
            return trim($evaluated);
        }

        return $this->resolveCollectionDefinition()?->diskName();
    }

    public function getLibraryPageSize(): int
    {
        return max(1, min($this->evaluate($this->libraryPageSize), 100));
    }

    /**
     * Normalized UI items for Blade rendering.
     *
     * @return list<array<string, mixed>>
     */
    public function getMediaItems(): array
    {
        return MediaFieldState::normalizeItems($this->getState());
    }

    public function canAddMore(): bool
    {
        if ($this->isDisabled()) {
            return false;
        }

        if (!$this->isMultiple()) {
            return true;
        }

        $max = $this->getMaxFiles();

        return $max === null || count($this->getMediaItems()) < $max;
    }

    public function formatFileSize(int $bytes): string
    {
        return MediaFieldState::humanSize($bytes);
    }

    /**
     * @return array<Action>
     */
    public function getDefaultActions(): array
    {
        return [
            ...parent::getDefaultActions(),
            $this->makeUploadAction(),
            $this->makeBrowseLibraryAction(),
            $this->makeRemoveItemAction(),
            $this->makeMoveUpAction(),
            $this->makeMoveDownAction(),
            $this->makeReorderAction(),
            $this->makeSetFocalPointAction(),
            $this->makeEditItemAction(),
        ];
    }

    protected function makeUploadAction(): Action
    {
        return Action::make('upload')
            ->label('Upload')
            ->icon('heroicon-o-arrow-up-tray')
            ->size(Size::Small)
            ->color('primary')
            ->modalHeading('Upload media')
            ->modalSubmitActionLabel('Attach')
            ->visible(static fn (self $component): bool => $component->canAddMore())
            ->schema(static function (self $component): array {
                $upload = FileUpload::make('files')
                    ->label($component->isMultiple() ? 'Files' : 'File')
                    ->storeFiles(false)
                    ->multiple($component->isMultiple())
                    ->required();

                $mimes = $component->getAcceptedMimeTypes();
                if ($mimes !== []) {
                    $upload->acceptedFileTypes($mimes);
                }

                $maxBytes = $component->getMaxFileSize();
                if ($maxBytes !== null) {
                    $upload->maxSize(max(1, (int) ceil($maxBytes / 1024)));
                }

                $maxFiles = $component->getMaxFiles();
                if ($component->isMultiple() && $maxFiles !== null) {
                    $remaining = max(1, $maxFiles - count($component->getMediaItems()));
                    $upload->maxFiles($remaining);
                }

                return [$upload];
            })
            ->action(static function (array $data, self $component): void {
                $rawFiles = $data['files'] ?? [];
                $files = $rawFiles instanceof UploadedFile
                    ? [$rawFiles]
                    : (is_array($rawFiles) ? array_values($rawFiles) : []);

                $current = MediaFieldState::normalizeItems($component->getState());
                $added = [];

                foreach ($files as $file) {
                    if (!$file instanceof UploadedFile) {
                        continue;
                    }

                    try {
                        $added[] = MediaFieldState::uploadFileToItem(
                            file: $file,
                            collection: $component->getCollection(),
                            acceptedMimeTypes: $component->getAcceptedMimeTypes(),
                            maxFileSizeBytes: $component->getMaxFileSize(),
                            disk: $component->getDiskName(),
                        );
                    } catch (VaulterException $exception) {
                        Notification::make()
                            ->title('Upload rejected')
                            ->body($exception->getMessage())
                            ->danger()
                            ->send();

                        return;
                    }
                }

                if ($added === []) {
                    return;
                }

                $added = $component->signItems($added);
                $next = $component->isMultiple()
                    ? [...$current, ...$added]
                    : [array_last($added)];

                $max = $component->getMaxFiles();
                if ($max !== null && count($next) > $max) {
                    $next = array_slice($next, 0, $max);
                }

                $component->state($next);
                $component->callAfterStateUpdated();
            });
    }

    protected function makeBrowseLibraryAction(): Action
    {
        return Action::make('browseLibrary')
            ->label('Choose from library')
            ->icon('heroicon-o-photo')
            ->size(Size::Small)
            ->color('gray')
            ->modalHeading('Media library')
            ->modalDescription('Reuse an already uploaded asset without duplicating its stored bytes.')
            ->modalSubmitActionLabel('Attach selected')
            ->visible(static fn (self $component): bool => $component->allowsLibraryPicker() && $component->canAddMore())
            ->schema(static function (self $component): array {
                $search = TextInput::make('search')
                    ->label('Search assets')
                    ->placeholder('Filter by name or filename...')
                    ->live(debounce: 250);

                $optionsResolver = static function (Get $get) use ($component): array {
                    $rawSearch = $get('search');
                    $query = new AssetQuery(
                        search: is_string($rawSearch) && trim($rawSearch) !== '' ? trim($rawSearch) : null,
                        mimeTypes: $component->getAcceptedMimeTypes(),
                        perPage: $component->getLibraryPageSize(),
                    );
                    $page = Media::browseAssets($query);
                    $options = [];
                    foreach ($page->items as $asset) {
                        $options[$asset->blobId] = $asset->name !== '' ? $asset->name : $asset->fileName;
                    }

                    return $options;
                };

                $descriptionsResolver = static function (Get $get) use ($component): array {
                    $rawSearch = $get('search');
                    $query = new AssetQuery(
                        search: is_string($rawSearch) && trim($rawSearch) !== '' ? trim($rawSearch) : null,
                        mimeTypes: $component->getAcceptedMimeTypes(),
                        perPage: $component->getLibraryPageSize(),
                    );
                    $page = Media::browseAssets($query);
                    $descriptions = [];
                    foreach ($page->items as $asset) {
                        $parts = [$asset->fileName, $asset->mimeType, MediaFieldState::humanSize($asset->sizeBytes)];
                        if ($asset->width !== null && $asset->height !== null) {
                            $parts[] = $asset->width.'×'.$asset->height;
                        }
                        $descriptions[$asset->blobId] = implode(' · ', $parts);
                    }

                    return $descriptions;
                };

                $selector = $component->isMultiple()
                    ? CheckboxList::make('blob_ids')
                        ->label('Assets')
                        ->options($optionsResolver)
                        ->descriptions($descriptionsResolver)
                        ->required()
                    : Radio::make('blob_id')
                        ->label('Asset')
                        ->options($optionsResolver)
                        ->descriptions($descriptionsResolver)
                        ->required();

                return [$search, $selector];
            })
            ->action(static function (array $data, self $component): void {
                if (!$component->allowsLibraryPicker()) {
                    return;
                }

                $selectedIds = [];
                if ($component->isMultiple()) {
                    $raw = $data['blob_ids'] ?? [];
                    if (is_array($raw)) {
                        foreach ($raw as $id) {
                            if (is_string($id) || is_int($id)) {
                                $selectedIds[] = (string) $id;
                            }
                        }
                    }
                } else {
                    $single = $data['blob_id'] ?? null;
                    if (is_string($single) || is_int($single)) {
                        $selectedIds[] = (string) $single;
                    }
                }

                if ($selectedIds === []) {
                    return;
                }

                $current = MediaFieldState::normalizeItems($component->getState());
                $picked = [];
                foreach ($selectedIds as $blobId) {
                    $asset = Media::assetForBlob($blobId);
                    if ($asset !== null) {
                        $picked[] = MediaFieldState::fromAsset($asset);
                    }
                }

                if ($picked === []) {
                    return;
                }

                $picked = $component->signItems($picked);
                $next = $component->isMultiple()
                    ? [...$current, ...$picked]
                    : [array_last($picked)];

                $max = $component->getMaxFiles();
                if ($max !== null && count($next) > $max) {
                    $next = array_slice($next, 0, $max);
                }

                $component->state($next);
                $component->callAfterStateUpdated();
            });
    }

    protected function makeRemoveItemAction(): Action
    {
        return Action::make('removeItem')
            ->label('Remove')
            ->icon('heroicon-o-trash')
            ->iconButton()
            ->size(Size::Small)
            ->color('danger')
            ->visible(static fn (self $component): bool => $component->isDeletable())
            ->action(static function (array $arguments, self $component): void {
                $key = $arguments['key'] ?? null;
                if (!is_string($key) || $key === '') {
                    return;
                }

                $items = MediaFieldState::normalizeItems($component->getState());
                $component->state(MediaFieldState::removeByKey($items, $key));
                $component->callAfterStateUpdated();
            });
    }

    protected function makeMoveUpAction(): Action
    {
        return Action::make('moveUp')
            ->label('Move up')
            ->icon('heroicon-o-arrow-up')
            ->iconButton()
            ->size(Size::Small)
            ->color('gray')
            ->visible(static fn (self $component): bool => $component->isReorderable() && !$component->isDisabled())
            ->action(static function (array $arguments, self $component): void {
                $key = $arguments['key'] ?? null;
                if (!is_string($key) || $key === '') {
                    return;
                }

                $items = MediaFieldState::normalizeItems($component->getState());
                $component->state(MediaFieldState::shiftByKey($items, $key, -1));
                $component->callAfterStateUpdated();
            });
    }

    protected function makeMoveDownAction(): Action
    {
        return Action::make('moveDown')
            ->label('Move down')
            ->icon('heroicon-o-arrow-down')
            ->iconButton()
            ->size(Size::Small)
            ->color('gray')
            ->visible(static fn (self $component): bool => $component->isReorderable() && !$component->isDisabled())
            ->action(static function (array $arguments, self $component): void {
                $key = $arguments['key'] ?? null;
                if (!is_string($key) || $key === '') {
                    return;
                }

                $items = MediaFieldState::normalizeItems($component->getState());
                $component->state(MediaFieldState::shiftByKey($items, $key, 1));
                $component->callAfterStateUpdated();
            });
    }

    protected function makeReorderAction(): Action
    {
        return Action::make('reorderItems')
            ->label('Reorder')
            ->visible(static fn (self $component): bool => $component->isReorderable() && !$component->isDisabled())
            ->action(static function (array $arguments, self $component): void {
                $rawOrder = $arguments['order'] ?? [];
                if (!is_array($rawOrder)) {
                    return;
                }

                $keys = [];
                foreach ($rawOrder as $entry) {
                    if (is_string($entry) && $entry !== '') {
                        $keys[] = $entry;
                    }
                }

                $items = MediaFieldState::normalizeItems($component->getState());
                $component->state(MediaFieldState::reorderByKeys($items, $keys));
                $component->callAfterStateUpdated();
            });
    }

    protected function makeSetFocalPointAction(): Action
    {
        return Action::make('setFocalPoint')
            ->label('Set focal point')
            ->visible(static fn (self $component): bool => $component->hasFocalPoint() && !$component->isDisabled())
            ->action(static function (array $arguments, self $component): void {
                $key = $arguments['key'] ?? null;
                if (!is_string($key) || $key === '') {
                    return;
                }

                $rawX = $arguments['x'] ?? null;
                $rawY = $arguments['y'] ?? null;
                $focal = is_numeric($rawX) && is_numeric($rawY)
                    ? new FocalPoint(
                        x: min(1.0, max(0.0, (float) $rawX)),
                        y: min(1.0, max(0.0, (float) $rawY)),
                    )
                    : null;

                $items = MediaFieldState::normalizeItems($component->getState());
                $component->state(MediaFieldState::updateFocalPoint($items, $key, $focal));
                $component->callAfterStateUpdated();
            });
    }

    protected function makeEditItemAction(): Action
    {
        return Action::make('editItem')
            ->label('Edit details')
            ->icon('heroicon-o-pencil-square')
            ->iconButton()
            ->size(Size::Small)
            ->color('gray')
            ->modalHeading('Edit media details')
            ->visible(static fn (self $component): bool => !$component->isStandalone() && !$component->isDisabled())
            ->fillForm(static function (array $arguments, self $component): array {
                $key = $arguments['key'] ?? null;
                if (!is_string($key) || $key === '') {
                    return [];
                }

                foreach (MediaFieldState::normalizeItems($component->getState()) as $item) {
                    if ($item['key'] === $key) {
                        $alt = $item['custom_properties']['alt'] ?? null;

                        return [
                            'name' => $item['name'],
                            'alt' => is_string($alt) ? $alt : '',
                            'focal_x' => $item['focal_x'] !== null ? round($item['focal_x'] * 100, 1) : null,
                            'focal_y' => $item['focal_y'] !== null ? round($item['focal_y'] * 100, 1) : null,
                        ];
                    }
                }

                return [];
            })
            ->schema(static function (self $component): array {
                $fields = [
                    TextInput::make('name')
                        ->label('Title')
                        ->maxLength(255)
                        ->required(),
                    TextInput::make('alt')
                        ->label('Alternative text')
                        ->maxLength(500),
                ];

                if ($component->hasFocalPoint()) {
                    $fields[] = TextInput::make('focal_x')
                        ->label('Focal X (%)')
                        ->numeric()
                        ->minValue(0)
                        ->maxValue(100);
                    $fields[] = TextInput::make('focal_y')
                        ->label('Focal Y (%)')
                        ->numeric()
                        ->minValue(0)
                        ->maxValue(100);
                }

                return $fields;
            })
            ->action(static function (array $arguments, array $data, self $component): void {
                $key = $arguments['key'] ?? null;
                if (!is_string($key) || $key === '') {
                    return;
                }

                $name = isset($data['name']) && is_string($data['name']) ? $data['name'] : null;
                $alt = isset($data['alt']) && is_string($data['alt']) ? $data['alt'] : null;
                $focal = null;
                if ($component->hasFocalPoint() && isset($data['focal_x'], $data['focal_y']) && is_numeric($data['focal_x']) && is_numeric($data['focal_y'])) {
                    $focal = new FocalPoint(
                        x: min(1.0, max(0.0, ((float) $data['focal_x']) / 100.0)),
                        y: min(1.0, max(0.0, ((float) $data['focal_y']) / 100.0)),
                    );
                }

                $items = MediaFieldState::normalizeItems($component->getState());
                $component->state(MediaFieldState::updateItemMetadata($items, $key, $name, $alt, $focal));
                $component->callAfterStateUpdated();
            });
    }

    private function resolveCollectionDefinition(): ?MediaCollectionDefinition
    {
        if ($this->isStandalone()) {
            return null;
        }

        $record = $this->getRecord();
        if ($record instanceof Model) {
            return Media::collectionDefinition($record, $this->getCollection());
        }

        $modelClass = $this->getModel();
        if ($modelClass === null || !is_a($modelClass, HasMedia::class, true)) {
            return null;
        }

        try {
            /** @var Model&HasMedia $prototype */
            $prototype = (new ReflectionClass($modelClass))->newInstanceWithoutConstructor();

            return Media::collectionDefinition($prototype, $this->getCollection());
        } catch (Throwable) {
            return null;
        }
    }
}
