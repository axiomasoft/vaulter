<?php

declare(strict_types=1);

namespace Vaulter\Filament\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Vaulter\Media\Attachments\MediaCollectionRegistry;
use Vaulter\Media\Concerns\InteractsWithMedia;
use Vaulter\Media\Contracts\Attachments\HasMedia;
use Vaulter\Media\Conversions\MediaConversionRegistry;
use Vaulter\Media\Enums\Conversions\ConversionFit;
use Vaulter\Media\Enums\Conversions\ImageFormat;

/**
 * Generic Eloquent test fixture implementing {@see HasMedia} for Filament form tests.
 *
 * @property int    $id
 * @property string $title
 */
final class TestMediaOwner extends Model implements HasMedia
{
    use InteractsWithMedia;

    protected $table = 'test_filament_media_owners';

    protected $guarded = [];

    public function registerMediaCollections(MediaCollectionRegistry $collections): void
    {
        $collections->add('preview')
            ->singleFile()
            ->acceptsMimeTypes(['image/png', 'image/jpeg', 'image/webp'])
            ->maxFileSize(1_500_000);

        $collections->add('gallery')
            ->acceptsMimeTypes(['image/*'])
            ->maxFiles(4);
    }

    public function registerMediaConversions(MediaConversionRegistry $conversions): void
    {
        $conversions->add('thumb')
            ->width(100)
            ->height(100)
            ->fit(ConversionFit::Cover)
            ->format(ImageFormat::Webp)
            ->onlyCollections(['preview', 'gallery'])
            ->nonQueued();
    }
}
