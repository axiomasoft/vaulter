<?php

declare(strict_types=1);

use Filament\Actions\Testing\TestAction;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Vaulter\Filament\Forms\Components\VaulterFileUpload;
use Vaulter\Filament\Forms\Components\VaulterMediaPicker;
use Vaulter\Filament\Tests\Fixtures\MediaFormPage;
use Vaulter\Filament\Tests\Fixtures\TestMediaOwner;
use Vaulter\Media\Contracts\Cas\BlobPins;
use Vaulter\Media\Facades\Media;
use Vaulter\Media\Models\Cas\Blob;
use Vaulter\Media\ValueObjects\Attachments\FocalPoint;
use Vaulter\Media\ValueObjects\Attachments\MediaInput;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Storage::fake('local');
    config()->set('vaulter-media.disk', 'local');

    Schema::dropIfExists('test_filament_media_owners');
    Schema::create('test_filament_media_owners', static function (Blueprint $table): void {
        $table->id();
        $table->string('title');
        $table->timestamps();
    });
});

afterEach(function (): void {
    Schema::dropIfExists('test_filament_media_owners');
});

function filamentTestPng(int $width = 80, int $height = 60, int $r = 40, int $g = 120, int $b = 200): string
{
    $image = imagecreatetruecolor($width, $height);
    $color = imagecolorallocate($image, $r, $g, $b);
    if ($color !== false) {
        imagefilledrectangle($image, 0, 0, $width, $height, $color);
    }
    ob_start();
    imagepng($image);

    return (string) ob_get_clean();
}

it('inherits collection constraints from HasMedia and renders both Filament 5 components', function (): void {
    $owner = TestMediaOwner::query()->create(['title' => 'Alpha']);
    $att = $owner->attachMedia(MediaInput::fromString(filamentTestPng(), 'cover.png'))
        ->withName('Cover Shot')
        ->withFocalPoint(new FocalPoint(0.25, 0.75))
        ->toCollection('preview')
        ->save();

    $livewire = Livewire::test(MediaFormPage::class, ['recordId' => $owner->id])
        ->assertSuccessful()
        ->assertSee('Cover Shot')
        ->assertSee('data-vaulter-collection="preview"', false)
        ->assertSee('data-vaulter-collection="gallery"', false);

    $fields = $livewire->instance()->form->getFlatFields();
    /** @var VaulterFileUpload $previewField */
    $previewField = $fields['preview'] ?? null;
    /** @var VaulterMediaPicker $galleryField */
    $galleryField = $fields['gallery'] ?? null;

    expect($previewField)->toBeInstanceOf(VaulterFileUpload::class)
        ->and($previewField->isMultiple())->toBeFalse()
        ->and($previewField->getMaxFiles())->toBe(1)
        ->and($previewField->getMaxFileSize())->toBe(1_500_000)
        ->and($previewField->getAcceptedMimeTypes())->toBe(['image/png', 'image/jpeg', 'image/webp'])
        ->and($previewField->allowsLibraryPicker())->toBeFalse()
        ->and($previewField->getMediaItems())->toHaveCount(1)
        ->and($previewField->getMediaItems()[0]['attachment_id'])->toBe($att->id)
        ->and($galleryField)->toBeInstanceOf(VaulterMediaPicker::class)
        ->and($galleryField->isMultiple())->toBeTrue()
        ->and($galleryField->getMaxFiles())->toBe(4)
        ->and($galleryField->allowsLibraryPicker())->toBeTrue();
});

it('uploads files via CAS, reorders gallery items, updates focal point/metadata, and removes attachments on save', function (): void {
    $owner = TestMediaOwner::query()->create(['title' => 'Gallery Host']);
    $first = $owner->attachMedia(MediaInput::fromString(filamentTestPng(60, 60, 10, 10, 10), 'first.png'))->withName('First')->toCollection('gallery')->save();
    $second = $owner->attachMedia(MediaInput::fromString(filamentTestPng(60, 60, 20, 20, 20), 'second.png'))->withName('Second')->toCollection('gallery')->save();
    $third = $owner->attachMedia(MediaInput::fromString(filamentTestPng(60, 60, 30, 30, 30), 'third.png'))->withName('Third')->toCollection('gallery')->save();

    $livewire = Livewire::test(MediaFormPage::class, ['recordId' => $owner->id]);

    // Move third item up via the component action, set focal point on first, edit details, and remove second
    $livewire
        ->callAction(
            TestAction::make('moveUp')->schemaComponent('gallery', schema: 'form')->arguments(['key' => 'att:'.$third->id]),
        )
        ->callAction(
            TestAction::make('setFocalPoint')->schemaComponent('gallery', schema: 'form')->arguments([
                'key' => 'att:'.$first->id,
                'x' => 0.15,
                'y' => 0.85,
            ]),
        )
        ->callAction(
            TestAction::make('editItem')->schemaComponent('gallery', schema: 'form')->arguments(['key' => 'att:'.$third->id]),
            data: [
                'name' => 'Promoted Third',
                'alt' => 'Gallery hero',
                'focal_x' => 70,
                'focal_y' => 30,
            ],
        )
        ->callAction(
            TestAction::make('removeItem')->schemaComponent('gallery', schema: 'form')->arguments(['key' => 'att:'.$second->id]),
        )
        ->call('save');

    $saved = $owner->media('gallery');
    expect($saved)->toHaveCount(2)
        ->and($saved[0]->id)->toBe($first->id)
        ->and($saved[0]->focalPoint?->canonicalKey())->toBe('0.1500,0.8500')
        ->and($saved[1]->id)->toBe($third->id)
        ->and($saved[1]->name)->toBe('Promoted Third')
        ->and($saved[1]->property('alt'))->toBe('Gallery hero')
        ->and($saved[1]->focalPoint?->canonicalKey())->toBe('0.7000,0.3000')
        ->and(Media::find($second->id))->toBeNull();

    // Direct upload action commits new file to CAS and attaches on save
    $upload = UploadedFile::fake()->createWithContent('new-shot.png', filamentTestPng(70, 70, 200, 100, 50));
    $livewire
        ->callAction(
            TestAction::make('upload')->schemaComponent('preview', schema: 'form'),
            data: ['files' => [$upload]],
        )
        ->call('save');

    expect($owner->firstMedia('preview'))->not->toBeNull()
        ->and($owner->firstMedia('preview')?->fileName)->toBe('new-shot.png');
});

it('reuses existing CAS assets zero-copy via VaulterMediaPicker browseLibrary without duplicating blobs', function (): void {
    $sourceOwner = TestMediaOwner::query()->create(['title' => 'Source']);
    $shared = $sourceOwner->attachMedia(MediaInput::fromString(filamentTestPng(90, 90, 55, 165, 95), 'shared-asset.png'))
        ->withName('Shared Library Photo')
        ->toCollection('preview')
        ->save();

    $targetOwner = TestMediaOwner::query()->create(['title' => 'Target']);
    expect(Blob::query()->count())->toBe(1);

    Livewire::test(MediaFormPage::class, ['recordId' => $targetOwner->id])
        ->callAction(
            TestAction::make('browseLibrary')->schemaComponent('gallery', schema: 'form'),
            data: ['blob_ids' => [$shared->blobId]],
        )
        ->call('save');

    $targetGallery = $targetOwner->media('gallery');
    expect($targetGallery)->toHaveCount(1)
        ->and($targetGallery[0]->blobId)->toBe($shared->blobId)
        ->and(Blob::query()->count())->toBe(1)
        ->and(app(BlobPins::class)->countByOwner()['media.attachment'] ?? 0)->toBe(2);
});

it('supports standalone blob_id dehydration and rejects disallowed MIME uploads with a danger notification', function (): void {
    $owner = TestMediaOwner::query()->create(['title' => 'Standalone']);
    $validPng = UploadedFile::fake()->createWithContent('avatar.png', filamentTestPng(50, 50, 12, 34, 56));
    $badText = UploadedFile::fake()->createWithContent('script.txt', 'plain text not an image');

    $livewire = Livewire::test(MediaFormPage::class, ['recordId' => $owner->id])
        ->callAction(
            TestAction::make('upload')->schemaComponent('standalone_blob', schema: 'form'),
            data: ['files' => [$badText]],
        );

    expect($livewire->instance()->data['standalone_blob'])->toBe([]);

    $livewire
        ->callAction(
            TestAction::make('upload')->schemaComponent('standalone_blob', schema: 'form'),
            data: ['files' => [$validPng]],
        )
        ->call('save');

    $dehydratedBlobId = $livewire->instance()->submitted['standalone_blob'] ?? null;
    expect($dehydratedBlobId)->toBeString()
        ->and(Blob::query()->whereKey($dehydratedBlobId)->exists())->toBeTrue();
});
