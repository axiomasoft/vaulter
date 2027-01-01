<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Vaulter\Configuration\DatabaseOptions;
use Vaulter\Configuration\IdsOptions;
use Vaulter\Contracts\Tenancy\TenantResolver;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Media\Attachments\SyncAttachmentItem;
use Vaulter\Media\Cas\BlobGarbageCollector;
use Vaulter\Media\Configuration\MediaOptions;
use Vaulter\Media\Content\ImmutableContentIdentity;
use Vaulter\Media\Content\ScanInput;
use Vaulter\Media\Content\ScanResult;
use Vaulter\Media\Content\SignedContentUrl;
use Vaulter\Media\Contracts\Cas\BlobPins;
use Vaulter\Media\Contracts\Cas\ContentScanner;
use Vaulter\Media\Contracts\Cas\DirectContentUrlSigner;
use Vaulter\Media\Enums\Cas\BlobStatus;
use Vaulter\Media\Enums\Cas\ScanVerdict;
use Vaulter\Media\Exceptions\Attachments\AttachmentNotFoundException;
use Vaulter\Media\Exceptions\Attachments\InfectedMediaException;
use Vaulter\Media\Exceptions\Attachments\MediaCollectionConstraintException;
use Vaulter\Media\Facades\Media;
use Vaulter\Media\Models\Attachments\MediaAttachment;
use Vaulter\Media\Models\Cas\Blob;
use Vaulter\Media\Schema\MediaSchema;
use Vaulter\Media\Tests\Fixtures\MediaTestImages;
use Vaulter\Media\Tests\Fixtures\MutableTestTenantResolver;
use Vaulter\Media\Tests\Fixtures\TestMediaEntry;
use Vaulter\Media\ValueObjects\Attachments\AssetQuery;
use Vaulter\Media\ValueObjects\Attachments\FocalPoint;
use Vaulter\Media\ValueObjects\Attachments\MediaInput;
use Vaulter\Schema\AutoIncrementIds;

beforeEach(function (): void {
    Storage::fake('local');
    config()->set('vaulter-media.disk', 'local');
    config()->set('vaulter-media.gc.grace_hours', 1);
    config()->set('vaulter-media.gc.orphan_grace_hours', 1);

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

it('attaches, reads, replaces single-file slots, and enforces collection constraints', function (): void {
    $entry = TestMediaEntry::query()->create(['title' => 'First']);

    expect($entry->hasMedia('preview'))->toBeFalse()
        ->and($entry->firstMedia('preview'))->toBeNull()
        ->and($entry->firstMediaUrl('preview'))->toBe('https://cdn.example/fallback-preview.webp')
        ->and($entry->firstMediaUrl('preview', 'thumb'))->toBe('https://cdn.example/fallback-thumb.webp');

    $pngOne = MediaTestImages::png(200, 120, 10, 20, 30);
    $first = $entry->attachMedia(MediaInput::fromString($pngOne, 'hero.png'))
        ->withName('Hero Banner')
        ->withFocalPoint(new FocalPoint(0.25, 0.75))
        ->withProperties(['alt' => 'Main hero'])
        ->toCollection('preview')
        ->save();

    expect($first->collection)->toBe('preview')
        ->and($first->name)->toBe('Hero Banner')
        ->and($first->fileName)->toBe('hero.png')
        ->and($first->mimeType)->toBe('image/png')
        ->and($first->width)->toBe(200)
        ->and($first->height)->toBe(120)
        ->and($first->focalPoint?->canonicalKey())->toBe('0.2500,0.7500')
        ->and($first->property('alt'))->toBe('Main hero')
        ->and($entry->hasMedia('preview'))->toBeTrue()
        ->and($entry->firstMedia('preview')?->id)->toBe($first->id)
        ->and($entry->firstMediaUrl('preview'))->toBeString();

    // Single-file collection replaces the previous attachment and releases its BlobPin
    $pngTwo = MediaTestImages::png(160, 160, 200, 50, 50);
    $second = $entry->attachMedia(MediaInput::fromString($pngTwo, 'replacement.png'))
        ->toCollection('preview')
        ->save();

    expect($entry->media('preview'))->toHaveCount(1)
        ->and($entry->firstMedia('preview')?->id)->toBe($second->id)
        ->and(Media::find($first->id))->toBeNull();

    $pins = app(BlobPins::class);
    expect($pins->countByOwner()['media.attachment'] ?? 0)->toBe(1);

    // Rejects spoofed MIME type (plain text masquerading as PNG) via magic-byte sniffing
    expect(fn () => $entry->attachMedia(MediaInput::fromString('not actually a png', 'evil.png', 'image/png'))->toCollection('preview')->save())
        ->toThrow(MediaCollectionConstraintException::class);

    // Rejects maxFiles overflow on gallery (limit 3)
    $entry->attachMedia(MediaInput::fromString(MediaTestImages::png(50, 50, 1, 2, 3), 'g1.png'))->toCollection('gallery')->save();
    $entry->attachMedia(MediaInput::fromString(MediaTestImages::png(50, 50, 4, 5, 6), 'g2.png'))->toCollection('gallery')->save();
    $entry->attachMedia(MediaInput::fromString(MediaTestImages::png(50, 50, 7, 8, 9), 'g3.png'))->toCollection('gallery')->save();

    expect(fn () => $entry->attachMedia(MediaInput::fromString(MediaTestImages::png(50, 50, 10, 11, 12), 'g4.png'))->toCollection('gallery')->save())
        ->toThrow(MediaCollectionConstraintException::class);

    // Rejects unregistered collections when strict_collections is enabled
    config()->set('vaulter-media.attachments.strict_collections', true);
    expect(fn () => $entry->attachMedia(MediaInput::fromString('hello', 'note.txt'))->toCollection('unknown_slot')->save())
        ->toThrow(MediaCollectionConstraintException::class);
});

it('keeps an inconclusive PNG upload generic and rejects it even when declarations are trusted', function (): void {
    $entry = TestMediaEntry::query()->create(['title' => 'Binary upload']);
    $upload = UploadedFile::fake()->createWithContent('fake.png', str_repeat("\x00\x81\xff", 64));
    $input = MediaInput::fromUploadedFile($upload);

    expect($input->declaredMimeType())->toBe('image/png');
    foreach (['preview', 'trusted'] as $collection) {
        expect(fn () => $entry->attachMedia($input)->toCollection($collection)->save())
            ->toThrow(MediaCollectionConstraintException::class);
    }

    $saved = $entry->attachMedia($input)->toCollection('binary')->save();
    expect(Media::find($saved->id)?->mimeType)->toBe('application/octet-stream');
});

it('limits declared PDF fallback to opted-in collections and inconclusive bytes', function (): void {
    $entry = TestMediaEntry::query()->create(['title' => 'Declared PDF']);
    $input = MediaInput::fromString(str_repeat("\x00\x81\xff", 64), 'fake.pdf', 'application/pdf');

    expect(fn () => $entry->attachMedia($input)->toCollection('pdf')->save())
        ->toThrow(MediaCollectionConstraintException::class);

    $saved = $entry->attachMedia($input)->toCollection('trusted')->save();
    expect($saved->mimeType)->toBe('application/octet-stream')
        ->and(fn () => $entry->attachExistingBlob($saved->blobId)->toCollection('pdf')->save())
        ->toThrow(MediaCollectionConstraintException::class);

    $text = MediaInput::fromString('plain text', 'fake.pdf', 'application/pdf');
    expect(fn () => $entry->attachMedia($text)->toCollection('trusted')->save())
        ->toThrow(MediaCollectionConstraintException::class);
});

it('rejects a sniffed JPEG header without readable dimensions', function (): void {
    $entry = TestMediaEntry::query()->create(['title' => 'Truncated JPEG']);
    $input = MediaInput::fromString("\xff\xd8\xff\xe0\x00\x10JFIF\0", 'header.jpg');

    expect(fn () => $entry->attachMedia($input)->toCollection('preview')->save())
        ->toThrow(MediaCollectionConstraintException::class, 'image/jpeg');
});

it('accepts a detected PNG and PDF without trusting declarations', function (): void {
    $entry = TestMediaEntry::query()->create(['title' => 'Detected types']);
    $png = MediaInput::fromString(MediaTestImages::png(20, 10, 1, 2, 3), 'valid.png', 'application/pdf');
    $image = $entry->attachMedia($png)->toCollection('preview')->save();
    expect($image->mimeType)->toBe('image/png')
        ->and($image->width)->toBe(20)
        ->and($image->height)->toBe(10);

    $pdf = MediaInput::fromString(<<<'PDF'
%PDF-1.4
1 0 obj
<</Type/Catalog/Pages 2 0 R>>
endobj
2 0 obj
<</Type/Pages/Kids[3 0 R]/Count 1>>
endobj
3 0 obj
<</Type/Page/Parent 2 0 R/MediaBox[0 0 100 100]/Resources<<>>>>
endobj
xref
0 4
0000000000 65535 f
0000000009 00000 n
0000000054 00000 n
0000000105 00000 n
trailer
<</Size 4/Root 1 0 R>>
startxref
184
%%EOF
PDF, 'valid.pdf', 'image/png');
    expect($entry->attachMedia($pdf)->toCollection('pdf')->save()->mimeType)->toBe('application/pdf');
});

it('deduplicates CAS blobs, supports zero-copy attachExistingBlob, and cooperates with 2-phase GC', function (): void {
    $entryA = TestMediaEntry::query()->create(['title' => 'Entry A']);
    $entryB = TestMediaEntry::query()->create(['title' => 'Entry B']);
    $pins = app(BlobPins::class);

    $bytes = MediaTestImages::png(120, 90, 50, 150, 80);
    $attA = $entryA->attachMedia(MediaInput::fromString($bytes, 'shared.png'))->toCollection('preview')->save();
    $attB = $entryB->attachExistingBlob($attA->blobId)->withName('Reused Banner')->toCollection('preview')->save();

    expect($attB->blobId)->toBe($attA->blobId)
        ->and(Blob::query()->count())->toBe(1)
        ->and($pins->countByOwner()['media.attachment'] ?? 0)->toBe(2);

    // GC must preserve the blob while at least one attachment pin exists
    Media::detach($attA->id);
    expect($pins->countByOwner()['media.attachment'] ?? 0)->toBe(1);

    $gc = app(BlobGarbageCollector::class);
    $this->travel(2)->hours();
    expect($gc->mark(graceHours: 1)['tombstoned'])->toBe(0);
    $gc->sweep();
    expect(Blob::query()->find($attA->blobId))->not->toBeNull();

    // Deleting entry B releases the final pin via InteractsWithMedia deleting hook; 2-phase GC can then tombstone & sweep it
    $entryB->delete();
    expect(MediaAttachment::query()->count())->toBe(0)
        ->and($pins->countByOwner()['media.attachment'] ?? 0)->toBe(0);

    expect($gc->mark(graceHours: 1)['tombstoned'])->toBe(1)
        ->and(Blob::query()->find($attA->blobId)?->status)->toBe(BlobStatus::Tombstoned);

    $storageKey = Blob::query()->findOrFail($attA->blobId)->storage_key;
    $this->travel(2)->hours();
    $gc->sweep();
    expect(Blob::query()->find($attA->blobId)?->status)->toBe(BlobStatus::Deleted)
        ->and(Storage::disk('local')->exists($storageKey))->toBeFalse();
});

it('reorders and atomically synchronizes gallery collections', function (): void {
    $entry = TestMediaEntry::query()->create(['title' => 'Gallery']);
    $one = $entry->attachMedia(MediaInput::fromString(MediaTestImages::png(60, 60, 10, 10, 10), 'one.png'))->toCollection('gallery')->save();
    $two = $entry->attachMedia(MediaInput::fromString(MediaTestImages::png(60, 60, 20, 20, 20), 'two.png'))->toCollection('gallery')->save();
    $three = $entry->attachMedia(MediaInput::fromString(MediaTestImages::png(60, 60, 30, 30, 30), 'three.png'))->toCollection('gallery')->save();

    $entry->reorderMedia('gallery', [$three->id, $one->id, $two->id]);
    $orderedIds = array_map(static fn ($s): string => $s->id, $entry->media('gallery'));
    expect($orderedIds)->toBe([$three->id, $one->id, $two->id]);

    // syncCollection keeps $two (with updated title + focal point), drops $one and $three, and attaches a new image
    $synced = $entry->syncMediaCollection('gallery', [
        SyncAttachmentItem::keep(
            attachmentId: $two->id,
            name: 'Updated Two',
            focalPoint: new FocalPoint(0.1, 0.9),
            updateFocalPoint: true,
            customProperties: ['alt' => 'Second shot'],
        ),
        SyncAttachmentItem::fromInput(
            input: MediaInput::fromString(MediaTestImages::png(60, 60, 90, 90, 90), 'four.png'),
            name: 'Four',
        ),
    ]);

    expect($synced)->toHaveCount(2)
        ->and($synced[0]->id)->toBe($two->id)
        ->and($synced[0]->name)->toBe('Updated Two')
        ->and($synced[0]->focalPoint?->canonicalKey())->toBe('0.1000,0.9000')
        ->and($synced[0]->property('alt'))->toBe('Second shot')
        ->and($synced[1]->name)->toBe('Four')
        ->and(Media::find($one->id))->toBeNull()
        ->and(Media::find($three->id))->toBeNull();
});

it('rejects infected files via ContentScanner and hides URLs for encrypted blobs', function (): void {
    $entry = TestMediaEntry::query()->create(['title' => 'Security']);

    app()->bind(ContentScanner::class, static fn (): ContentScanner => new class implements ContentScanner
    {
        public function key(): string
        {
            return 'test-scanner';
        }

        public function version(): string
        {
            return '1.0.0';
        }

        public function scan(ScanInput $input): ScanResult
        {
            return new ScanResult(ScanVerdict::Infected);
        }
    });

    expect(fn () => $entry->attachMedia(MediaInput::fromString(MediaTestImages::png(40, 40), 'infected.png'))->toCollection('preview')->save())
        ->toThrow(InfectedMediaException::class)
        ->and($entry->hasMedia('preview'))->toBeFalse();

    // Unbind scanner and verify encrypted blob never gets a direct public URL
    app()->offsetUnset(ContentScanner::class);
    $clean = $entry->attachMedia(MediaInput::fromString(MediaTestImages::png(40, 40), 'secret.png'))->toCollection('preview')->save();
    expect(Media::url($clean->id))->toBeString();

    // Mark blob as encrypted via raw update to simulate KMS-encrypted blob
    Blob::query()->whereKey($clean->blobId)->update(['encryption_key_id' => 99]);
    expect(Media::url($clean->id))->toBeNull()
        ->and(Media::temporaryUrl($clean->id, now()->addMinutes(5)))->toBeNull();
});

it('resolves temporary URLs via DirectContentUrlSigner when bound', function (): void {
    $entry = TestMediaEntry::query()->create(['title' => 'Signed']);
    $att = $entry->attachMedia(MediaInput::fromString(MediaTestImages::png(50, 50), 'signed.png'))->toCollection('preview')->save();

    app()->bind(DirectContentUrlSigner::class, static fn (): DirectContentUrlSigner => new class implements DirectContentUrlSigner
    {
        public function sign(ImmutableContentIdentity $content, DateTimeImmutable $expiresAt): SignedContentUrl
        {
            return new SignedContentUrl(
                url: sprintf('https://signed.example/%s?exp=%d', $content->storageKey, $expiresAt->getTimestamp()),
                expiresAt: $expiresAt,
                contentIdentity: $content->sha256,
                storageVersion: $content->storageVersion,
            );
        }
    });

    $expires = now()->addMinutes(10);
    $url = $entry->firstMediaTemporaryUrl('preview', $expires);

    expect($url)->toStartWith('https://signed.example/')
        ->and($url)->toEndWith('?exp='.$expires->getTimestamp());
});

it('enforces multi-tenant isolation across browseAssets, find, attachBlob, and detach', function (): void {
    config()->set('vaulter.tenancy.enabled', true);
    config()->set('vaulter.tenancy.resolver', MutableTestTenantResolver::class);

    MutableTestTenantResolver::set('tenant-a');
    app()->singleton(TenantResolver::class, MutableTestTenantResolver::class);

    $entryA = TestMediaEntry::query()->create(['title' => 'Tenant A Entry']);
    $attA = $entryA->attachMedia(MediaInput::fromString(MediaTestImages::png(80, 60, 11, 22, 33), 'alpha.png'))
        ->withName('Alpha Asset')
        ->toCollection('preview')
        ->save();

    $pageA = Media::browseAssets(new AssetQuery(search: 'Alpha'));
    expect($pageA->items)->toHaveCount(1)
        ->and($pageA->items[0]->blobId)->toBe($attA->blobId)
        ->and(Media::assetForBlob($attA->blobId))->not->toBeNull();

    // Switch to tenant B: tenant A's assets and attachments must be completely invisible & protected
    MutableTestTenantResolver::set('tenant-b');
    $entryB = TestMediaEntry::query()->create(['title' => 'Tenant B Entry']);

    expect(Media::browseAssets(new AssetQuery(search: 'Alpha'))->items)->toBe([])
        ->and(Media::assetForBlob($attA->blobId))->toBeNull()
        ->and(Media::find($attA->id))->toBeNull()
        ->and(fn () => $entryB->attachExistingBlob($attA->blobId)->toCollection('preview')->save())
        ->toThrow(AttachmentNotFoundException::class);

    // Cross-tenant detach is a safe no-op and never deletes tenant A's attachment
    Media::detach($attA->id);
    MutableTestTenantResolver::set('tenant-a');
    expect(Media::find($attA->id))->not->toBeNull();
});

it('locks an empty slot before replacement, limit checks and sort allocation', function (bool $remote): void {
    $database = app(VaulterDatabase::class);
    if ($database->driver() === 'pgsql') {
        $this->markTestSkipped('PostgreSQL uses advisory locks.');
    }

    $entry = TestMediaEntry::query()->create(['title' => 'Slot']);
    if ($remote) {
        config()->set('database.connections.media_owner', ['driver' => 'sqlite', 'database' => ':memory:']);
        $entry->setConnection('media_owner');
    }

    $connection = $database->connection();
    $options = app(DatabaseOptions::class);
    $slots = $options->table('media_slots');
    $attachments = $options->table('media_attachments');
    $queries = [];
    $connection->listen(static function (QueryExecuted $event) use ($connection, $slots, $attachments, &$queries): void {
        if ($event->connection === $connection && $connection->transactionLevel() > 0
            && (str_contains($event->sql, $slots) || str_contains($event->sql, $attachments) || str_contains($event->sql, 'test_media_entries'))) {
            $queries[] = strtolower($event->sql);
        }
    });

    $usesSlot = $remote || $database->driver() === 'sqlite';
    $assertLocked = static function (string $read) use (&$queries, $usesSlot, $slots, $attachments): void {
        if ($usesSlot) {
            expect($queries[0])->toStartWith('insert into')->toContain($slots);
        } else {
            expect($queries[0])->toContain('test_media_entries')->toEndWith('for update');
        }
        expect($queries[1])->toContain($attachments)->toContain($read);
        $queries = [];
    };

    $input = MediaInput::fromString(MediaTestImages::png(32, 32, 1, 2, 3), 'slot.png');
    $first = $entry->attachMedia($input)->toCollection('preview')->save();
    $assertLocked('order by');
    $replacement = $entry->attachExistingBlob($first->blobId)->toCollection('preview')->save();
    $assertLocked('order by');
    expect($entry->media('preview'))->toHaveCount(1)
        ->and($entry->firstMedia('preview')?->id)->toBe($replacement->id);

    $append = fn (string $slot) => $entry->attachExistingBlob($first->blobId)->toCollection($slot)->save();
    foreach ([0, 1, 2] as $position) {
        expect($append('gallery')->sortOrder)->toBe($position);
        $assertLocked('count(');
        expect($append('binary')->sortOrder)->toBe($position);
        $assertLocked('max(');
    }
    expect(fn () => $append('gallery'))->toThrow(MediaCollectionConstraintException::class);
    $assertLocked('count(');
    expect($entry->media('gallery'))->toHaveCount(3)
        ->and($connection->table($slots)->count())->toBe($usesSlot ? 3 : 0);
})->with(['local owner' => false, 'remote owner' => true]);

it('holds the SQLite writer lock through the outer transaction even for an empty slot', function (): void {
    $database = app(VaulterDatabase::class);
    if ($database->driver() !== 'sqlite') {
        $this->markTestSkipped('SQLite writer contention.');
    }

    $entry = TestMediaEntry::query()->create(['title' => 'Concurrent writers']);
    $file = tempnam(sys_get_temp_dir(), 'media-slots-');
    $original = app(DatabaseOptions::class);
    try {
        config()->set('database.connections.slot_writer', ['driver' => 'sqlite', 'database' => $file]);
        app()->instance(DatabaseOptions::class, new DatabaseOptions(connection: 'slot_writer'));
        $schema = app(MediaSchema::class);
        $schema->create('media_slots');
        $schema->create('media_attachments');

        $other = new PDO('sqlite:'.$file);
        $other->exec('PRAGMA busy_timeout = 0');
        $database->transaction(function () use ($entry, $other): void {
            expect($entry->clearMediaCollection('preview'))->toBe(0);
            expect(fn () => $other->exec('BEGIN IMMEDIATE'))->toThrow(PDOException::class, 'database is locked');
        });

        $other->exec('BEGIN IMMEDIATE');
        $other->exec('ROLLBACK');
    } finally {
        app()->instance(DatabaseOptions::class, $original);
        unlink($file);
    }
});

function seedLibraryAttachment(int $id, int $blobId, array $state = []): void
{
    if ($blobId === $id) {
        Blob::query()->insert($state + [
            'id' => $blobId,
            'scope_key' => 'library',
            'disk' => 'local',
            'sha256' => hash('sha256', (string) $blobId),
            'size_bytes' => 1,
            'storage_key' => 'library/'.$blobId,
            'status' => BlobStatus::Committed->value,
        ]);
    }

    MediaAttachment::query()->insert([
        'id' => $id,
        'model_type' => TestMediaEntry::class,
        'model_id' => 1,
        'blob_id' => $blobId,
        'name' => 'Asset '.$id,
        'file_name' => $id.'.txt',
        'mime_type' => 'text/plain',
        'size_bytes' => 1,
        'created_at' => now(),
    ]);
}

it('pages library assets by latest matching attachment without repeating blobs after inserts', function (): void {
    seedLibraryAttachment(1, 1);
    seedLibraryAttachment(2, 2);
    seedLibraryAttachment(3, 3);
    seedLibraryAttachment(4, 1);

    $first = Media::browseAssets(new AssetQuery(perPage: 2));
    expect(array_column($first->items, 'name'))->toBe(['Asset 4', 'Asset 3'])
        ->and($first->items[0]->attachmentCount)->toBe(2)
        ->and($first->scanned)->toBe(2)
        ->and($first->nextCursor)->not->toBeNull();

    seedLibraryAttachment(5, 5);
    $last = Media::browseAssets(new AssetQuery(perPage: 2, cursor: $first->nextCursor));
    expect(array_column($last->items, 'name'))->toBe(['Asset 2'])
        ->and($last->scanned)->toBe(1)
        ->and($last->nextCursor)->toBeNull();
});

it('accepts a legacy library offset and resumes with a keyset cursor', function (): void {
    foreach (range(1, 3) as $id) {
        seedLibraryAttachment($id, $id);
    }

    $page = Media::browseAssets(new AssetQuery(perPage: 1, cursor: base64_encode('o:1')));
    expect($page->items[0]->name)->toBe('Asset 2');
    seedLibraryAttachment(4, 4);
    $next = Media::browseAssets(new AssetQuery(perPage: 1, cursor: $page->nextCursor));
    expect($next->items[0]->name)->toBe('Asset 1')
        ->and($next->nextCursor)->toBeNull();
});

it('binds library cursors numerically for a custom integer strategy', function (): void {
    app()->instance(IdsOptions::class, new IdsOptions(
        strategy: 'custom',
        strategies: ['custom' => AutoIncrementIds::class],
    ));
    seedLibraryAttachment(1, 1);
    seedLibraryAttachment(2, 2);

    $first = Media::browseAssets(new AssetQuery(perPage: 1));
    $next = Media::browseAssets(new AssetQuery(perPage: 1, cursor: $first->nextCursor));

    expect(array_column($next->items, 'name'))->toBe(['Asset 1'])
        ->and($next->nextCursor)->toBeNull();
});

it('applies configured blob scopes before limiting the library page', function (): void {
    $model = new class extends Blob {};
    $model::addGlobalScope('visible', static fn (Builder $query) => $query->where('id', 1));
    config()->set('vaulter-media.models.blob', $model::class);
    app()->forgetInstance(MediaOptions::class);
    seedLibraryAttachment(1, 1);
    seedLibraryAttachment(2, 2);

    $page = Media::browseAssets(new AssetQuery(perPage: 1));

    expect(array_column($page->items, 'name'))->toBe(['Asset 1'])
        ->and($page->nextCursor)->toBeNull();
});

it('excludes unavailable blobs before limiting the library page', function (): void {
    seedLibraryAttachment(1, 1);
    seedLibraryAttachment(2, 2, ['quarantined_at' => now()]);
    seedLibraryAttachment(3, 3, ['status' => BlobStatus::Pending->value]);
    seedLibraryAttachment(4, 4, ['integrity_failed_at' => now()]);

    $page = Media::browseAssets(new AssetQuery(perPage: 1));
    expect(array_column($page->items, 'name'))->toBe(['Asset 1'])
        ->and($page->nextCursor)->toBeNull();
});

it('limits the library group query and hydrates only the requested attachments and blobs', function (): void {
    foreach (range(1, 12) as $id) {
        seedLibraryAttachment($id, $id);
    }

    $queries = [];
    app(VaulterDatabase::class)->connection()->listen(static function (QueryExecuted $event) use (&$queries): void {
        if (str_contains($event->sql, 'media_attachments')) {
            $queries[] = strtolower($event->sql);
        }
    });
    $attachments = $blobs = 0;
    MediaAttachment::retrieved(static function () use (&$attachments): void {
        $attachments++;
    });
    Blob::retrieved(static function () use (&$blobs): void {
        $blobs++;
    });

    Media::browseAssets(new AssetQuery(perPage: 2));
    expect($queries[0])->toContain('limit 3', 'count(*)')
        ->and($attachments)->toBe(2)
        ->and($blobs)->toBe(2);

    if (app(VaulterDatabase::class)->connection() instanceof PostgresConnection) {
        expect($queries[0])->toContain('row_number()')->not->toContain('max(id)');
    }
});

it('adds the library index to existing attachment tables and tolerates a fresh schema', function (): void {
    $migration = require __DIR__.'/../../database/migrations/0001_01_01_000107_add_library_index_to_v_media_attachments_table.php';
    $schema = app(VaulterDatabase::class)->connection()->getSchemaBuilder();
    $table = app(DatabaseOptions::class)->table('media_attachments');
    $columns = ['tenant_id', 'blob_id', 'id'];

    $migration->down();
    expect($schema->hasIndex($table, $columns))->toBeFalse();
    $migration->up();
    $migration->up();
    expect($schema->hasIndex($table, $columns))->toBeTrue();
});
