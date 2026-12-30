@php
    $items = $getMediaItems();
    $isMultiple = $isMultiple();
    $isReorderable = $isReorderable();
    $isDeletable = $isDeletable();
    $hasFocalPoint = $hasFocalPoint();
    $isDisabled = $isDisabled();
    $canAddMore = $canAddMore();
    $uploadAction = $getAction('upload');
    $browseLibraryAction = $getAction('browseLibrary');
    $removeItemAction = $getAction('removeItem');
    $moveUpAction = $getAction('moveUp');
    $moveDownAction = $getAction('moveDown');
    $editItemAction = $getAction('editItem');
    $componentKey = $getKey();
@endphp

<x-dynamic-component :component="$getFieldWrapperView()" :field="$field">
    <div
        class="vaulter-media-field space-y-3"
        data-vaulter-collection="{{ $getCollection() }}"
        data-vaulter-multiple="{{ $isMultiple ? 'true' : 'false' }}"
    >
        @if ($canAddMore)
            <div class="flex flex-wrap items-center gap-2">
                @if ($uploadAction?->isVisible())
                    {{ $uploadAction }}
                @endif

                @if ($browseLibraryAction?->isVisible())
                    {{ $browseLibraryAction }}
                @endif
            </div>
        @endif

        @if ($items === [])
            <div class="rounded-lg border border-dashed border-gray-300 px-4 py-6 text-center text-sm text-gray-500 dark:border-white/15 dark:text-gray-400">
                No media attached yet.
            </div>
        @else
            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
                @foreach ($items as $index => $item)
                    @php
                        $itemKey = (string) ($item['key'] ?? '');
                        $mimeType = (string) ($item['mime_type'] ?? 'application/octet-stream');
                        $isImage = str_starts_with($mimeType, 'image/');
                        $previewUrl = $item['preview_url'] ?? $item['url'] ?? null;
                        $focalX = is_numeric($item['focal_x'] ?? null) ? (float) $item['focal_x'] : 0.5;
                        $focalY = is_numeric($item['focal_y'] ?? null) ? (float) $item['focal_y'] : 0.5;
                        $objectPosition = sprintf('%.1f%% %.1f%%', $focalX * 100.0, $focalY * 100.0);
                    @endphp

                    <div
                        wire:key="{{ $componentKey }}.item.{{ $itemKey }}"
                        class="flex flex-col overflow-hidden rounded-lg border border-gray-200 bg-white shadow-xs dark:border-white/10 dark:bg-gray-900"
                    >
                        <div
                            class="relative flex aspect-video items-center justify-center overflow-hidden bg-gray-100 dark:bg-gray-800"
                            @if ($isImage && $hasFocalPoint && !$isDisabled)
                                x-data="{
                                    pickFocal(event) {
                                        const rect = event.currentTarget.getBoundingClientRect();
                                        if (rect.width <= 0 || rect.height <= 0) return;
                                        const x = Math.min(1, Math.max(0, (event.clientX - rect.left) / rect.width));
                                        const y = Math.min(1, Math.max(0, (event.clientY - rect.top) / rect.height));
                                        $wire.mountAction('setFocalPoint', {
                                            key: @js($itemKey),
                                            x: Number(x.toFixed(4)),
                                            y: Number(y.toFixed(4)),
                                        }, { schemaComponent: @js($componentKey) });
                                    }
                                }"
                                x-on:click="pickFocal($event)"
                                title="Click to set focal point"
                            @endif
                        >
                            @if ($isImage && is_string($previewUrl) && $previewUrl !== '')
                                <img
                                    src="{{ $previewUrl }}"
                                    alt="{{ (string) ($item['custom_properties']['alt'] ?? $item['name'] ?? '') }}"
                                    class="h-full w-full object-cover"
                                    style="object-position: {{ $objectPosition }}"
                                />
                                @if ($hasFocalPoint)
                                    <span
                                        class="pointer-events-none absolute h-3.5 w-3.5 -translate-x-1/2 -translate-y-1/2 rounded-full border-2 border-white bg-primary-600 shadow-sm"
                                        style="left: {{ sprintf('%.1f%%', $focalX * 100.0) }}; top: {{ sprintf('%.1f%%', $focalY * 100.0) }};"
                                    ></span>
                                @endif
                            @else
                                <div class="px-3 text-center text-xs font-medium text-gray-500 dark:text-gray-400">
                                    {{ $mimeType }}
                                </div>
                            @endif
                        </div>

                        <div class="flex flex-1 flex-col justify-between gap-2 p-3">
                            <div class="min-w-0">
                                <div class="truncate text-sm font-medium text-gray-900 dark:text-white" title="{{ (string) ($item['name'] ?? '') }}">
                                    {{ (string) ($item['name'] ?? $item['file_name'] ?? '') }}
                                </div>
                                <div class="mt-0.5 truncate text-xs text-gray-500 dark:text-gray-400">
                                    {{ $formatFileSize((int) ($item['size_bytes'] ?? 0)) }}
                                    @if (is_int($item['width'] ?? null) && is_int($item['height'] ?? null))
                                        · {{ $item['width'] }}×{{ $item['height'] }}
                                    @endif
                                </div>
                            </div>

                            <div class="flex items-center justify-end gap-1 border-t border-gray-100 pt-2 dark:border-white/5">
                                @if ($isReorderable && !$isDisabled && count($items) > 1)
                                    @if ($index > 0 && $moveUpAction?->isVisible())
                                        {{ $moveUpAction(['key' => $itemKey]) }}
                                    @endif
                                    @if ($index < count($items) - 1 && $moveDownAction?->isVisible())
                                        {{ $moveDownAction(['key' => $itemKey]) }}
                                    @endif
                                @endif

                                @if ($editItemAction?->isVisible())
                                    {{ $editItemAction(['key' => $itemKey]) }}
                                @endif

                                @if ($isDeletable && $removeItemAction?->isVisible())
                                    {{ $removeItemAction(['key' => $itemKey]) }}
                                @endif
                            </div>
                        </div>
                    </div>
                @endforeach
            </div>
        @endif
    </div>
</x-dynamic-component>
