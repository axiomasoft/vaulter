<?php

declare(strict_types=1);

use GuzzleHttp\Psr7\StreamWrapper;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Vaulter\Drive\Contracts\DriveHandleFactory;
use Vaulter\Drive\Exceptions\Uploads\OffsetMismatchException;
use Vaulter\Drive\Models\Uploads\UploadSession;
use Vaulter\Drive\Testing\Drive\DriveTestHelpers;
use Vaulter\Drive\Tests\Uploads\UploadTestHelpers;
use Vaulter\Drive\Uploads\StagedUpload;
use Vaulter\Drive\Uploads\TusUploadHandler;
use Vaulter\Drive\Uploads\UploadsOf;

/**
 * The Blocker race: two concurrent tus PATCH that read the SAME
 * server offset must NOT both append — that silently corrupts the assembled file
 * (the losing chunk's bytes vanish while received_bytes still advances). SQLite
 * serialises writes and would show green on the defective code (pre-mortem R4), so
 * this test drives REAL concurrency with two forked processes on PostgreSQL,
 * released together by a barrier. The final compare-and-set under the session lock
 * makes exactly one PATCH win. The other receives a conflict.
 *
 * Provisioning: DB_CONNECTION=pgsql (+ DB_HOST/PORT/DATABASE/USERNAME/PASSWORD) on a
 * PHP build with pdo_pgsql and pcntl. Skipped otherwise.
 */
it('two concurrent PATCHes at the same offset: exactly one applies and the final sha256 matches the reference', function (): void {
    if (DB::connection()->getDriverName() !== 'pgsql') {
        $this->markTestSkipped('The concurrent-PATCH race is only observable on PostgreSQL (SQLite serialises writes).');
    }

    if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
        $this->markTestSkipped('The concurrency test needs the pcntl + posix extensions.');
    }

    // Allow large chunks so each PATCH's write is wide enough to genuinely overlap.
    config()->set('vaulter-drive.uploads.resumable.chunk_size', 64 * 1024 * 1024);
    Storage::fake('local');

    $chunkLen = 16 * 1024 * 1024;
    $payloads = [str_repeat('A', $chunkLen), str_repeat('B', $chunkLen)];
    $reference = [hash('sha256', $payloads[0]), hash('sha256', $payloads[1])];

    // A committed session (DatabaseMigrations → no wrapping transaction) both forked
    // children can see on their own connection.
    $storage = UploadTestHelpers::storage();
    $session = UploadTestHelpers::session($storage, totalSizeBytes: $chunkLen);
    $sessionKey = $session->getKey();

    $dir = sys_get_temp_dir().'/vlt_race_'.getmypid().'_'.bin2hex(random_bytes(4));
    mkdir($dir);

    $connection = DB::getDefaultConnection();
    $pids = [];

    foreach ($payloads as $i => $payload) {
        $pid = pcntl_fork();

        if ($pid === -1) {
            $this->fail('Unable to fork a child process for the concurrency test.');
        }

        if ($pid === 0) {
            // CHILD: take our OWN database connection (the inherited PDO must not be
            // shared), sync at the barrier, then fire the PATCH.
            $outcome = 'error';

            try {
                DB::purge($connection);
                DB::reconnect($connection);

                // Barrier: announce readiness, spin until both children are ready so
                // the two PATCH genuinely overlap.
                file_put_contents("$dir/ready.$i", '1');
                $spins = 0;
                while (count(glob("$dir/ready.*") ?: []) < 2 && $spins++ < 50_000) {
                    usleep(200);
                }

                app(TusUploadHandler::class)->patch(
                    UploadSession::query()->findOrFail($sessionKey),
                    UploadTestHelpers::streamFor($payload),
                    0,
                );

                $outcome = 'ok';
            } catch (Throwable $e) {
                $outcome = 'conflict:'.class_basename($e);
            }

            file_put_contents("$dir/result.$i", $outcome);

            // Hard-exit so PHPUnit's shutdown handlers do not run in the child (no
            // duplicate test output / teardown).
            posix_kill(getmypid(), SIGKILL);
        }

        $pids[] = $pid;
    }

    foreach ($pids as $pid) {
        pcntl_waitpid($pid, $status);
    }

    $results = [
        (string) @file_get_contents("$dir/result.0"),
        (string) @file_get_contents("$dir/result.1"),
    ];

    $okCount = count(array_filter($results, static fn (string $r): bool => $r === 'ok'));

    // The parent's inherited connection may have been disturbed by the children; take
    // a fresh one before reading back the outcome.
    DB::purge($connection);
    DB::reconnect($connection);

    $final = UploadSession::query()->findOrFail($sessionKey);

    $staged = app(StagedUpload::class);
    $stream = $staged->diskFor($final)->readStream($staged->keyFor($final).'.parts/'.$final->parts()->sole()->etag);
    $stagedSha = $stream !== null ? hashStream($stream) : null;

    // Cleanup.
    array_map(unlink(...), glob("$dir/*") ?: []);
    @rmdir($dir);

    // Exactly ONE PATCH applied (the other is a conflict); the pre-fix code lets both
    // win → okCount === 2.
    expect($okCount)->toBe(1, "results: {$results[0]} | {$results[1]}");

    // The staged bytes are exactly ONE untorn chunk, and received_bytes matches it.
    expect($final->received_bytes)->toBe($chunkLen)
        ->and($stagedSha)->toBeIn($reference);
});

/**
 * The DETERMINISTIC, sqlite-runnable sibling of the forked race above (review def.4):
 * the fix's core sub-invariant is that patch() reads the offset from the LOCKED FRESH
 * row (acquireForPatch → freshSession), NEVER the possibly-stale argument model. That
 * is testable without real concurrency — pass a session whose in-memory received_bytes
 * is stale versus the committed DB row and assert the handler acts on the DB value —
 * so it runs in the default suite and guards against a regression that reintroduces
 * use of the argument offset (which the PG-only fork test, always skipped on the
 * in-memory sqlite CI DB, would not catch).
 */
it('the offset comes from the FRESH locked row, not from the stale model argument', function (): void {
    config()->set('vaulter-drive.uploads.resumable.min_chunk_size', 0);
    Storage::fake('local');

    $storage = UploadTestHelpers::storage();
    $session = UploadTestHelpers::session($storage, totalSizeBytes: 100);

    // A STALE in-memory snapshot captured while received_bytes is still 0 — the value
    // a caller might hold from before the first PATCH.
    $stale = UploadSession::query()->findOrFail($session->getKey());
    expect($stale->received_bytes)->toBe(0);

    $handler = app(TusUploadHandler::class);

    // Advance the authoritative server offset to 10 through a FRESH model; the DB row
    // now says 10 while the $stale snapshot in memory still says 0.
    $handler->patch($session->fresh(), UploadTestHelpers::streamFor('0123456789'), 0);
    expect(UploadSession::query()->findOrFail($session->getKey())->received_bytes)->toBe(10);

    // PATCH with the STALE model at offset 0. Had the handler trusted the argument
    // model's received_bytes (0) it would ACCEPT this and clobber the staged bytes;
    // because it reads the offset from the LOCKED FRESH row (10) it REJECTS offset 0 as
    // a conflict. Reverting patch() to offset($session) instead of offset($locked)
    // makes this ACCEPT → the assertion goes RED: exactly the guarded regression.
    expect(fn () => $handler->patch($stale, UploadTestHelpers::streamFor('X'), 0))
        ->toThrow(OffsetMismatchException::class);

    // The staged bytes are untouched by the rejected stale PATCH.
    $afterReject = UploadSession::query()->findOrFail($session->getKey());
    expect(app(StagedUpload::class)->size($afterReject))->toBe(10);

    // The fresh, correct offset (10) is accepted and advances to 11 — the handler acts
    // on the DB value, not the stale argument.
    $result = $handler->patch(
        UploadSession::query()->findOrFail($session->getKey()),
        UploadTestHelpers::streamFor('Y'),
        10,
    );
    expect($result['offset'])->toBe(11);
});

/**
 * sha256 a stream without loading it whole into memory.
 *
 * @param resource $stream
 */
function hashStream(mixed $stream): string
{
    $ctx = hash_init('sha256');
    hash_update_stream($ctx, $stream);
    fclose($stream);

    return hash_final($ctx);
}

it('writes only the incoming tus part outside both session transactions and retries by digest', function (): void {
    DriveTestHelpers::insideOperation();
    $disk = Storage::fake('local');
    $drive = UploadTestHelpers::storage();
    $first = str_repeat('abc', 100000);
    $session = UploadTestHelpers::session($drive, totalSizeBytes: strlen($first) + 1, parentId: $drive->root_node_id);
    $uploads = UploadsOf::handle(app(DriveHandleFactory::class)->forDrive($drive)->asSystem('tus parts'));
    $proxy = Mockery::mock($disk);
    $writes = [];
    $proxy->shouldNotReceive('readStream');
    $proxy->shouldReceive('writeStream')->twice()->andReturnUsing(function ($key, $stream) use ($disk, &$writes) {
        expect(DB::transactionLevel())->toBe(0);
        $writes[$key] = fstat($stream)['size'];

        return $disk->writeStream($key, $stream);
    });
    Storage::set('local', $proxy);
    try {
        $uploads->patch($session, UploadTestHelpers::streamFor($first), 0);
        $uploads->patch($session, UploadTestHelpers::streamFor('!'), strlen($first));
        $retry = StreamWrapper::getResource(Utils::streamFor($first));
        stream_set_chunk_size($retry, 1024);
        expect($uploads->patch($session, $retry, 0)['offset'])->toBe(strlen($first) + 1)
            ->and(array_values($writes))->toBe([strlen($first), 1])
            ->and($session->parts()->orderBy('part_no')->pluck('part_sha256')->all())->toBe([hash('sha256', $first), hash('sha256', '!')]);
        expect(fn () => $uploads->patch($session, UploadTestHelpers::streamFor('abc'), 0))->toThrow(OffsetMismatchException::class);
    } finally {
        Storage::set('local', $disk);
    }
    $disk->put(app(StagedUpload::class)->keyFor($session).'.parts/orphan', 'unrecorded');
    app(StagedUpload::class)->discard($session);
    expect($disk->allFiles())->toBeEmpty();
});

it('deletes only the losing object when a competing PATCH commits during storage IO', function (): void {
    $disk = Storage::fake('local');
    $session = UploadTestHelpers::session(UploadTestHelpers::storage(), totalSizeBytes: 4);
    $handler = app(TusUploadHandler::class);
    $proxy = Mockery::mock($disk);
    $proxy->shouldReceive('writeStream')->once()->andReturnUsing(function ($key, $stream) use ($disk, $handler, $session) {
        Storage::set('local', $disk);
        $handler->patch($session, UploadTestHelpers::streamFor('wins'), 0);

        return $disk->writeStream($key, $stream);
    });
    Storage::set('local', $proxy);
    expect(fn () => $handler->patch($session, UploadTestHelpers::streamFor('lost'), 0))->toThrow(OffsetMismatchException::class);
    $key = app(StagedUpload::class)->keyFor($session).'.parts/'.$session->parts()->sole()->etag;
    expect($disk->allFiles())->toBe([$key])->and($disk->get($key))->toBe('wins');
});
