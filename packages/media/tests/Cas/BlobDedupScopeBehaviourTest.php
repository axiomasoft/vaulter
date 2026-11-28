<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Vaulter\Media\Contracts\Cas\BlobStore;
use Vaulter\Media\Models\Cas\Blob;
use Vaulter\Media\Tests\Cas\CasTestHelpers;
use Vaulter\Media\ValueObjects\Cas\BlobScope;

/**
 * The dedup scope decides what shares one physical object:
 * tenant (tenant_id + sha256; a drive without a tenant keeps to itself), storage
 * (storage_id + sha256) or off (nothing). Nothing is shared across tenants.
 * The scope-qualified storage_key keeps two scopes from ever colliding on one
 * object, so one scope's GC can never touch another's bytes.
 */
beforeEach(function (): void {
    Storage::fake('local');
});

it('global is no longer built: tenants share no scope', function (): void {
    expect(fn (): BlobScope => BlobScope::forUpload('global', '1', '10'))->toThrow(InvalidArgumentException::class);
});

it('tenant without a tenant: identical bytes on different disks give TWO blobs', function (): void {
    $store = app(BlobStore::class);

    $a = CasTestHelpers::row($store->commit(CasTestHelpers::streamFor('shared'), scope: BlobScope::forUpload('tenant', null, (string) 10)));
    $b = CasTestHelpers::row($store->commit(CasTestHelpers::streamFor('shared'), scope: BlobScope::forUpload('tenant', null, (string) 20)));
    $c = CasTestHelpers::row($store->commit(CasTestHelpers::streamFor('shared'), scope: BlobScope::forUpload('tenant', null, (string) 10)));

    expect($b->getKey())->not->toBe($a->getKey())
        ->and($c->getKey())->toBe($a->getKey())
        ->and($a->storage_key)->toStartWith('d-10/')
        ->and($b->storage_key)->toStartWith('d-20/');
});

it('off: identical bytes on one disk give TWO blobs', function (): void {
    $store = app(BlobStore::class);

    $a = CasTestHelpers::row($store->commit(CasTestHelpers::streamFor('shared'), scope: BlobScope::forUpload('off', '1', (string) 10)));
    $b = CasTestHelpers::row($store->commit(CasTestHelpers::streamFor('shared'), scope: BlobScope::forUpload('off', '1', (string) 10)));

    expect($b->getKey())->not->toBe($a->getKey())
        ->and($a->dedup_scope)->toBe('off')
        ->and($a->storage_key)->toStartWith('o-')
        ->and(Storage::disk('local')->allFiles())->toHaveCount(2);
});

it('tenant: identical bytes in different tenants give TWO blobs and two objects', function (): void {
    config()->set('vaulter-media.dedup.scope', 'tenant');
    $store = app(BlobStore::class);

    $a = CasTestHelpers::row($store->commit(CasTestHelpers::streamFor('shared'), scope: BlobScope::forUpload((string) config('vaulter-media.dedup.scope'), (string) 1, 'unused')));
    $b = CasTestHelpers::row($store->commit(CasTestHelpers::streamFor('shared'), scope: BlobScope::forUpload((string) config('vaulter-media.dedup.scope'), (string) 2, 'unused')));

    expect($b->getKey())->not->toBe($a->getKey())
        ->and(Blob::query()->count())->toBe(2)
        ->and($a->sha256)->toBe($b->sha256)
        ->and($a->storage_key)->not->toBe($b->storage_key)
        ->and($a->storage_key)->toStartWith('t-1/')
        ->and($b->storage_key)->toStartWith('t-2/')
        ->and(Storage::disk('local')->allFiles())->toHaveCount(2);
});

it('keeps opaque tenant scopes byte exact under the database collation', function (string $first, string $second): void {
    $store = app(BlobStore::class);
    $a = CasTestHelpers::row($store->commit(CasTestHelpers::streamFor('same scoped bytes'), BlobScope::tenant($first)));
    $b = CasTestHelpers::row($store->commit(CasTestHelpers::streamFor('same scoped bytes'), BlobScope::tenant($second)));
    $repeated = CasTestHelpers::row($store->commit(CasTestHelpers::streamFor('same scoped bytes'), BlobScope::tenant($first)));

    expect($a->id)->not->toBe($b->id)->and($repeated->id)->toBe($a->id)
        ->and($a->scope_key)->toBe('tenant:'.$first)->and($b->scope_key)->toBe('tenant:'.$second)
        ->and($a->storage_key)->not->toBe($b->storage_key)->and(Blob::query()->count())->toBe(2)
        ->and(Storage::disk('local')->allFiles())->toHaveCount(2);
})->with([
    'ASCII case' => ['Acme', 'acme'],
    'Unicode case' => ['Équipe', 'équipe'],
    'trailing space' => ['Acme', 'Acme '],
]);

it('compares the whole storage key including trailing spaces', function (): void {
    $store = app(BlobStore::class);
    $blob = CasTestHelpers::row($store->commit(CasTestHelpers::streamFor('scoped bytes'), BlobScope::tenant('Acme')));

    expect(Blob::query()->where('storage_key', $blob->storage_key)->exists())->toBeTrue()
        ->and(Blob::query()->where('storage_key', $blob->storage_key.' ')->exists())->toBeFalse();
});

it('storage: identical bytes in different storages give TWO blobs', function (): void {
    config()->set('vaulter-media.dedup.scope', 'drive');
    $store = app(BlobStore::class);

    $a = CasTestHelpers::row($store->commit(CasTestHelpers::streamFor('shared'), scope: BlobScope::forUpload((string) config('vaulter-media.dedup.scope'), null, (string) 10)));
    $b = CasTestHelpers::row($store->commit(CasTestHelpers::streamFor('shared'), scope: BlobScope::forUpload((string) config('vaulter-media.dedup.scope'), null, (string) 20)));

    expect($b->getKey())->not->toBe($a->getKey())
        ->and(Blob::query()->count())->toBe(2)
        ->and($a->storage_key)->toStartWith('d-10/')
        ->and($b->storage_key)->toStartWith('d-20/')
        ->and($a->dedup_scope)->toBe('drive')
        ->and((string) $a->storage_id)->toBe('10')
        ->and($a->tenant_id)->toBeNull()
        ->and((string) $b->storage_id)->toBe('20')
        ->and($b->tenant_id)->toBeNull();
});

it('the storage scope keys on drive_id, not tenant_id', function (): void {
    config()->set('vaulter-media.dedup.scope', 'drive');
    $store = app(BlobStore::class);

    // Same storage, different tenants → still ONE blob (tenant is irrelevant in
    // storage scope).
    $a = CasTestHelpers::row($store->commit(CasTestHelpers::streamFor('shared'), scope: BlobScope::forUpload((string) config('vaulter-media.dedup.scope'), (string) 1, (string) 10)));
    $b = CasTestHelpers::row($store->commit(CasTestHelpers::streamFor('shared'), scope: BlobScope::forUpload((string) config('vaulter-media.dedup.scope'), (string) 2, (string) 10)));

    expect($b->getKey())->toBe($a->getKey())
        ->and(Blob::query()->count())->toBe(1);
});
