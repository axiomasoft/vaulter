<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Media\Cas\BlobGarbageCollector;
use Vaulter\Media\Cas\BlobLock;
use Vaulter\Media\Cas\BlobStore as DefaultBlobStore;
use Vaulter\Media\Cas\Sha256ContentStore;
use Vaulter\Media\Configuration\MediaOptions;
use Vaulter\Media\Contracts\Cas\BlobPins;
use Vaulter\Media\Contracts\Cas\BlobStore;
use Vaulter\Media\Contracts\Cas\ContentStore;
use Vaulter\Media\Contracts\Cas\StorageDriver;
use Vaulter\Media\Enums\Cas\BlobStatus;
use Vaulter\Media\Exceptions\Cas\BlobUnavailableException;
use Vaulter\Media\Models\Cas\Blob;
use Vaulter\Media\Repositories\Cas\BlobStoreRepository;
use Vaulter\Media\Tests\Cas\CasTestHelpers;
use Vaulter\Media\ValueObjects\Cas\BlobScope;

/*
 * A pin belongs to the transaction that writes its owner row: outside a VaulterDatabase transaction every
 * mutation is a LogicException and writes nothing. Committed migrations (no wrapping test transaction), so the
 * connection really is at level 0.
 */

beforeEach(function (): void {
    Storage::fake('local');
});

it('refuses pin, unpin and releaseOwner outside a transaction', function (): void {
    $blob = CasTestHelpers::row(app(BlobStore::class)->commit(CasTestHelpers::streamFor('outside'), BlobScope::tenant('1')));
    $pins = app(BlobPins::class);
    expect(app(VaulterDatabase::class)->connection()->transactionLevel())->toBe(0);

    expect(fn () => $pins->pin($blob->getKey(), CasTestHelpers::OWNER, 'r'))->toThrow(LogicException::class, 'must run inside')
        ->and(fn () => $pins->unpin($blob->getKey(), CasTestHelpers::OWNER, 'r'))->toThrow(LogicException::class, 'must run inside')
        ->and(fn () => $pins->releaseOwner(CasTestHelpers::OWNER))->toThrow(LogicException::class, 'must run inside')
        ->and(CasTestHelpers::pins($blob))->toBe(0);
});

it('pins inside a transaction and loses the pin with its rolled-back owner transaction', function (): void {
    $blob = CasTestHelpers::row(app(BlobStore::class)->commit(CasTestHelpers::streamFor('rolled back'), BlobScope::tenant('1')));

    expect(fn () => app(VaulterDatabase::class)->transaction(function () use ($blob): void {
        app(BlobPins::class)->pin($blob->getKey(), CasTestHelpers::OWNER, 'r');
        throw new RuntimeException('owner row failed');
    }))->toThrow(RuntimeException::class, 'owner row failed')
        ->and(CasTestHelpers::pins($blob))->toBe(0);

    CasTestHelpers::pin($blob, 'r');

    expect(CasTestHelpers::pins($blob))->toBe(1)
        ->and(app(BlobPins::class)->countByOwner())->toBe([CasTestHelpers::OWNER => 1]);
});

it('promotes and verifies every dedup hit without object identity outside SQL', function (): void {
    $db = app(VaulterDatabase::class);
    $inner = app(StorageDriver::class);
    $driver = Mockery::mock(StorageDriver::class);
    $driver->shouldReceive('exists')->andReturnUsing(function ($key, $disk) use ($db, $inner) {
        expect($db->connection()->transactionLevel())->toBe(0);

        return $inner->exists($key, $disk);
    });
    $driver->shouldReceive('put')->once()->andReturnUsing(function (...$args) use ($db, $inner) {
        $pending = Blob::query()->sole();
        expect($db->connection()->transactionLevel())->toBe(0)
            ->and($pending->status)->toBe(BlobStatus::Pending)
            ->and(fn () => CasTestHelpers::pin($pending))->toThrow(BlobUnavailableException::class);

        return $inner->put(...$args);
    });
    $driver->shouldReceive('disk')->twice()->andReturnUsing(function ($disk) use ($db, $inner) {
        expect($db->connection()->transactionLevel())->toBe(0);

        return $inner->disk($disk);
    });
    $reads = 0;
    $driver->shouldReceive('get')->twice()->andReturnUsing(function ($key, $disk) use ($db, $inner, &$reads) {
        expect($db->connection()->transactionLevel())->toBe(0);
        $reads++;

        return $inner->get($key, $disk);
    });
    $options = MediaOptions::fromArray(['gc' => ['integrity_check_interval_seconds' => 60]]);
    $store = new DefaultBlobStore(new Sha256ContentStore($driver), app(BlobLock::class), app(BlobStoreRepository::class), $db, $options);
    $commit = fn () => $store->commit(CasTestHelpers::streamFor('verified'), BlobScope::tenant('1'));
    $first = $commit();
    $this->travel(40)->seconds();
    expect($commit()->id)->toBe($first->id)->and($reads)->toBe(1);
    $this->travel(30)->seconds();
    expect($commit()->id)->toBe($first->id)->and($reads)->toBe(2);
});

it('adopts a concurrent winner that finishes while the first writer is promoting', function (): void {
    $scope = BlobScope::tenant('1');
    $driver = Mockery::mock(StorageDriver::class);
    $inner = app(StorageDriver::class);
    $driver->shouldReceive('exists')->andReturnUsing($inner->exists(...));
    $driver->shouldReceive('get')->andReturnUsing($inner->get(...));
    $winner = null;
    $driver->shouldReceive('put')->once()->andReturnUsing(function () use ($scope, &$winner) {
        expect(Blob::query()->sole()->status)->toBe(BlobStatus::Pending);
        $winner = app(BlobStore::class)->commit(CasTestHelpers::streamFor('shared'), $scope);

        return false;
    });
    $store = new DefaultBlobStore(new Sha256ContentStore($driver), app(BlobLock::class), app(BlobStoreRepository::class), app(VaulterDatabase::class), app(MediaOptions::class));
    $result = $store->commit(CasTestHelpers::streamFor('shared'), $scope);

    expect($result->id)->toBe($winner->id)
        ->and(Blob::query()->sole()->status)->toBe(BlobStatus::Committed)
        ->and(stream_get_contents($store->read($result)))->toBe('shared');
});

it('rechecks recent same-size local corruption under lock before replacing it', function (bool $alreadyRepaired): void {
    $db = app(VaulterDatabase::class);
    $scope = BlobScope::tenant('1');
    $row = CasTestHelpers::row(app(BlobStore::class)->commit(CasTestHelpers::streamFor('good'), $scope));
    expect($row->storage_version)->toBeNull()->and($row->etag)->toBeNull()
        ->and($row->integrity_checked_at)->not->toBeNull();
    Storage::disk('local')->put($row->storage_key, 'evil');

    $inner = app(StorageDriver::class);
    $driver = Mockery::mock(StorageDriver::class);
    $driver->shouldReceive('exists')->andReturnUsing($inner->exists(...));
    $driver->shouldReceive('disk')->andReturnUsing($inner->disk(...));
    $levels = [];
    $driver->shouldReceive('get')->andReturnUsing(function ($key, $disk) use ($inner, $db, &$levels, $alreadyRepaired) {
        $levels[] = $db->connection()->transactionLevel();
        if (count($levels) === 1 && $alreadyRepaired) {
            Storage::disk('local')->put($key, 'good');

            return CasTestHelpers::streamFor('evil');
        }

        return $inner->get($key, $disk);
    });
    foreach (['delete', 'put'] as $method) {
        $driver->shouldReceive($method)->andReturnUsing(function (...$args) use ($inner, $method, $db, $alreadyRepaired) {
            expect($alreadyRepaired)->toBeFalse()->and($db->connection()->transactionLevel())->toBe(1);

            return $inner->$method(...$args);
        });
    }
    $options = MediaOptions::fromArray(['gc' => ['integrity_check_interval_seconds' => 60]]);
    $store = new DefaultBlobStore(new Sha256ContentStore($driver), app(BlobLock::class), app(BlobStoreRepository::class), $db, $options);
    $store->commit(CasTestHelpers::streamFor('good'), $scope);
    expect(array_slice($levels, 0, 2))->toBe([0, 1])
        ->and(Storage::disk('local')->get($row->storage_key))->toBe('good');
})->with([false, true]);

it('reclaims a late write after a pending sweep unless another writer owns the path', function (bool $winner): void {
    $driver = Mockery::mock(StorageDriver::class);
    $inner = app(StorageDriver::class);
    $driver->shouldReceive('exists')->andReturnUsing($inner->exists(...));
    $driver->shouldReceive('delete')->andReturnUsing($inner->delete(...));
    $driver->shouldReceive('get')->andReturnUsing($inner->get(...));
    $driver->shouldReceive('put')->once()->andReturnUsing(function (...$args) use ($inner, $winner) {
        $this->travel(2)->hours();
        expect(app(BlobGarbageCollector::class)->sweepPending(1)['swept'])->toBe(1);
        expect($inner->put(...$args))->toBeTrue();
        if ($winner) {
            app(BlobStore::class)->commit(CasTestHelpers::streamFor('expired'), BlobScope::tenant('1'));
        }

        return true;
    });
    $store = new DefaultBlobStore(new Sha256ContentStore($driver), app(BlobLock::class), app(BlobStoreRepository::class), app(VaulterDatabase::class), app(MediaOptions::class));
    $commit = fn () => $store->commit(CasTestHelpers::streamFor('expired'), BlobScope::tenant('1'));
    if ($winner) {
        expect(stream_get_contents($store->read($commit())))->toBe('expired');

        return;
    }
    expect($commit)->toThrow(RuntimeException::class, 'swept during promotion')
        ->and(Blob::query()->sole()->status)->toBe(BlobStatus::Deleted)
        ->and(Storage::disk('local')->allFiles())->toBe([]);
})->with([false, true]);

it('repairs same-size corruption flagged after preparation before publishing', function (): void {
    $store = app(DefaultBlobStore::class);
    $scope = BlobScope::tenant('1');
    $database = app(VaulterDatabase::class);
    $staged = app(ContentStore::class)->stage(CasTestHelpers::streamFor('good'));
    try {
        $row = $store->commitStagedRow($staged, $scope);
        $prepared = $store->prepareStaged($staged, $scope);
        expect($prepared->verified)->toBeTrue();
        Storage::disk('local')->put($row->storage_key, 'oops');
        $database->transaction(function () use ($row): void {
            app(BlobLock::class)->acquire($row->scope_key, $row->sha256);
            app(BlobStoreRepository::class)->recordIntegrity($row, intact: false);
        });

        $published = $database->transaction(fn () => $store->commitPrepared($prepared, $staged));
        expect($published->refresh()->integrity_failed_at)->toBeNull()
            ->and(Storage::disk('local')->get($row->storage_key))->toBe('good');
    } finally {
        $staged->discard();
    }
});
