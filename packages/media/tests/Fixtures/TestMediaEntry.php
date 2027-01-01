<?php

declare(strict_types=1);

namespace Vaulter\Media\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Vaulter\Media\Attachments\MediaCollectionRegistry;
use Vaulter\Media\Concerns\InteractsWithMedia;
use Vaulter\Media\Contracts\Attachments\HasMedia;
use Vaulter\Media\Conversions\MediaConversionRegistry;
use Vaulter\Media\Enums\Conversions\ConversionFit;
use Vaulter\Media\Enums\Conversions\ImageFormat;

/**
 * Generic Eloquent fixture model exercising {@see HasMedia} and {@see InteractsWithMedia}.
 *
 * @property int    $id
 * @property string $title
 */
final class TestMediaEntry extends Model implements HasMedia
{
    use InteractsWithMedia;

    protected $table = 'test_media_entries';

    protected $guarded = [];

    public function registerMediaCollections(MediaCollectionRegistry $collections): void
    {
        $collections->add('preview')
            ->singleFile()
            ->acceptsMimeTypes(['image/*'])
            ->maxFileSize(2_000_000)
            ->fallbackUrl('https://cdn.example/fallback-preview.webp')
            ->fallbackForConversion('thumb', 'https://cdn.example/fallback-thumb.webp');

        $collections->add('gallery')
            ->acceptsMimeTypes(['image/*'])
            ->maxFiles(3);

        $collections->add('binary');
        $collections->add('pdf')->acceptsMimeTypes(['application/pdf']);
        $collections->add('trusted')->acceptsMimeTypes(['application/pdf', 'image/*'])->trustDeclaredMimeType();

        $collections->add('attachments')
            ->acceptsMimeTypes(['application/pdf', 'text/plain']);
    }

    public function registerMediaConversions(MediaConversionRegistry $conversions): void
    {
        $conversions->add('thumb')
            ->width(120)
            ->height(120)
            ->fit(ConversionFit::Cover)
            ->format(ImageFormat::Webp)
            ->quality(80)
            ->onlyCollections(['preview', 'gallery'])
            ->nonQueued();

        $conversions->add('card')
            ->width(160)
            ->fit(ConversionFit::Contain)
            ->format(ImageFormat::Png)
            ->onlyCollections(['preview', 'gallery'])
            ->nonQueued();

        $conversions->add('hero')
            ->width(240)
            ->fit(ConversionFit::Contain)
            ->format(ImageFormat::Webp)
            ->responsiveWidths([80, 160])
            ->onlyCollections(['preview'])
            ->nonQueued();
    }
}
