<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Vaulter\Drive\Exceptions\Uploads\StagedUploadMissingException;
use Vaulter\Drive\Tests\Uploads\UploadTestHelpers;
use Vaulter\Drive\Uploads\StagedUpload;

beforeEach(function (): void {
    Storage::fake('local');
});

it('compares a retransmit at its actual offset and length', function (string $bytes, string $chunk, int $offset, bool $matches): void {
    $session = UploadTestHelpers::session(UploadTestHelpers::storage());
    $staged = app(StagedUpload::class);
    $staged->write($session, $bytes);
    $stream = UploadTestHelpers::streamFor($chunk);

    try {
        expect($staged->rangeMatches($session, $stream, $offset))->toBe($matches)
            ->and(Storage::disk('local')->get($staged->keyFor($session)))->toBe($bytes);
    } finally {
        fclose($stream);
    }
})->with([
    'nonzero offset, exact end' => ['prefix-tail', 'tail', 7, true],
    'nonzero offset, unequal bytes' => ['prefix-tail', 'fail', 7, false],
    'range extends past end' => ['prefix-tail', 'tails', 7, false],
    'empty retransmit' => ['prefix-tail', '', 7, true],
    'discard crosses buffer boundary' => [str_repeat('p', 2_097_153).'tail', 'tail', 2_097_153, true],
]);

it('refuses a retransmit past the chunk ceiling and leaves the staged bytes', function (): void {
    config()->set('vaulter-drive.uploads.resumable.max_chunk_size', 4);
    $session = UploadTestHelpers::session(UploadTestHelpers::storage());
    $staged = app(StagedUpload::class);
    $staged->write($session, 'abcd');
    $stream = UploadTestHelpers::streamFor('abcdefgh');

    try {
        expect(fn () => $staged->rangeMatches($session, $stream, 0))
            ->toThrow(ValidationException::class, 'maximum chunk size of 4 bytes');
        expect(Storage::disk('local')->get($staged->keyFor($session)))->toBe('abcd');
    } finally {
        fclose($stream);
    }
});

it('matches a retransmit that sits exactly on the chunk ceiling', function (): void {
    config()->set('vaulter-drive.uploads.resumable.max_chunk_size', 4);
    $session = UploadTestHelpers::session(UploadTestHelpers::storage());
    $staged = app(StagedUpload::class);
    $staged->write($session, 'abcd');
    $stream = UploadTestHelpers::streamFor('abcd');

    try {
        expect($staged->rangeMatches($session, $stream, 0))->toBeTrue();
    } finally {
        fclose($stream);
    }
});

it('truncates an unacknowledged suffix before appending at the authoritative offset', function (): void {
    $session = UploadTestHelpers::session(UploadTestHelpers::storage());
    $staged = app(StagedUpload::class);
    $staged->write($session, 'prefix-stale');
    $stream = UploadTestHelpers::streamFor('new');

    try {
        expect($staged->append($session, $stream, 7))->toBe(10)
            ->and($staged->size($session))->toBe(10)
            ->and(Storage::disk('local')->get($staged->keyFor($session)))->toBe('prefix-new');
    } finally {
        fclose($stream);
    }
});

it('refuses to append when the staged object is shorter than the acknowledged offset', function (): void {
    $session = UploadTestHelpers::session(UploadTestHelpers::storage());
    $staged = app(StagedUpload::class);
    $staged->write($session, '0123456789');
    Storage::disk('local')->put($staged->keyFor($session), '0123');
    $stream = UploadTestHelpers::streamFor('ABCDE');

    try {
        expect(fn () => $staged->append($session, $stream, 10))->toThrow(StagedUploadMissingException::class);
        expect(Storage::disk('local')->get($staged->keyFor($session)))->toBe('0123');
    } finally {
        fclose($stream);
    }
});

it('accepts the exact chunk ceiling for statable and non-statable streams', function (bool $socket): void {
    config()->set('vaulter-drive.uploads.resumable.max_chunk_size', 4);
    $session = UploadTestHelpers::session(UploadTestHelpers::storage());
    $staged = app(StagedUpload::class);

    if ($socket) {
        [$stream, $writer] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        fwrite($writer, 'abcd');
        fclose($writer);
    } else {
        $stream = UploadTestHelpers::streamFor('abcd');
    }

    try {
        expect($staged->append($session, $stream, 0))->toBe(4)
            ->and(Storage::disk('local')->get($staged->keyFor($session)))->toBe('abcd');
    } finally {
        fclose($stream);
    }
})->with(['statable' => [false], 'non-statable' => [true]]);
