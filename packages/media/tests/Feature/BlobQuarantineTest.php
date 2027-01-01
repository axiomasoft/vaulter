<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Vaulter\Media\Contracts\Attachments\MediaUrlResolver;
use Vaulter\Media\Data\Snapshots\MediaUrlContext;
use Vaulter\Media\Exceptions\Cas\BlobUnavailableException;
use Vaulter\Media\Facades\Media;
use Vaulter\Media\Models\Attachments\MediaAttachment;
use Vaulter\Media\Models\Attachments\MediaConversion;
use Vaulter\Media\Models\Cas\Blob;
use Vaulter\Media\Tests\Fixtures\MediaTestImages;
use Vaulter\Media\Tests\Fixtures\TestMediaEntry;
use Vaulter\Media\ValueObjects\Attachments\MediaInput;

beforeEach(function (): void {
    Storage::fake('local');
    config()->set('vaulter-media.disk', 'local');
    app()->instance(MediaUrlResolver::class, new class implements MediaUrlResolver
    {
        public function url(MediaUrlContext $context): ?string
        {
            return 'https://cdn.example/public';
        }

        public function temporaryUrl(MediaUrlContext $context, DateTimeInterface $expiresAt): ?string
        {
            return 'https://cdn.example/signed';
        }
    });

    $this->owner = (new TestMediaEntry)->newFromBuilder(['id' => 1]);
    $this->input = MediaInput::fromString('quarantine fixture', 'fixture.txt');
    $this->attachment = Media::attach($this->owner, $this->input, 'attachments');
});

it('withholds quarantined URLs even from custom resolvers and hides library assets', function (): void {
    $id = $this->attachment->id;
    $blobId = $this->attachment->blobId;
    $expires = now()->addHour();
    expect(Media::url($id))->toBe('https://cdn.example/public')
        ->and(Media::temporaryUrl($id, $expires))->toBe('https://cdn.example/signed')
        ->and(Media::browseAssets()->items)->toHaveCount(1);

    Blob::query()->whereKey($blobId)->update(['quarantined_at' => now()]);

    expect(Media::url($id))->toBeNull()
        ->and(Media::temporaryUrl($id, $expires))->toBeNull()
        ->and(Media::find($id)->url)->toBeNull()
        ->and(Media::browseAssets()->items)->toBe([])
        ->and(Media::assetForBlob($blobId))->toBeNull();
});

it('rejects quarantined bytes with a locked response', function (string $operation): void {
    $blobId = $this->attachment->blobId;
    Blob::query()->whereKey($blobId)->update(['quarantined_at' => now()]);

    expect(fn () => match ($operation) {
        'attachBlob' => Media::attachBlob($this->owner, $blobId, 'attachments'),
        'attach' => Media::attach($this->owner, $this->input, 'attachments'),
        'uploadStandalone' => Media::uploadStandalone($this->input),
        'generate' => Media::generateConversions($this->attachment->id),
    })->toThrow(function (BlobUnavailableException $exception): void {
        expect($exception->httpStatus())->toBe(423)
            ->and($exception->problemCode())->toBe('content_unavailable');
    });
})->with(['attachBlob', 'attach', 'uploadStandalone', 'generate']);

it('skips quarantined variants even when regeneration deduplicates to the same bytes', function (): void {
    $input = MediaInput::fromString(MediaTestImages::splitRedBluePng(400, 100), 'image.png');
    $attachment = Media::attach($this->owner, $input, 'gallery');
    $variants = Media::generateConversions($attachment->id, ['card'], $this->owner);
    Blob::query()->whereKey($variants['card']->blobId)->update(['quarantined_at' => now()]);

    expect(Media::url($attachment->id, 'card'))->toBeNull()
        ->and(Media::temporaryUrl($attachment->id, now()->addHour(), 'card'))->toBeNull()
        ->and(Media::generateConversions($attachment->id, ['card'], $this->owner))->toBe([]);
});

it('rolls back an attachment quarantined between inspection and pinning', function (): void {
    MediaAttachment::created(function (MediaAttachment $row): void {
        Blob::query()->whereKey($row->blob_id)->update(['quarantined_at' => now()]);
    });

    expect(fn () => Media::attachBlob($this->owner, $this->attachment->blobId, 'attachments'))
        ->toThrow(BlobUnavailableException::class, 'is quarantined');
    expect(MediaAttachment::query()->count())->toBe(1);
});

it('rejects a source quarantined while committing the encoded output', function (): void {
    $input = MediaInput::fromString(MediaTestImages::splitRedBluePng(400, 100), 'image.png');
    $attachment = Media::attach($this->owner, $input, 'gallery');
    Blob::created(function () use ($attachment): void {
        Blob::query()->whereKey($attachment->blobId)->update(['quarantined_at' => now()]);
    });

    expect(fn () => Media::generateConversions($attachment->id, ['card'], $this->owner))
        ->toThrow(BlobUnavailableException::class, 'is quarantined');
    expect(MediaConversion::query()->where('attachment_id', $attachment->id)->count())->toBe(0);
});

it('does not resolve a library asset or URL for an unattached committed blob', function (): void {
    $blob = Media::uploadStandalone(MediaInput::fromString('private bytes', 'private.txt'));

    expect(Media::assetForBlob($blob->id))->toBeNull();
});
