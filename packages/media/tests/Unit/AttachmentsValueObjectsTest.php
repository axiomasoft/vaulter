<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Vaulter\Media\Attachments\MediaCollectionDefinition;
use Vaulter\Media\Attachments\MediaCollectionRegistry;
use Vaulter\Media\Attachments\MimeTypeInspector;
use Vaulter\Media\Attachments\SyncAttachmentItem;
use Vaulter\Media\Conversions\ConversionSpec;
use Vaulter\Media\Conversions\MediaConversionRegistry;
use Vaulter\Media\Data\Snapshots\ResponsiveImageSet;
use Vaulter\Media\Enums\Conversions\ConversionFit;
use Vaulter\Media\Enums\Conversions\ImageFormat;
use Vaulter\Media\ValueObjects\Attachments\AssetQuery;
use Vaulter\Media\ValueObjects\Attachments\FocalPoint;
use Vaulter\Media\ValueObjects\Attachments\MediaInput;

it('validates and formats FocalPoint coordinates', function (): void {
    $center = FocalPoint::center();
    $custom = new FocalPoint(0.25, 0.75);

    expect($center->x)->toBe(0.5)
        ->and($center->y)->toBe(0.5)
        ->and($center->cssPosition())->toBe('50.00% 50.00%')
        ->and($custom->cssPosition())->toBe('25.00% 75.00%')
        ->and($custom->canonicalKey())->toBe('0.2500,0.7500')
        ->and($custom->equals(new FocalPoint(0.25, 0.75)))->toBeTrue()
        ->and($custom->equals($center))->toBeFalse()
        ->and($custom->equals(null))->toBeFalse()
        ->and(FocalPoint::fromNullable(null, 0.5))->toBeNull()
        ->and(FocalPoint::fromNullable(0.5, null))->toBeNull()
        ->and(FocalPoint::fromNullable('0.3', '0.7')?->canonicalKey())->toBe('0.3000,0.7000');

    expect(fn (): FocalPoint => new FocalPoint(-0.01, 0.5))->toThrow(InvalidArgumentException::class)
        ->and(fn (): FocalPoint => new FocalPoint(1.01, 0.5))->toThrow(InvalidArgumentException::class)
        ->and(fn (): FocalPoint => new FocalPoint(0.5, -0.1))->toThrow(InvalidArgumentException::class)
        ->and(fn (): FocalPoint => new FocalPoint(NAN, 0.5))->toThrow(InvalidArgumentException::class)
        ->and(fn (): FocalPoint => new FocalPoint(0.5, INF))->toThrow(InvalidArgumentException::class);
});

it('constructs and validates MediaInput sources', function (): void {
    $fromBytes = MediaInput::fromString('hello-vaulter', 'note.txt', 'text/plain');
    expect($fromBytes->filename())->toBe('note.txt')
        ->and($fromBytes->declaredMimeType())->toBe('text/plain')
        ->and($fromBytes->declaredSize())->toBe(13);

    $stream = $fromBytes->openStream();
    expect(is_resource($stream))->toBeTrue()
        ->and(stream_get_contents($stream))->toBe('hello-vaulter');
    $fromBytes->releaseIfOwned($stream);

    $uploaded = UploadedFile::fake()->createWithContent('doc.txt', 'payload');
    $fromUpload = MediaInput::fromUploadedFile($uploaded);
    expect($fromUpload->filename())->toBe('doc.txt');

    $tmp = tempnam(sys_get_temp_dir(), 'vlt_');
    expect($tmp)->toBeString();
    file_put_contents($tmp, 'path-bytes');
    $fromPath = MediaInput::fromPath($tmp, 'custom.bin');
    expect($fromPath->filename())->toBe('custom.bin');
    $pathStream = $fromPath->openStream();
    expect(stream_get_contents($pathStream))->toBe('path-bytes');
    $fromPath->releaseIfOwned($pathStream);
    @unlink($tmp);

    expect(fn (): MediaInput => MediaInput::fromString('x', ''))->toThrow(InvalidArgumentException::class)
        ->and(fn (): MediaInput => MediaInput::fromString('x', "bad\0name"))->toThrow(InvalidArgumentException::class)
        ->and(fn (): MediaInput => MediaInput::fromPath(''))->toThrow(InvalidArgumentException::class)
        ->and(fn (): MediaInput => MediaInput::fromStream('not-a-stream', 'a.bin'))->toThrow(InvalidArgumentException::class);
});

it('validates AssetQuery pagination bounds', function (): void {
    $default = new AssetQuery;
    expect($default->perPage)->toBe(24)
        ->and($default->search)->toBeNull()
        ->and($default->mimeTypes)->toBe([]);

    expect(fn (): AssetQuery => new AssetQuery(perPage: 0))->toThrow(InvalidArgumentException::class)
        ->and(fn (): AssetQuery => new AssetQuery(perPage: 101))->toThrow(InvalidArgumentException::class);
});

it('evaluates MediaCollectionDefinition constraints and fallbacks', function (): void {
    $registry = new MediaCollectionRegistry;
    $preview = $registry->add('preview')
        ->singleFile()
        ->acceptsMimeTypes(['image/*'])
        ->maxFileSize(2_000_000)
        ->disk('public')
        ->fallbackUrl('https://cdn.example/default.webp')
        ->fallbackForConversion('thumb', 'https://cdn.example/default-thumb.webp');

    $docs = $registry->add('attachments')
        ->maxFiles(5)
        ->acceptsMimeTypes(['application/pdf', 'text/*']);

    expect($registry->has('preview'))->toBeTrue()
        ->and($registry->get('preview'))->toBe($preview)
        ->and(array_keys($registry->all()))->toBe(['preview', 'attachments'])
        ->and($preview->isSingleFile())->toBeTrue()
        ->and($preview->maxFilesLimit())->toBe(1)
        ->and($preview->diskName())->toBe('public')
        ->and($preview->maxFileSizeBytes())->toBe(2_000_000)
        ->and($preview->acceptsMime('image/webp'))->toBeTrue()
        ->and($preview->acceptsMime('application/pdf'))->toBeFalse()
        ->and($preview->fallbackUrlFor())->toBe('https://cdn.example/default.webp')
        ->and($preview->fallbackUrlFor('thumb'))->toBe('https://cdn.example/default-thumb.webp')
        ->and($preview->fallbackUrlFor('unknown'))->toBe('https://cdn.example/default.webp')
        ->and($docs->isSingleFile())->toBeFalse()
        ->and($docs->maxFilesLimit())->toBe(5)
        ->and($docs->acceptsMime('application/pdf'))->toBeTrue()
        ->and($docs->acceptsMime('text/markdown'))->toBeTrue()
        ->and($docs->acceptsMime('image/png'))->toBeFalse();

    expect(fn (): MediaCollectionDefinition => new MediaCollectionDefinition('Bad Name!'))->toThrow(InvalidArgumentException::class)
        ->and(fn (): MediaCollectionDefinition => (new MediaCollectionDefinition('x'))->maxFiles(0))->toThrow(InvalidArgumentException::class)
        ->and(fn (): MediaCollectionDefinition => (new MediaCollectionDefinition('x'))->maxFileSize(0))->toThrow(InvalidArgumentException::class);
});

it('computes deterministic focal-aware ConversionSpec hashes and filters collections', function (): void {
    $registry = new MediaConversionRegistry;
    $thumb = $registry->add('thumb')
        ->width(400)
        ->height(300)
        ->fit(ConversionFit::Cover)
        ->format(ImageFormat::Webp)
        ->quality(82)
        ->onlyCollections(['preview', 'gallery'])
        ->responsiveWidths([640, 320, 640]);

    $card = $registry->add('card')
        ->width(600)
        ->fit(ConversionFit::Contain)
        ->nonQueued();

    $focalA = new FocalPoint(0.2, 0.3);
    $focalB = new FocalPoint(0.8, 0.7);

    expect($thumb->responsiveWidthList())->toBe([320, 640])
        ->and($thumb->appliesToCollection('preview'))->toBeTrue()
        ->and($thumb->appliesToCollection('attachments'))->toBeFalse()
        ->and($thumb->usesFocalPoint())->toBeTrue()
        ->and($card->usesFocalPoint())->toBeFalse()
        ->and($card->isQueued())->toBeFalse()
        ->and($thumb->specHash('tenant:t1', 'abc123', $focalA))->not->toBe($thumb->specHash('tenant:t1', 'abc123', $focalB))
        ->and($thumb->specHash('tenant:t1', 'abc123', $focalA))->not->toBe($thumb->specHash('tenant:t2', 'abc123', $focalA))
        ->and($card->specHash('tenant:t1', 'abc123', $focalA))->toBe($card->specHash('tenant:t1', 'abc123', $focalB))
        ->and(array_map(static fn (ConversionSpec $s): string => $s->name(), $registry->forCollection('preview')))->toBe(['thumb', 'card'])
        ->and(array_map(static fn (ConversionSpec $s): string => $s->name(), $registry->forCollection('attachments')))->toBe(['card']);

    expect(fn (): ConversionSpec => new ConversionSpec('bad!'))->toThrow(InvalidArgumentException::class)
        ->and(fn (): ConversionSpec => (new ConversionSpec('ok'))->quality(0))->toThrow(InvalidArgumentException::class)
        ->and(fn (): ConversionSpec => (new ConversionSpec('ok'))->width(0))->toThrow(InvalidArgumentException::class);
});

it('builds ResponsiveImageSet srcset strings and inspects real MIME magic bytes', function (): void {
    $set = new ResponsiveImageSet(
        src: 'https://cdn.example/hero.webp',
        urlsByWidth: [640 => 'https://cdn.example/hero-640.webp', 320 => 'https://cdn.example/hero-320.webp'],
        focalPointCss: '30.00% 40.00%',
    );

    expect($set->isEmpty())->toBeFalse()
        ->and($set->srcset())->toBe('https://cdn.example/hero-320.webp 320w, https://cdn.example/hero-640.webp 640w')
        ->and($set->focalPointCss)->toBe('30.00% 40.00%');

    $empty = new ResponsiveImageSet(src: null, urlsByWidth: []);
    expect($empty->isEmpty())->toBeTrue()->and($empty->srcset())->toBeNull();

    $inspector = new MimeTypeInspector;
    $tmp = tempnam(sys_get_temp_dir(), 'vlt_mime_');
    expect($tmp)->toBeString();
    $img = imagecreatetruecolor(4, 3);
    ob_start();
    imagepng($img);
    $pngBytes = (string) ob_get_clean();
    file_put_contents($tmp, $pngBytes);

    $inspected = $inspector->inspectFile($tmp);
    expect($inspected['mime'])->toBe('image/png')
        ->and($inspected['width'])->toBe(4)
        ->and($inspected['height'])->toBe(3);

    // Spoofed plain text disguised as PNG
    file_put_contents($tmp, '<?php echo "not a png";');
    $spoofed = $inspector->inspectFile($tmp);
    expect($spoofed['mime'])->not->toBe('image/png')
        ->and($spoofed['width'])->toBeNull();
    @unlink($tmp);

    expect($inspector->sanitizeFileName('../../evil/photo.jpg'))->toBe('photo.jpg')
        ->and($inspector->displayNameFromFileName('hero-banner.webp'))->toBe('hero-banner');

    expect(fn (): SyncAttachmentItem => SyncAttachmentItem::keep(''))->toThrow(InvalidArgumentException::class)
        ->and(fn (): SyncAttachmentItem => SyncAttachmentItem::fromBlob(''))->toThrow(InvalidArgumentException::class);
});
