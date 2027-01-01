<?php

declare(strict_types=1);

use Aws\CommandInterface;
use Aws\Exception\AwsException;
use Aws\MockHandler;
use Aws\Result;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\AwsS3V3\PortableVisibilityConverter;
use PHPUnit\Framework\Assert;
use Vaulter\Contracts\Tenancy\TenantResolver;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Drive\Actions\Files\IngestFileAction;
use Vaulter\Drive\Content\RevisionBlobLinks;
use Vaulter\Drive\Data\Files\IngestFileInput;
use Vaulter\Drive\Data\UploadSource;
use Vaulter\Drive\Enums\NodeKind;
use Vaulter\Drive\Exceptions\Nodes\NodeNameConflictException;
use Vaulter\Drive\Exceptions\Quota\QuotaExceededException;
use Vaulter\Drive\Models\FileRevision;
use Vaulter\Drive\Models\Node;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Drive\Testing\Drive\DriveTestHelpers;
use Vaulter\Media\Cas\BlobStore;
use Vaulter\Media\Contracts\Cas\BlobPins;
use Vaulter\Media\Contracts\Cas\ContentStore;
use Vaulter\Media\Contracts\Cas\StagedObject;
use Vaulter\Media\Encryption\KeyManagementPort;
use Vaulter\Media\Enums\Cas\BlobStatus;
use Vaulter\Media\Models\Cas\Blob;
use Vaulter\Media\ValueObjects\Cas\BlobScope;
use Vaulter\Testing\Tenancy\MutableTenantResolver;

// DatabaseMigrations leaves the real outermost transaction and its retries visible.
it('promotes once outside SQL and reuses prepared bytes across Drive attempts', function (bool $retry, bool $standalone): void {
    Storage::fake('local');
    $connection = app(VaulterDatabase::class)->connection();
    $real = app(ContentStore::class);
    $store = Mockery::mock(ContentStore::class);
    $store->shouldReceive('keyFor')->once()->andReturnUsing($real->keyFor(...));
    $store->shouldReceive('exists')->andReturnUsing($real->exists(...));
    $store->shouldReceive('promote')->once()->andReturnUsing(function (StagedObject $staged, string $key, ?string $disk) use ($real, $connection): void {
        expect($connection->transactionLevel())->toBe(0)
            ->and(Blob::query()->count())->toBe(0);
        $real->promote($staged, $key, $disk);
    });
    $store->shouldReceive('get')->once()->andReturnUsing(function (string $key, ?string $disk) use ($real, $connection) {
        expect($connection->transactionLevel())->toBe(0);

        return $real->get($key, $disk);
    });
    app()->instance(ContentStore::class, $store);
    $drive = DriveTestHelpers::drive();
    $attempts = 0;
    FileRevision::created(function () use (&$attempts, $retry): void {
        expect(app(BlobPins::class)->countByOwner())->toBe([]);
        if (++$attempts === 1) {
            if ($retry) {
                throw new PDOException('SQLSTATE[HY000]: General error: 5 database is locked', 5);
            }

            throw new RuntimeException('refuse revision');
        }
    });

    $upload = fn () => $drive->files()->upload(UploadSource::fromString('once', 'once.txt'));
    if ($standalone) {
        $stream = DriveTestHelpers::streamFor('once');
        try {
            app(IngestFileAction::class)->execute(
                DriveContext::system($drive->model(), 'ingest retry'),
                new IngestFileInput($drive->model(), $stream, 'once.txt'),
            );
        } finally {
            fclose($stream);
        }
    } elseif ($retry) {
        $upload();
    } else {
        expect($upload)->toThrow(RuntimeException::class, 'refuse revision');
    }

    expect(Blob::query()->count())->toBe($retry ? 1 : 0)
        ->and($attempts)->toBe($retry ? 2 : 1)
        ->and($drive->model()->refresh()->used_bytes)->toBe($retry ? 4 : 0)
        ->and(Node::query()->where('kind', NodeKind::File->value)->count())->toBe($retry ? 1 : 0)
        ->and(FileRevision::query()->count())->toBe($retry ? 1 : 0)
        ->and(app(BlobPins::class)->countByOwner())->toBe($retry ? [RevisionBlobLinks::OWNER_TYPE => 1] : []);
})->with([
    'action retry' => [true, true],
    'operation retry' => [true, false],
    'terminal rollback' => [false, false],
]);

it('publishes only inside the transaction and recovers a swept or damaged object', function (bool $sweep): void {
    $disk = Storage::fake('local');
    $store = app(BlobStore::class);
    $database = app(VaulterDatabase::class);
    $scope = BlobScope::storage('1');
    $stream = DriveTestHelpers::streamFor('once');
    $staged = app(ContentStore::class)->stage($stream);
    fclose($stream);

    try {
        $first = $store->prepareStaged($staged, $scope);
        $other = $store->prepareStaged($staged, $scope);
        expect($first->wroteObject)->toBeTrue()
            ->and($other->wroteObject)->toBeFalse()
            ->and($other->verified)->toBeTrue()
            ->and(Blob::query()->count())->toBe(0)
            ->and(app(BlobPins::class)->countByOwner())->toBe([]);
        $winner = $database->transaction(fn () => $store->commitPrepared($other, $staged));
        $row = $database->transaction(fn () => $store->commitPrepared($first, $staged));
        $store->discardPrepared($first);
        expect($row->id)->toBe($winner->id)
            ->and($disk->get($first->storageKey))->toBe('once');

        if (!$sweep) {
            $disk->put($first->storageKey, 'oops');
        }
        $prepared = $store->prepareStaged($staged, $scope);
        expect($prepared->needsRepair)->toBe(!$sweep)
            ->and($disk->get($first->storageKey))->toBe($sweep ? 'once' : 'oops');
        if ($sweep) {
            $disk->delete($first->storageKey);
        }
        $healed = $database->transaction(fn () => $store->commitPrepared($prepared, $staged));
        expect($healed->id)->toBe($winner->id)
            ->and($disk->get($first->storageKey))->toBe('once')
            ->and(Blob::query()->count())->toBe(1);
    } finally {
        $staged->discard();
    }
})->with(['swept after preparation' => true, 'damaged before preparation' => false]);

it('keeps the encrypted object readable after a sweep between competing preparations', function (): void {
    $disk = Storage::fake('local');
    $keys = Mockery::mock(KeyManagementPort::class);
    $keys->shouldReceive('wrap')->andReturnUsing(fn (string $dek): array => ['key_id' => 1, 'wrapped_dek' => $dek]);
    $keys->shouldReceive('unwrap')->andReturnUsing(fn (int|string $id, string $wrapped): string => $wrapped);
    app()->instance(KeyManagementPort::class, $keys);
    $store = app(BlobStore::class);
    $scope = BlobScope::storage('1');
    $stream = DriveTestHelpers::streamFor('secret');
    $staged = app(ContentStore::class)->stage($stream);
    fclose($stream);

    try {
        $first = $store->prepareStaged($staged, $scope);
        $disk->delete($first->storageKey);
        $second = $store->prepareStaged($staged, $scope);
        $adopted = $store->prepareStaged($staged, $scope);
        expect($second->wrappedDek !== null)->toBeTrue()
            ->and($second->wrappedDek !== $first->wrappedDek)->toBeTrue()
            ->and($adopted->wrappedDek)->toBe($second->wrappedDek)
            ->and($adopted->wroteObject)->toBeFalse();
        $row = app(VaulterDatabase::class)->transaction(fn () => $store->commitPrepared($first, $staged));
        expect($row->wrapped_dek)->toBe($second->wrappedDek);
        $reader = $store->read($row->id) ?? throw new RuntimeException('Missing encrypted object.');
        expect(stream_get_contents($reader))->toBe('secret');
        fclose($reader);
    } finally {
        $staged->discard();
    }
});

it('leaves no losing blob when a second upload conflicts on name', function (): void {
    Storage::fake('local');
    $drive = DriveTestHelpers::drive();
    $drive->files()->upload(UploadSource::fromString('winner', 'once.txt'));
    expect(fn () => $drive->files()->upload(UploadSource::fromString('loser', 'once.txt')))
        ->toThrow(NodeNameConflictException::class)
        ->and(Blob::query()->sole()->sha256)->toBe(hash('sha256', 'winner'))
        ->and(app(BlobPins::class)->countByOwner())->toBe([RevisionBlobLinks::OWNER_TYPE => 1]);
});

it('publishes no blob when quota is exhausted after the unlocked check', function (): void {
    $disk = Storage::fake('local');
    $drive = DriveTestHelpers::drive()->model();
    $context = DriveContext::system($drive, 'quota race');
    $stream = DriveTestHelpers::streamFor('once');
    $action = app(IngestFileAction::class);
    $input = new IngestFileInput($drive, $stream, 'once.txt');
    $prepared = $action->prepare($context, $input);
    try {
        expect(fn () => $action->withPreparedBlob($context, $prepared, function (Closure $attach) use ($drive, $input) {
            app(VaulterDatabase::class)->write(fn () => $drive->forceFill(['quota_bytes' => 1])->save());

            return $attach($input);
        }))->toThrow(QuotaExceededException::class)
            ->and(Blob::query()->count())->toBe(0)
            ->and(app(BlobPins::class)->countByOwner())->toBe([])
            ->and($drive->refresh()->used_bytes)->toBe(0)
            ->and($disk->allFiles())->toBe([]);
    } finally {
        $prepared->discard();
        fclose($stream);
    }
});

it('adopts the committed S3 version and deletes only its own redundant version', function (): void {
    if (!class_exists(MockHandler::class) || !class_exists(PortableVisibilityConverter::class)) {
        Assert::markTestSkipped('S3 dependencies are unavailable.');
    }
    $mock = new MockHandler;
    $missing = static fn (CommandInterface $command): never => throw new AwsException('missing', $command, ['response' => new Response(404)]);
    $winner = ['VersionId' => 'winner', 'ETag' => 'winner-etag', 'ContentLength' => 4];
    $mock->append(
        $missing,
        new Result(['VersionId' => 'loser', 'ETag' => 'loser-etag']),
        $missing,
        new Result($winner),
        new Result($winner),
        static function (CommandInterface $command) use ($winner): Result {
            expect([$command->getName(), $command['VersionId']])->toBe(['HeadObject', 'winner']);

            return new Result($winner);
        },
        static function (CommandInterface $command): Result {
            expect([$command->getName(), $command['VersionId']])->toBe(['DeleteObject', 'loser']);

            return new Result;
        },
        new Result($winner),
    );
    Storage::set('versioned-s3', Storage::build([
        'driver' => 's3', 'region' => 'us-east-1', 'bucket' => 'cas-bucket',
        'credentials' => ['key' => 'test', 'secret' => 'test'], 'handler' => $mock,
    ]));
    $store = app(BlobStore::class);
    $scope = BlobScope::storage('1');
    $stream = DriveTestHelpers::streamFor('once');
    $staged = app(ContentStore::class)->stage($stream);
    fclose($stream);

    try {
        $first = $store->prepareStaged($staged, $scope, 'versioned-s3');
        $second = $store->prepareStaged($staged, $scope, 'versioned-s3');
        $database = app(VaulterDatabase::class);
        $database->transaction(fn () => $store->commitPrepared($second, $staged));
        $row = $database->transaction(fn () => $store->commitPrepared($first, $staged));
        $hit = $store->prepareStaged($staged, $scope, 'versioned-s3');
        expect($row->storage_version)->toBe('winner')
            ->and($hit->verified)->toBeFalse()
            ->and($hit->needsRepair)->toBeFalse()
            ->and($hit->wroteObject)->toBeFalse();
    } finally {
        $staged->discard();
    }
});

it('reclaims a deleted blob recreated by an upload whose revision rolls back', function (): void {
    $disk = Storage::fake('local');
    config()->set('vaulter-media.dedup.scope', 'drive');
    $drive = DriveTestHelpers::drive();
    $scope = BlobScope::storage((string) $drive->model()->id);
    app(BlobStore::class)->commit(DriveTestHelpers::streamFor('once'), $scope);
    $row = Blob::query()->sole();
    app(VaulterDatabase::class)->write(fn () => $row->forceFill(['status' => BlobStatus::Deleted])->save());
    $disk->delete($row->storage_key);
    FileRevision::created(function () use ($disk, $row): void {
        expect($disk->get($row->storage_key))->toBe('once');
        throw new RuntimeException('refuse revision');
    });

    expect(fn () => $drive->files()->upload(UploadSource::fromString('once', 'once.txt')))
        ->toThrow(RuntimeException::class, 'refuse revision')
        ->and($row->refresh()->status)->toBe(BlobStatus::Deleted)
        ->and($disk->exists($row->storage_key))->toBeFalse();
});

it('reclaims the losing tenant preparation on another disk only after commit', function (): void {
    $local = Storage::fake('local');
    $other = Storage::fake('other');
    config()->set('vaulter-media.dedup.scope', 'tenant');
    config()->set('vaulter.tenancy.enabled', true);
    config()->set('vaulter.tenancy.resolver', MutableTenantResolver::class);
    $resolver = new MutableTenantResolver;
    $resolver->tenant = '1';
    app()->instance(TenantResolver::class, $resolver);
    $winner = DriveTestHelpers::drive();
    $loser = DriveTestHelpers::drive()->model();
    $database = app(VaulterDatabase::class);
    $database->write(fn () => $loser->forceFill(['disk' => 'other'])->save());
    $context = DriveContext::system($loser, 'tenant dedup');
    $stream = DriveTestHelpers::streamFor('once');
    $action = app(IngestFileAction::class);
    $input = new IngestFileInput($loser, $stream, 'once.txt');
    $prepared = $action->prepare($context, $input);
    try {
        $action->withPreparedBlob($context, $prepared, function (Closure $attach) use ($winner, $other, $input, $database) {
            $winner->files()->upload(UploadSource::fromString('once', 'winner.txt'));
            $key = Blob::query()->sole()->storage_key;

            return $database->transaction(function () use ($attach, $input, $other, $key) {
                $receipt = $attach($input);
                expect($other->get($key))->toBe('once');

                return $receipt;
            });
        });
        $row = Blob::query()->sole();
        expect($row->disk)->toBe('local')
            ->and($local->get($row->storage_key))->toBe('once')
            ->and($other->exists($row->storage_key))->toBeFalse();
    } finally {
        $prepared->discard();
        fclose($stream);
    }
});
