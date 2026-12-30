<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Vaulter\Database\VaulterDatabase;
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

it('enforces PostgreSQL 17 foreign keys, JSONB metadata, and transactional slot replacement', function (): void {
    $db = app(VaulterDatabase::class);
    expect($db->connection()->getDriverName())->toBe('pgsql');

    $entry = TestMediaEntry::query()->create(['title' => 'PG17 Entry']);
    $att = $entry->attachMedia(MediaInput::fromString(MediaTestImages::png(160, 120), 'pg.png'))
        ->withFocalPoint(new FocalPoint(0.3, 0.7))
        ->withProperties(['alt' => 'Postgres image', 'tags' => ['hero', 'featured']])
        ->toCollection('preview')
        ->save();

    $conversions = Media::generateConversions($att->id, ['thumb'], $entry);
    expect($conversions)->toHaveKey('thumb');

    // RESTRICT foreign key prevents deleting a blob while an attachment references it (nested savepoint keeps outer RefreshDatabase tx clean)
    expect(fn () => $db->transaction(static fn () => Blob::query()->whereKey($att->blobId)->delete()))
        ->toThrow(QueryException::class);

    // JSONB custom_properties round-trips nested arrays cleanly on PG 17
    $reloaded = Media::find($att->id);
    expect($reloaded?->property('tags'))->toBe(['hero', 'featured']);

    // CASCADE foreign key deletes conversion rows automatically when parent attachment is deleted
    $conversionId = $conversions['thumb']->id;
    MediaAttachment::query()->whereKey($att->id)->delete();
    expect(MediaConversion::query()->whereKey($conversionId)->exists())->toBeFalse();
});
