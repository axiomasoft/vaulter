<?php

declare(strict_types=1);

use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Media\Attachments\SyncAttachmentItem;
use Vaulter\Media\Configuration\MediaOptions;
use Vaulter\Media\Contracts\Attachments\MediaLibrary;
use Vaulter\Media\Contracts\Cas\BlobStore;
use Vaulter\Media\Contracts\Conversions\ConversionDriver;
use Vaulter\Media\Conversions\ConversionSpec;
use Vaulter\Media\Conversions\GdConversionDriver;
use Vaulter\Media\Conversions\GenerateAttachmentConversionsJob;
use Vaulter\Media\Conversions\MediaConversionGenerator;
use Vaulter\Media\Conversions\MediaConversionRegistry;
use Vaulter\Media\Conversions\NullConversionDriver;
use Vaulter\Media\Exceptions\Attachments\MediaConversionException;
use Vaulter\Media\Facades\Media;
use Vaulter\Media\Models\Attachments\MediaAttachment;
use Vaulter\Media\Models\Attachments\MediaConversion;
use Vaulter\Media\Models\Cas\Blob;
use Vaulter\Media\Tests\Fixtures\MediaTestImages;
use Vaulter\Media\Tests\Fixtures\TestMediaEntry;
use Vaulter\Media\ValueObjects\Attachments\FocalPoint;
use Vaulter\Media\ValueObjects\Attachments\MediaInput;

beforeEach(function (): void {
    Storage::fake('local');
    config()->set('vaulter-media.disk', 'local');

    Schema::dropIfExists('test_media_entries');
    Schema::create('test_media_entries', static function (Blueprint $table): void {
        $table->id();
        $table->string('title');
        $table->timestamps();
    });
});

afterEach(function (): void {
    Schema::dropIfExists('test_media_entries');
});

it('materializes GD conversions with focal-aware cropping, responsive srcset, and cross-attachment spec_hash dedup', function (): void {
    $entryA = TestMediaEntry::query()->create(['title' => 'Banner A']);
    $entryB = TestMediaEntry::query()->create(['title' => 'Banner B']);

    $splitPng = MediaTestImages::splitRedBluePng(400, 100);
    $attLeft = $entryA->attachMedia(MediaInput::fromString($splitPng, 'split.png'))
        ->withFocalPoint(new FocalPoint(0.1, 0.5))
        ->toCollection('preview')
        ->save();

    $conversionsLeft = Media::generateConversions($attLeft->id, null, $entryA);
    expect($conversionsLeft)->toHaveKeys(['thumb', 'card', 'hero', 'hero__w80', 'hero__w160'])
        ->and($conversionsLeft['thumb']->mimeType)->toBe('image/webp')
        ->and($conversionsLeft['thumb']->width)->toBe(120)
        ->and($conversionsLeft['thumb']->height)->toBe(120)
        ->and($conversionsLeft['card']->mimeType)->toBe('image/png')
        ->and($conversionsLeft['card']->width)->toBe(160);

    // Responsive srcset resolves both widths in ascending order
    $responsive = $entryA->firstMediaResponsiveImages('preview', 'hero');
    expect($responsive->isEmpty())->toBeFalse()
        ->and(array_keys($responsive->urlsByWidth))->toBe([80, 160])
        ->and($responsive->srcset())->toContain('80w')
        ->and($responsive->srcset())->toContain('160w')
        ->and($responsive->focalPointCss)->toBe('10.00% 50.00%');

    // Second attachment with identical source blob + same focal point reuses derived conversion blob zero-copy
    $attSame = $entryB->attachExistingBlob($attLeft->blobId)
        ->withFocalPoint(new FocalPoint(0.1, 0.5))
        ->toCollection('preview')
        ->save();
    $conversionsSame = Media::generateConversions($attSame->id, ['thumb', 'card'], $entryB);
    expect($conversionsSame['thumb']->blobId)->toBe($conversionsLeft['thumb']->blobId)
        ->and($conversionsSame['card']->blobId)->toBe($conversionsLeft['card']->blobId);

    // Inspect center pixel of left-focused crop (red) vs right-focused crop (blue)
    $blobStore = app(BlobStore::class);
    $leftStream = $blobStore->read($conversionsLeft['thumb']->blobId);
    expect(is_resource($leftStream))->toBeTrue();
    $leftBytes = (string) stream_get_contents($leftStream);
    fclose($leftStream);

    // Move focal point on entryA to right side (blue): invalidates cached conversions so crops reflect the new focal point
    Media::setFocalPoint($attLeft->id, new FocalPoint(0.9, 0.5));
    expect(MediaConversion::query()->where('attachment_id', $attLeft->id)->count())->toBe(0);

    $conversionsRight = Media::generateConversions($attLeft->id, ['thumb'], $entryA);
    expect($conversionsRight['thumb']->blobId)->not->toBe($conversionsLeft['thumb']->blobId);

    $rightStream = $blobStore->read($conversionsRight['thumb']->blobId);
    expect(is_resource($rightStream))->toBeTrue();
    $rightBytes = (string) stream_get_contents($rightStream);
    fclose($rightStream);

    $imgLeft = imagecreatefromstring($leftBytes);
    $imgRight = imagecreatefromstring($rightBytes);
    expect($imgLeft)->toBeInstanceOf(GdImage::class)
        ->and($imgRight)->toBeInstanceOf(GdImage::class);

    $rgbLeft = imagecolorat($imgLeft, 60, 60);
    $rgbRight = imagecolorat($imgRight, 60, 60);
    $redLeft = ($rgbLeft >> 16) & 0xFF;
    $blueLeft = $rgbLeft & 0xFF;
    $redRight = ($rgbRight >> 16) & 0xFF;
    $blueRight = $rgbRight & 0xFF;

    expect($redLeft)->toBeGreaterThan($blueLeft)
        ->and($blueRight)->toBeGreaterThan($redRight);
});

it('auto-generates global preset conversions on attach and dispatches queued jobs when configured', function (): void {
    config()->set('vaulter-media.conversions.auto_generate_on_attach', true);
    config()->set('vaulter-media.conversions.presets', [
        'mini' => [
            'width' => 64,
            'height' => 64,
            'fit' => 'cover',
            'format' => 'webp',
            'quality' => 75,
            'queued' => false,
        ],
    ]);

    $entry = TestMediaEntry::query()->create(['title' => 'Auto']);
    $att = $entry->attachMedia(MediaInput::fromString(MediaTestImages::png(200, 200), 'auto.png'))
        ->toCollection('preview')
        ->save();

    expect($att->hasConversion('mini'))->toBeTrue()
        ->and($att->url('mini'))->toBeString();

    // Queued preset dispatches GenerateAttachmentConversionsJob
    Queue::fake();
    config()->set('vaulter-media.conversions.presets', [
        'async_large' => [
            'width' => 180,
            'fit' => 'contain',
            'format' => 'webp',
            'queued' => true,
        ],
    ]);

    $attQueued = $entry->attachMedia(MediaInput::fromString(MediaTestImages::png(240, 180), 'queued.png'))
        ->toCollection('gallery')
        ->save();

    Queue::assertPushed(
        GenerateAttachmentConversionsJob::class,
        static fn (GenerateAttachmentConversionsJob $job): bool => $job->attachmentId === $attQueued->id
            && $job->conversions === ['async_large'],
    );
});

it('queues conversions only after the outer transaction commits', function (): void {
    Queue::fake();
    config()->set('vaulter-media.conversions.auto_generate_on_attach', true);
    config()->set('vaulter-media.conversions.presets', [
        'async' => ['width' => 80, 'queued' => true],
    ]);
    $entry = TestMediaEntry::query()->create(['title' => 'Queued']);
    $database = app(VaulterDatabase::class);
    $attach = static function () use ($entry): void {
        $entry->attachMedia(MediaInput::fromString(MediaTestImages::png(160, 120), 'queued.png'))
            ->toCollection('gallery')
            ->save();
        Queue::assertNothingPushed();
    };

    expect(fn () => $database->transaction(static function () use ($attach): void {
        $attach();
        throw new RuntimeException('rollback');
    }))->toThrow(RuntimeException::class, 'rollback');
    Queue::assertNothingPushed();

    $database->transaction($attach);
    Queue::assertPushed(GenerateAttachmentConversionsJob::class, 1);
    Queue::assertPushed(GenerateAttachmentConversionsJob::class, static fn (GenerateAttachmentConversionsJob $job): bool => $job->afterCommit === true);
});

it('bounds retries and uniquely queues each attachment and conversion set', function (): void {
    Queue::fake();
    $job = new GenerateAttachmentConversionsJob('1', ['thumb', 'card']);
    expect($job)->toBeInstanceOf(ShouldBeUnique::class)
        ->and($job->tries)->toBe(3)
        ->and($job->timeout)->toBe(60)
        ->and($job->backoff())->toBe([10, 30]);

    dispatch($job);
    dispatch(new GenerateAttachmentConversionsJob('1', ['card', 'thumb']));
    Queue::assertPushed(GenerateAttachmentConversionsJob::class, 1);
    dispatch(new GenerateAttachmentConversionsJob('2', ['thumb', 'card']));
    dispatch(new GenerateAttachmentConversionsJob('1', ['thumb']));
    Queue::assertPushed(GenerateAttachmentConversionsJob::class, 3);
});

it('completes a queued conversion when its attachment has been deleted', function (): void {
    (new GenerateAttachmentConversionsJob('123'))->handle(app(MediaLibrary::class));

    expect(MediaConversion::query()->exists())->toBeFalse();
});

it('drops an in-flight crop without replacing a newer focal point conversion', function (): void {
    $entry = TestMediaEntry::query()->create(['title' => 'Crop']);
    $attachment = $entry->attachMedia(MediaInput::fromString(MediaTestImages::splitRedBluePng(400, 100), 'crop.png'))
        ->withFocalPoint(new FocalPoint(0.1, 0.5))
        ->toCollection('preview')
        ->save();
    $stale = MediaAttachment::query()->findOrFail($attachment->id);
    $registry = new MediaConversionRegistry;
    $entry->registerMediaConversions($registry);

    Media::setFocalPoint($attachment->id, new FocalPoint(0.9, 0.5));
    $current = Media::generateConversions($attachment->id, ['thumb'], $entry)['thumb'];

    $result = app(MediaConversionGenerator::class)->generate($stale, $stale->blob, [$registry->get('thumb')]);

    expect($result)->toBe([])
        ->and(MediaConversion::query()->where('attachment_id', $attachment->id)->where('conversion', 'thumb')->sole()->spec_hash)
        ->toBe($current->specHash);
});

it('keeps an oversized single-file attachment and still fails explicit conversion', function (): void {
    Exceptions::fake();
    config()->set('vaulter-media.conversions.auto_generate_on_attach', true);
    config()->set('vaulter-media.conversions.max_source_pixels', 1000);
    $entry = TestMediaEntry::query()->create(['title' => 'Oversized']);
    $att = $entry->attachMedia(MediaInput::fromString(MediaTestImages::png(100, 100), 'large.png'))
        ->toCollection('preview')
        ->save();

    expect($entry->firstMedia('preview')?->id)->toBe($att->id)
        ->and($att->conversions)->toBe([])
        ->and(Media::url($att->id, 'thumb'))->toBe($att->url());
    Exceptions::assertReported(MediaConversionException::class);
    expect(fn () => Media::generateConversions($att->id, ['thumb'], $entry))
        ->toThrow(MediaConversionException::class);
});

it('syncs a corrupt raster and generates conversions for the next attachment', function (): void {
    Exceptions::fake();
    config()->set('vaulter-media.conversions.auto_generate_on_attach', true);
    $entry = TestMediaEntry::query()->create(['title' => 'Corrupt']);
    $png = MediaTestImages::png(100, 100);
    $synced = $entry->syncMediaCollection('gallery', [
        SyncAttachmentItem::fromInput(MediaInput::fromString(substr($png, 0, 33), 'truncated.png')),
        SyncAttachmentItem::fromInput(MediaInput::fromString($png, 'valid.png')),
    ]);

    expect($synced)->toHaveCount(2)
        ->and($synced[0]->conversions)->toBe([])
        ->and($synced[1]->hasConversion('card'))->toBeTrue();
    Exceptions::assertReportedCount(2);
});

it('reports a failed automatic spec and generates the next spec on the same attachment', function (): void {
    Exceptions::fake();
    config()->set('vaulter-media.conversions.auto_generate_on_attach', true);
    $gd = app(GdConversionDriver::class);
    $driver = Mockery::mock(ConversionDriver::class);
    $driver->shouldReceive('supports')->andReturnTrue();
    $driver->shouldReceive('convert')->once()->andThrow(MediaConversionException::failed('thumb', 'Test failure'));
    $driver->shouldReceive('convert')->once()->andReturnUsing($gd->convert(...));
    app()->instance(ConversionDriver::class, $driver);

    $entry = TestMediaEntry::query()->create(['title' => 'Partial']);
    $att = $entry->attachMedia(MediaInput::fromString(MediaTestImages::png(100, 100), 'partial.png'))
        ->toCollection('gallery')
        ->save();

    expect($att->hasConversion('thumb'))->toBeFalse()
        ->and($att->hasConversion('card'))->toBeTrue();
    Exceptions::assertReported(MediaConversionException::class);
});

it('enforces pixel bounds against decompression bombs and skips conversions with NullConversionDriver', function (): void {
    $entry = TestMediaEntry::query()->create(['title' => 'Guard']);
    $att = $entry->attachMedia(MediaInput::fromString(MediaTestImages::png(100, 100), 'bomb.png'))
        ->toCollection('preview')
        ->save();

    config()->set('vaulter-media.conversions.max_source_pixels', 1000);
    expect(fn () => Media::generateConversions($att->id, ['thumb'], $entry))
        ->toThrow(MediaConversionException::class);

    // NullConversionDriver returns no conversions without failing
    config()->set('vaulter-media.conversions.max_source_pixels', 25_000_000);
    config()->set('vaulter-media.conversions.driver', NullConversionDriver::class);
    expect(Media::generateConversions($att->id, ['thumb'], $entry))->toBe([]);

    // Non-image attachments are skipped cleanly
    $doc = $entry->attachMedia(MediaInput::fromString('plain text document', 'readme.txt'))
        ->toCollection('attachments')
        ->save();
    expect(Media::generateConversions($doc->id, null, $entry))->toBe([])
        ->and(Blob::query()->find($doc->blobId))->not->toBeNull();
});

it('validates ConversionSpec global preset parsing in config', function (): void {
    config()->set('vaulter-media.conversions.presets', [
        'preset_ok' => [
            'width' => 100,
            'height' => 100,
            'fit' => 'crop',
            'format' => 'jpeg',
            'quality' => 85,
            'responsive_widths' => [50, 100],
            'collections' => ['preview'],
            'queued' => false,
        ],
    ]);

    $options = app(MediaOptions::class);
    expect($options->conversions->presets)->toHaveKey('preset_ok')
        ->and($options->conversions->presets['preset_ok'])->toBeInstanceOf(ConversionSpec::class)
        ->and($options->conversions->presets['preset_ok']->responsiveWidthList())->toBe([50, 100]);
});
