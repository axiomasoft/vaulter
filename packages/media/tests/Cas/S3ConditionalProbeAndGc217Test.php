<?php

declare(strict_types=1);

use Aws\CommandInterface;
use Aws\MockHandler;
use Aws\Result;
use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use GuzzleHttp\Psr7\Response;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\AwsS3V3\AwsS3V3Adapter as FlysystemS3Adapter;
use League\Flysystem\Filesystem as Flysystem;
use Vaulter\Media\Cas\BlobGarbageCollector;
use Vaulter\Media\Cas\BlobStore;
use Vaulter\Media\Cas\FlysystemStorageDriver;
use Vaulter\Media\Cas\Sha256ContentStore;
use Vaulter\Media\Configuration\MediaOptions;
use Vaulter\Media\Content\ClamAvContentScanner;
use Vaulter\Media\Contracts\Cas\ContentScanner;
use Vaulter\Media\Enums\Cas\BlobStatus;
use Vaulter\Media\Models\Cas\Blob;
use Vaulter\Media\ValueObjects\Cas\BlobScope;

afterEach(function (): void {
    Carbon::setTestNow();
});

it('probes S3 conditional write support using If-None-Match: * and cleans up the probe object', function (): void {
    if (!class_exists(MockHandler::class) || !class_exists(FlysystemS3Adapter::class)) {
        test()->markTestSkipped('aws/aws-sdk-php or league/flysystem-aws-s3-v3 is not installed.');
    }

    $recorded = [];
    $seenKeys = [];

    $mock = new MockHandler;
    for ($i = 0; $i < 4; $i++) {
        $mock->append(static function (CommandInterface $cmd) use (&$recorded, &$seenKeys): Result {
            $recorded[] = [$cmd->getName(), $cmd['Key'] ?? null, $cmd['IfNoneMatch'] ?? null];
            if ($cmd->getName() === 'PutObject') {
                $k = (string) $cmd['Key'];
                if (isset($seenKeys[$k])) {
                    throw new S3Exception('Precondition failed', $cmd, [
                        'response' => new Response(412),
                        'code' => 'PreconditionFailed',
                    ]);
                }
                $seenKeys[$k] = true;

                return new Result(['ETag' => '"abc"', 'VersionId' => 'v1']);
            }
            if ($cmd->getName() === 'HeadObject') {
                $k = (string) $cmd['Key'];
                if (!isset($seenKeys[$k])) {
                    throw new S3Exception('Not found', $cmd, [
                        'response' => new Response(404),
                        'code' => 'NotFound',
                    ]);
                }

                return new Result(['ContentLength' => 17]);
            }
            if ($cmd->getName() === 'DeleteObject') {
                unset($seenKeys[(string) $cmd['Key']]);
            }

            return new Result([]);
        });
    }

    $client = new S3Client([
        'version' => 'latest',
        'region' => 'us-east-1',
        'credentials' => ['key' => 'test', 'secret' => 'test'],
        'handler' => $mock,
    ]);

    $flysystemAdapter = new FlysystemS3Adapter($client, 'vaulter-probe-bucket');
    $filesystem = new AwsS3V3Adapter(new Flysystem($flysystemAdapter), $flysystemAdapter, ['driver' => 's3', 'bucket' => 'vaulter-probe-bucket'], $client);
    Storage::set('s3probe', $filesystem);

    $ok = app(FlysystemStorageDriver::class)->probeConditionalWrite('s3probe', '_probe/cas');

    expect($ok)->toBeTrue()
        ->and($seenKeys)->toBe([])
        ->and($recorded)->toBe([
            ['PutObject', '_probe/cas', '*'],
            ['PutObject', '_probe/cas', '*'],
            ['HeadObject', '_probe/cas', null],
            ['DeleteObject', '_probe/cas', null],
        ]);
});

it('retains unreferenced tombstoned and pending blobs for 217 hours and resolves ClamAvContentScanner', function (): void {
    Storage::fake('local');
    config()->set('vaulter-media.gc.grace_hours', 217);
    config()->set('vaulter-media.gc.orphan_grace_hours', 217);
    config()->set('vaulter-drive.scan.scanner', ClamAvContentScanner::class);
    app()->forgetInstance(MediaOptions::class);
    app()->forgetInstance(BlobGarbageCollector::class);

    $scanner = app(ContentScanner::class);
    expect($scanner)->toBeInstanceOf(ClamAvContentScanner::class);

    $now = Carbon::parse('2026-11-30 00:00:00');
    Carbon::setTestNow($now);

    $stream = fopen('php://temp', 'r+b');
    fwrite($stream, 'retain-217h');
    rewind($stream);
    $snap = app(BlobStore::class)->commit($stream, BlobScope::forUpload('tenant', 't1', '1'));
    fclose($stream);

    $gc = app(BlobGarbageCollector::class);
    expect($gc->mark(217)['tombstoned'])->toBe(1);

    // At 216h: tombstoned blob is retained.
    Carbon::setTestNow($now->copy()->addHours(216));
    expect($gc->sweep()['swept'])->toBe(0)
        ->and(Blob::query()->whereKey($snap->id)->value('status'))->toBe(BlobStatus::Tombstoned);

    // At 218h: tombstoned blob is swept.
    Carbon::setTestNow($now->copy()->addHours(218));
    expect($gc->sweep()['swept'])->toBe(1)
        ->and(Blob::query()->whereKey($snap->id)->value('status'))->toBe(BlobStatus::Deleted);
});

it('stages content into CAS cleanly when stream flush succeeds', function (): void {
    Storage::fake('local');
    $store = app(Sha256ContentStore::class);
    $stream = fopen('php://temp', 'r+b');
    fwrite($stream, 'flush-ok');
    rewind($stream);

    $staged = $store->stage($stream);
    fclose($stream);

    expect($staged->sizeBytes())->toBe(8)
        ->and($staged->sha256())->toBe(hash('sha256', 'flush-ok'));

    $staged->discard();
});
