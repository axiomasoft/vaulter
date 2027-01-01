<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Media\Cas\BlobGarbageCollector;
use Vaulter\Media\Cas\BlobLock;
use Vaulter\Media\Cas\BlobStore;
use Vaulter\Media\Cas\FlysystemStorageDriver;
use Vaulter\Media\Cas\Sha256ContentStore;
use Vaulter\Media\Configuration\MediaOptions;
use Vaulter\Media\Contracts\Cas\ContentStore;
use Vaulter\Media\Contracts\Cas\StagedObject;
use Vaulter\Media\Data\Snapshots\BlobSnapshot;
use Vaulter\Media\Enums\Cas\BlobStatus;
use Vaulter\Media\Exceptions\Cas\BlobUnavailableException;
use Vaulter\Media\Models\Cas\Blob;
use Vaulter\Media\Repositories\Cas\BlobStoreRepository;
use Vaulter\Media\Tests\Cas\CasTestHelpers;
use Vaulter\Media\ValueObjects\Cas\BlobScope;

beforeEach(function (): void {
    Storage::fake('local');
    config()->set('vaulter-media.dedup.scope', 'tenant');
});

it('leaves a failed promotion unpinnable until the pending sweep reclaims its bytes', function (): void {
    $exploding = new class implements ContentStore
    {
        private readonly ContentStore $inner;

        public function __construct(?ContentStore $inner = null)
        {
            $this->inner = $inner ?? new Sha256ContentStore(app(FlysystemStorageDriver::class));
        }

        public function stage(mixed $stream): StagedObject
        {
            return $this->inner->stage($stream);
        }

        public function promote(StagedObject $staged, string $key, ?string $disk = null): void
        {
            $this->inner->promote($staged, $key, $disk);
            throw new RuntimeException('promote boom');
        }

        public function get(string $key, ?string $disk = null): mixed
        {
            return $this->inner->get($key, $disk);
        }

        public function exists(string $key, ?string $disk = null): bool
        {
            return false; // force the promote branch
        }

        public function delete(string $key, ?string $disk = null): void
        {
            $this->inner->delete($key, $disk);
        }

        public function keyFor(BlobScope $scope, string $sha256): string
        {
            return $this->inner->keyFor($scope, $sha256);
        }
    };

    $store = new BlobStore(
        content: $exploding,
        lock: app(BlobLock::class),
        blobs: app(BlobStoreRepository::class),
        database: app(VaulterDatabase::class),
        mediaConfig: app(MediaOptions::class),
    );

    expect(fn (): BlobSnapshot => $store->commit(stringStream('boom bytes'), scope: BlobScope::forUpload((string) config('vaulter-media.dedup.scope'), (string) 1, 'unused')))
        ->toThrow(RuntimeException::class, 'promote boom');

    $pending = Blob::query()->sole();
    expect($pending->status)->toBe(BlobStatus::Pending)
        ->and($pending->committed_at)->toBeNull()
        ->and($store->read($pending->id))->toBeNull()
        ->and(fn () => CasTestHelpers::pin($pending))->toThrow(BlobUnavailableException::class)
        ->and(CasTestHelpers::pins($pending))->toBe(0);
    Storage::disk('local')->assertExists($pending->storage_key);
    $gc = app(BlobGarbageCollector::class);
    expect($gc->sweepPending(1)['swept'])->toBe(0);
    $this->travel(2)->hours();
    expect($gc->sweepPending(1)['swept'])->toBe(1)
        ->and($pending->fresh()->status)->toBe(BlobStatus::Deleted);
    Storage::disk('local')->assertMissing($pending->storage_key);
});

it('the staged temp file is deleted after a successful commit', function (): void {
    $before = glob(sys_get_temp_dir().'/vaulter_cas_*') ?: [];

    app(BlobStore::class)->commit(stringStream('temp cleanup'), scope: BlobScope::forUpload((string) config('vaulter-media.dedup.scope'), (string) 1, 'unused'));

    $after = glob(sys_get_temp_dir().'/vaulter_cas_*') ?: [];

    expect(count($after))->toBeLessThanOrEqual(count($before));
})->group('serial', 'nofast');

function stringStream(string $bytes)
{
    $stream = fopen('php://temp', 'r+b');
    fwrite($stream, $bytes);
    rewind($stream);

    return $stream;
}

it('commitStaged keeps the temp file reusable across an outer SQL rollback', function (): void {
    $content = app(ContentStore::class);
    $staged = $content->stage(stringStream('reusable staged bytes'));
    $scope = BlobScope::tenant('1');
    try {
        expect(fn () => app(VaulterDatabase::class)->transaction(function () use ($staged, $scope): void {
            app(BlobStore::class)->commitStaged($staged, $scope);
            throw new RuntimeException('metadata rollback');
        }))->toThrow(RuntimeException::class, 'metadata rollback');
        expect(Blob::query()->count())->toBe(0)
            ->and(is_file($staged->path()))->toBeTrue();
        $blob = CasTestHelpers::row(app(BlobStore::class)->commitStaged($staged, $scope));
        expect(is_file($staged->path()))->toBeTrue()
            ->and(stream_get_contents(app(BlobStore::class)->read($blob->getKey())))->toBe('reusable staged bytes');
        expect(CasTestHelpers::row(app(BlobStore::class)->commitStaged($staged, $scope))->id)->toBe($blob->id);
    } finally {
        $staged->discard();
    }
    expect(is_file($staged->path()))->toBeFalse();
});
