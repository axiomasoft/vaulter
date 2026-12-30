<?php

declare(strict_types=1);

use Packman\Config\Exceptions\InvalidConfiguration;
use Vaulter\Kernel;
use Vaulter\Media\Cas\FlysystemStorageDriver;
use Vaulter\Media\Configuration\MediaOptions;
use Vaulter\Media\Contracts\Cas\ContentScanner;
use Vaulter\Media\Contracts\Cas\StorageDriver;
use Vaulter\Media\Testing\FakeContentScanner;
use Vaulter\Modules\Cardinality;

// The media module owns two config-selected capabilities (module slots): the storage engine the
// host picks in `vaulter-media.storage_driver` and the optional content scanner of `vaulter-media.scan.scanner`.

it('defines the storage driver as a required single capability resolved from config, Flysystem by default', function (): void {
    $kernel = app(Kernel::class);
    $definition = $kernel->compiled()->capabilities[StorageDriver::class];

    expect($definition->cardinality)->toBe(Cardinality::RequiredSingle)
        ->and($kernel->capabilities()->has(StorageDriver::class))->toBeTrue()
        ->and($kernel->capabilities()->require(StorageDriver::class))->toBeInstanceOf(FlysystemStorageDriver::class)
        ->and(app(StorageDriver::class))->toBeInstanceOf(FlysystemStorageDriver::class);
});

it('keeps the content scanner optional: none is configured, none is available', function (): void {
    $kernel = app(Kernel::class);

    expect($kernel->compiled()->capabilities[ContentScanner::class]->cardinality)->toBe(Cardinality::OptionalSingle)
        ->and($kernel->capabilities()->has(ContentScanner::class))->toBeFalse();
});

it('resolves ContentScanner from vaulter-media.scan.scanner without requiring vaulter-drive config', function (): void {
    config()->set('vaulter-media.scan.scanner', FakeContentScanner::class);

    $kernel = app(Kernel::class);

    expect($kernel->capabilities()->has(ContentScanner::class))->toBeTrue()
        ->and($kernel->capabilities()->require(ContentScanner::class))->toBeInstanceOf(FakeContentScanner::class)
        ->and(app(ContentScanner::class))->toBeInstanceOf(FakeContentScanner::class);
});

it('validates vaulter-media.scan.scanner in MediaOptions', function (): void {
    $default = MediaOptions::fromArray([]);
    $configured = MediaOptions::fromArray(['scan' => ['scanner' => FakeContentScanner::class]]);

    expect($default->scanScanner())->toBeNull()
        ->and($configured->scanScanner())->toBe(FakeContentScanner::class)
        ->and(static fn (): MediaOptions => MediaOptions::fromArray(['scan' => ['scanner' => stdClass::class]]))
        ->toThrow(InvalidConfiguration::class)
        ->and(static fn (): MediaOptions => MediaOptions::fromArray(['scan' => ['unknown' => true]]))
        ->toThrow(InvalidConfiguration::class);
});
