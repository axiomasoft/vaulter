<?php

declare(strict_types=1);

use Filament\Actions\Testing\TestAction;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Vaulter\Filament\Forms\Components\VaulterFileUpload;
use Vaulter\Filament\Forms\Components\VaulterMediaPicker;
use Vaulter\Filament\Support\MediaFieldState;
use Vaulter\Filament\Tests\Fixtures\MediaFormPage;
use Vaulter\Filament\Tests\Fixtures\TestMediaOwner;
use Vaulter\Media\Contracts\Cas\BlobPins;
use Vaulter\Media\Contracts\Cas\BlobStore;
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
        $table->string('standalone_blob')->nullable();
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
        ->assertSet('data.standalone_blob.0.url', null)
        ->assertSet('data.standalone_blob.0.preview_url', null)
        ->assertSet('data.standalone_blob.0.blob_ref', is_string(...))
        ->call('save');

    $dehydratedBlobId = $livewire->instance()->submitted['standalone_blob'] ?? null;
    expect($dehydratedBlobId)->toBeString()
        ->and(Blob::query()->whereKey($dehydratedBlobId)->exists())->toBeTrue();
});

it('rejects injected unattached blobs regardless of library access', function (string $field): void {
    $owner = TestMediaOwner::query()->create(['title' => 'Target']);
    $blob = Media::uploadStandalone(MediaInput::fromString(filamentTestPng(), 'private.png'));

    Livewire::test(MediaFormPage::class, ['recordId' => $owner->id])
        ->set('data.'.$field, $field === 'preview' ? $blob->id : [['blob_id' => $blob->id]])
        ->call('save')
        ->assertSet('submitted', [])
        ->assertHasErrors(['data.'.$field]);

    expect($owner->media($field))->toBe([])
        ->and(Media::assetForBlob($blob->id))->toBeNull();
})->with(['preview', 'gallery', 'standalone_blob']);

it('does not resolve raw library IDs while rendering an upload-only field', function (): void {
    $owner = TestMediaOwner::query()->create(['title' => 'Target']);
    $source = TestMediaOwner::query()->create(['title' => 'Source']);
    $asset = $source->attachMedia(MediaInput::fromString(filamentTestPng(), 'secret.png'))->withName('Secret photo')->toCollection('gallery')->save();

    Livewire::test(MediaFormPage::class, ['recordId' => $owner->id])
        ->set('data.preview', $asset->blobId)
        ->assertDontSee('Secret photo')
        ->call('save')
        ->assertHasErrors(['data.preview']);

    expect($owner->firstMedia('preview'))->toBeNull();
});

it('refuses direct library action calls on an upload-only field', function (): void {
    $owner = TestMediaOwner::query()->create(['title' => 'Target']);
    $asset = $owner->attachMedia(MediaInput::fromString(filamentTestPng(), 'library.png'))->toCollection('gallery')->save();
    $page = Livewire::test(MediaFormPage::class, ['recordId' => $owner->id])->instance();
    if (!$page instanceof MediaFormPage) {
        throw new LogicException('Expected media form.');
    }
    $field = $page->form->getFlatFields()['preview'];
    if (!$field instanceof VaulterFileUpload) {
        throw new LogicException('Expected upload field.');
    }
    $action = $field->getAction('browseLibrary')?->getActionFunction() ?? throw new LogicException('Missing action.');
    $action(['blob_id' => $asset->blobId], $field);

    expect($field->getMediaItems())->toBe([]);
});

it('rejects a tampered blob reference', function (string $tampering): void {
    $owner = TestMediaOwner::query()->create(['title' => 'Target']);
    $blob = Media::uploadStandalone(MediaInput::fromString(filamentTestPng(), 'photo.png'));
    $source = TestMediaOwner::query()->create(['title' => 'Source']);
    $source->attachMedia(MediaInput::fromString(filamentTestPng(50), 'other.png'))->toCollection('preview')->save();
    $token = match ($tampering) {
        'blob' => Livewire::test(MediaFormPage::class, ['recordId' => $source->id])->get('data.preview.0.blob_ref'),
        'actor' => MediaFieldState::issueBlobRef($blob->id, 'data.preview', 'other'),
        default => 'fake',
    };
    expect($token)->toBeString();

    Livewire::test(MediaFormPage::class, ['recordId' => $owner->id])
        ->set('data.preview', [['blob_id' => $blob->id, 'blob_ref' => $token]])
        ->call('save')->assertHasErrors(['data.preview']);
    expect($owner->firstMedia('preview'))->toBeNull();
})->with(['blob', 'actor', 'forged']);

it('binds references to a field and expires them', function (): void {
    $token = MediaFieldState::issueBlobRef('123', 'data.preview', 'actor', 10);
    expect(MediaFieldState::verifyBlobRef($token, '123', 'data.preview', 'actor'))->toBeTrue()
        ->and(MediaFieldState::verifyBlobRef($token, '123', 'data.gallery', 'actor'))->toBeFalse();
    $token = MediaFieldState::issueBlobRef('123', 'data.preview', 'actor', 0);
    expect(MediaFieldState::verifyBlobRef($token, '123', 'data.preview', 'actor'))->toBeFalse();
});

it('reopens and saves persisted standalone and attached media without requiring fresh references', function (): void {
    $blob = Media::uploadStandalone(MediaInput::fromString(filamentTestPng(), 'saved.png'));
    $owner = TestMediaOwner::query()->create(['title' => 'Saved', 'standalone_blob' => $blob->id]);
    $attachment = $owner->attachMedia(MediaInput::fromString(filamentTestPng(50), 'cover.png'))->toCollection('preview')->save();

    $page = Livewire::test(MediaFormPage::class, ['recordId' => $owner->id]);
    expect($page->get('data.standalone_blob.0.blob_ref'))->toBeString()
        ->and($page->get('data.preview.0.blob_ref'))->toBeString();
    $page->set('data.standalone_blob', $blob->id)
        ->set('data.preview.0.blob_ref', null)
        ->call('save')->assertHasNoErrors();

    expect($page->get('submitted.standalone_blob'))->toBe($blob->id)
        ->and($owner->firstMedia('preview')?->id)->toBe($attachment->id);
});

it('checks stored bytes against standalone constraints despite forged metadata', function (string $constraint): void {
    $bytes = $constraint === 'mime' ? 'plain text' : filamentTestPng().str_repeat('x', 1024);
    $blob = Media::uploadStandalone(MediaInput::fromString($bytes, 'file.png'));
    $owner = TestMediaOwner::query()->create(['title' => 'Saved', 'standalone_blob' => $blob->id]);

    Livewire::test(MediaFormPage::class, ['recordId' => $owner->id])
        ->set('data.standalone_blob.0.mime_type', 'image/png')
        ->set('data.standalone_blob.0.size_bytes', 1)
        ->call('save')->assertHasErrors(['data.standalone_blob']);
})->with(['mime', 'size']);

it('accepts a preview upload on reopening its record but rejects replay on another record', function (): void {
    $a = TestMediaOwner::query()->create(['title' => 'A']);
    $b = TestMediaOwner::query()->create(['title' => 'B']);
    $items = Livewire::test(MediaFormPage::class, ['recordId' => $a->id])
        ->callAction(TestAction::make('upload')->schemaComponent('preview', schema: 'form'),
            data: ['files' => [UploadedFile::fake()->createWithContent('preview.png', filamentTestPng())]])
        ->get('data.preview');

    Livewire::test(MediaFormPage::class, ['recordId' => $b->id])
        ->set('data.preview', $items)->call('save')->assertHasErrors(['data.preview']);
    Livewire::test(MediaFormPage::class, ['recordId' => $a->id])
        ->set('data.preview', $items)->call('save')->assertHasNoErrors();

    expect($b->firstMedia('preview'))->toBeNull()
        ->and($a->firstMedia('preview')?->blobId)->toBe($items[0]['blob_id']);
});

it('saves a preview uploaded before the record receives its key', function (): void {
    $page = Livewire::test(MediaFormPage::class)
        ->callAction(TestAction::make('upload')->schemaComponent('preview', schema: 'form'),
            data: ['files' => [UploadedFile::fake()->createWithContent('preview.png', filamentTestPng())]])
        ->call('save')->assertHasNoErrors();

    expect($page->instance()->record->firstMedia('preview')?->fileName)->toBe('preview.png');
});

it('rejects unavailable standalone IDs without reading bytes', function (string $column, array $types): void {
    $id = Media::uploadStandalone(MediaInput::fromString(filamentTestPng(), 'file.png'))->id;
    Blob::query()->whereKey($id)->update([$column => $column === 'status' ? 'tombstoned' : now()]);
    $this->mock(BlobStore::class)->shouldNotReceive('read');

    expect(fn () => MediaFieldState::dehydrateStandalone(
        [$id], false, 'preview', acceptedMimeTypes: $types, statePath: 'data.preview',
        referenceScope: 'scope', allowedBlobIds: [$id], requireSignedRef: true,
    ))->toThrow(ValidationException::class, 'Media unavailable.');
})->with(['quarantined_at', 'integrity_failed_at', 'status'])->with([[[]], [['image/*']]]);

it('bounds standalone inspections before reading and checks each retained reference', function (): void {
    $id = Media::uploadStandalone(MediaInput::fromString(filamentTestPng(), 'file.png'))->id;
    $item = ['blob_id' => $id, 'blob_ref' => MediaFieldState::issueBlobRef($id, 'data.gallery', 'scope')];
    $store = app(BlobStore::class);
    $this->mock(BlobStore::class)->shouldReceive('read')->once()->with($id)->andReturnUsing($store->read(...));
    $validate = fn (array $items) => MediaFieldState::dehydrateStandalone(
        $items, true, 'gallery', acceptedMimeTypes: ['image/*'], statePath: 'data.gallery',
        referenceScope: 'scope', requireSignedRef: true, maxFiles: 2,
    );

    expect(fn () => $validate([$item, $item, $item]))->toThrow(ValidationException::class, 'at most 2')
        ->and(fn () => $validate([$item, ['blob_id' => $id, 'blob_ref' => 'forged']]))->toThrow(ValidationException::class, 'Invalid media reference.')
        ->and($validate([$item, $item]))->toBe([$id, $id]);
});
