<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Data\CopyOptions;
use Vaulter\Drive\Data\UploadOptions;
use Vaulter\Drive\Data\UploadSource;
use Vaulter\Drive\Testing\Access\AccessTestHelpers;
use Vaulter\Drive\Testing\Drive\DriveTestHelpers;
use Vaulter\Media\Models\Cas\Blob;

beforeEach(function (): void {
    Storage::fake('local');
});

it('copies node and current version attributes and charges the exact logical size', function (): void {
    $this->travelTo(now()->startOfSecond());
    $drive = DriveTestHelpers::drive();
    $dest = $drive->folders()->create('Destination');
    $source = $drive->files()->upload(UploadSource::fromStream(DriveTestHelpers::streamFor('first'), 'source.txt'), new UploadOptions(declaredMimeType: 'text/plain'));
    $drive->actingAs(DriveTestHelpers::actor($drive, 7))->files()->addRevision($source, UploadSource::fromStream(DriveTestHelpers::streamFor('second bytes'), $source->name));
    app(VaulterDatabase::class)->write(fn () => DriveTestHelpers::model($source)->forceFill(['properties' => ['acme' => ['k' => 'v']], 'inherit_grants' => false])->save());
    $head = DriveTestHelpers::model($source)->file()->firstOrFail()->currentRevision()->firstOrFail();
    $used = $drive->model()->refresh()->used_bytes;

    AccessTestHelpers::grant($source, RoleRegistry::OWNER, subjectId: 17);
    $copy = $drive->actingAs(DriveTestHelpers::actor($drive, 17))->nodes()->copy($source, $dest);
    $file = DriveTestHelpers::model($copy)->file()->firstOrFail();
    $version = DriveTestHelpers::model($copy)->file()->firstOrFail()->currentRevision()->firstOrFail();

    expect($copy->parentId)->toEqual($dest->id)
        ->and($copy->name)->toBe('source.txt')
        ->and($copy->mimeType)->toBe('text/plain')
        ->and($copy->extension)->toBe($source->extension)
        ->and($copy->sizeBytes)->toBe(12)
        ->and($copy->properties)->toBe(['acme' => ['k' => 'v']])
        ->and($copy->inheritsAccess)->toBeFalse()
        ->and($copy->createdBy)->toEqual('17')
        ->and($file->node_id)->toEqual($copy->id)
        ->and($file->size_bytes)->toBe(12)
        ->and($file->mime_type)->toBe('text/plain')
        ->and($file->revision_count)->toBe(1)
        ->and($file->current_revision_id)->toEqual($version->getKey())
        ->and($version->number)->toBe(1)
        ->and($version->blob_id)->toEqual($head->blob_id)
        ->and($version->sha256)->toBe($head->sha256)
        ->and($version->size_bytes)->toBe(12)
        ->and($version->mime_type)->toBe($head->mime_type)
        ->and($version->original_name)->toBe($head->original_name)
        ->and($version->created_by)->toEqual(17)
        ->and($version->committed_at->equalTo(now()))->toBeTrue()
        ->and($drive->model()->refresh()->used_bytes)->toBe($used + 12)
        ->and(Blob::query()->count())->toBe(2);

    $sourceEdge = $head->blobs()->sole()->pivot;
    $copyEdge = $version->blobs()->sole()->pivot;
    foreach (['role', 'ordinal', 'offset_bytes', 'length_bytes'] as $attribute) {
        expect($copyEdge->{$attribute})->toBe($sourceEdge->{$attribute});
    }
});

it('charges only live copied descendants and excludes trashed children', function (): void {
    $drive = DriveTestHelpers::drive();
    $folder = $drive->folders()->create('Folder');
    $drive->files()->upload(UploadSource::fromStream(DriveTestHelpers::streamFor('abc'), 'live.bin'), new UploadOptions(parent: $folder));
    $trashed = $drive->files()->upload(UploadSource::fromStream(DriveTestHelpers::streamFor('old bytes'), 'trashed.bin'), new UploadOptions(parent: $folder));
    $drive->nodes()->trash($trashed);
    $used = $drive->model()->refresh()->used_bytes;

    $copy = $drive->nodes()->copy($folder, options: new CopyOptions(name: 'Copy'));

    expect(DriveTestHelpers::model($copy)->children()->pluck('name')->all())->toBe(['live.bin'])
        ->and($drive->model()->refresh()->used_bytes)->toBe($used + 3);
});

it('preserves sibling order and nested parents while copying only live branches', function (): void {
    $drive = DriveTestHelpers::drive();
    $root = $drive->folders()->create('Source');
    $first = $drive->folders()->create('Z', $root);
    $second = $drive->folders()->create('A', $root);
    $nested = $drive->folders()->create('Nested', $first);
    $drive->folders()->create('Nested', $second);
    $drive->files()->upload(UploadSource::fromString('abc', 'leaf.txt'), new UploadOptions(parent: $nested));
    $hidden = $drive->folders()->create('Hidden', $first);
    $drive->folders()->create('Excluded', $hidden);
    $drive->nodes()->trash($hidden);
    $used = $drive->model()->refresh()->used_bytes;

    $copy = $drive->nodes()->copy($root, options: new CopyOptions(name: 'Copy'));
    $branches = DriveTestHelpers::model($copy)->children()->orderBy('id')->get();
    expect($branches->pluck('name')->all())->toBe(['Z', 'A'])
        ->and($branches->firstOrFail()->children()->sole()->children()->sole()->name)->toBe('leaf.txt')
        ->and($branches->firstOrFail('name', 'A')->children()->sole()->name)->toBe('Nested')
        ->and($branches->firstOrFail('name', 'A')->children()->sole()->children()->count())->toBe(0)
        ->and($drive->model()->refresh()->used_bytes)->toBe($used + 3);
});
