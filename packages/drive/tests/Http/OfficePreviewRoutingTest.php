<?php

declare(strict_types=1);

use Vaulter\Drive\Enums\Handlers\Capability;
use Vaulter\Drive\Handlers\Builtin\DownloadOnlyHandler;
use Vaulter\Drive\Handlers\Builtin\PreviewHandler;
use Vaulter\Drive\Handlers\FileHandlerRegistry;
use Vaulter\Drive\ValueObjects\Handlers\FileDescriptor;

it('routes raster images to vaulter/image-preview and pdfs to vaulter/pdf-preview', function (): void {
    $handler = new PreviewHandler;

    $png = new FileDescriptor(name: 'photo.png', detectedMime: 'image/png', extension: 'png', sizeBytes: 100);
    $jpeg = new FileDescriptor(name: 'photo.jpg', detectedMime: 'image/jpeg', extension: 'jpg', sizeBytes: 100);
    $pdf = new FileDescriptor(name: 'report.pdf', detectedMime: 'application/pdf', extension: 'pdf', sizeBytes: 100);

    expect($handler->viewer($png)->key)->toBe('vaulter/image-preview')
        ->and($handler->viewer($png)->props['mode'])->toBe('image')
        ->and($handler->viewer($jpeg)->key)->toBe('vaulter/image-preview')
        ->and($handler->viewer($jpeg)->props['mode'])->toBe('image')
        ->and($handler->viewer($pdf)->key)->toBe('vaulter/pdf-preview')
        ->and($handler->viewer($pdf)->props['mode'])->toBe('pdf');
});

it('does not fall back to pdf extension when canonical MIME is known and mismatches', function (): void {
    /** @var FileHandlerRegistry $registry */
    $registry = app(FileHandlerRegistry::class);

    $htmlAsPdf = new FileDescriptor(name: 'report.pdf', detectedMime: 'text/html', extension: 'pdf', sizeBytes: 100);
    $svgAsPdf = new FileDescriptor(name: 'report.pdf', detectedMime: 'image/svg+xml', extension: 'pdf', sizeBytes: 100);
    $unknownPdf = new FileDescriptor(name: 'report.pdf', detectedMime: null, extension: 'pdf', sizeBytes: 100);

    expect($registry->resolve($htmlAsPdf, Capability::Download))->toBeInstanceOf(DownloadOnlyHandler::class)
        ->and($registry->resolve($svgAsPdf, Capability::Download))->toBeInstanceOf(DownloadOnlyHandler::class)
        ->and($registry->resolve($unknownPdf, Capability::Preview))->toBeInstanceOf(PreviewHandler::class);

    $handler = new PreviewHandler;
    expect($handler->viewer(new FileDescriptor(name: 'report.pdf', detectedMime: 'image/png', extension: 'pdf', sizeBytes: 100))->props['mode'])
        ->toBe('image');
});
