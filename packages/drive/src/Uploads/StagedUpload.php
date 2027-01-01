<?php

declare(strict_types=1);

namespace Vaulter\Drive\Uploads;

use Generator;
use GuzzleHttp\Psr7\LimitStream;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Validation\ValidationException;
use Packman\Attributes\Internal;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use Throwable;
use Vaulter\Drive\Configuration\DriveOptions;
use Vaulter\Drive\Data\Files\UploadFacts;
use Vaulter\Drive\Data\UploadSource;
use Vaulter\Drive\Enums\Uploads\UploadProtocol;
use Vaulter\Drive\Exceptions\Policy\FileSizeLimitExceededException;
use Vaulter\Drive\Exceptions\Uploads\StagedUploadMissingException;
use Vaulter\Drive\Models\Drive;
use Vaulter\Drive\Models\Uploads\UploadSession;
use Vaulter\Drive\Uploads\Inspection\MimeSniffer;
use Vaulter\Media\Cas\StagedTempObject;
use Vaulter\Media\Contracts\Cas\StorageDriver;
use Vaulter\Support\CheckedStream;

/**
 * The staged temp for a resumable upload. The bytes accumulate on the
 * SESSION'S disk under a tmp/ prefix keyed by the upload_id, so they live next to
 * the eventual CAS objects (same disk, reclaimable by the sweeper) and never touch
 * the canonical CAS key until BlobStore.commit promotes them.
 *
 * Each tus PATCH has its own immutable object. Completion streams the ordered
 * parts into the same local preparation and hash pass as a single-object upload.
 *
 * This is intentionally NOT the CAS ContentStore: the CAS stages to a LOCAL seekable
 * file for hashing, whereas this stages to the (possibly remote) session disk so a
 * multi-GB resumable upload survives across requests. The commit path streams this
 * back through ContentStore::stage, so the invariant (hash the local staged
 * file) still holds at the moment of commit.
 */
#[Internal]
final readonly class StagedUpload
{
    /**
     * The in-memory ceiling for the assembly buffer before it spills to a temp file
     * on disk: peak memory stays bounded by this, never the full
     * staged file, no matter how large the resumable upload grows.
     */
    private const int SPILL_BYTES = 2_097_152; // 2 MiB

    public function __construct(
        private StorageDriver $driver,
        private DriveOptions $driveConfig,
    ) {}

    public function stageSource(UploadSource $source, ?int $maximum = null, ?string $declaredMime = null, ?string $name = null): PreparedUpload
    {
        $reader = $source->openForReading();
        $path = null;
        $target = null;
        try {
            if (!is_resource($reader) && !$reader instanceof StreamInterface) {
                throw new RuntimeException('Upload source must provide a byte stream.');
            }
            $path = tempnam(sys_get_temp_dir(), 'vaulter-upload-');
            if ($path === false) {
                throw new RuntimeException('Unable to prepare upload.');
            }
            $target = fopen($path, 'wb');
            if ($target === false) {
                throw new RuntimeException('Unable to prepare upload.');
            }
            $size = 0;
            $hash = hash_init('sha256');
            while ($reader instanceof StreamInterface ? !$reader->eof() : !feof($reader)) {
                $bytes = $reader instanceof StreamInterface ? $reader->read(65536) : fread($reader, 65536);
                if ($bytes === false || ($bytes === '' && !($reader instanceof StreamInterface ? $reader->eof() : feof($reader)))) {
                    throw new RuntimeException('Upload stream made no progress.');
                }
                $length = strlen($bytes);
                if ($size > PHP_INT_MAX - $length || ($maximum !== null && $length > $maximum - $size)) {
                    throw FileSizeLimitExceededException::forLimit($maximum ?? PHP_INT_MAX);
                }
                $size += $length;
                hash_update($hash, $bytes);
                $offset = 0;
                while ($offset < $length) {
                    $written = fwrite($target, substr($bytes, $offset));
                    if ($written === false || $written === 0) {
                        throw new RuntimeException('Unable to prepare upload.');
                    }
                    $offset += $written;
                }
            }
            CheckedStream::closeWrite($target, $path);
            $target = null;
            $digest = hash_final($hash);
            $name ??= $source->name();
            $declaredMime ??= $source->declaredMimeType();
            $facts = new UploadFacts($name, strtolower(pathinfo($name, PATHINFO_EXTENSION)), $size, $digest,
                app(MimeSniffer::class)->detect($path, $declaredMime), $declaredMime, $path);

            return new PreparedUpload(new StagedTempObject($path, $digest, $size), $facts);
        } catch (Throwable $exception) {
            if (is_string($path) && is_file($path)) {
                unlink($path);
            }
            throw $exception;
        } finally {
            if (is_resource($target)) {
                fclose($target);
            }
            $source->releaseIfOwned($reader);
        }
    }

    /**
     * The tmp/ staging key for a session on its disk. Keyed by upload_id so a
     * second session never collides, and prefixed tmp/ so the sweeper / an S3
     * lifecycle rule can reclaim abandoned staging in bulk.
     */
    public function keyFor(UploadSession $session): string
    {
        return "tmp/uploads/{$session->upload_id}";
    }

    /**
     * The resolved Flysystem disk a session stages onto — the session's storage disk,
     * or the install default when the storage relation is not loaded/present.
     */
    public function diskFor(UploadSession $session): Filesystem
    {
        return $this->driver->disk($this->diskName($session));
    }

    /**
     * The disk NAME a session stages onto (null → the install default disk). The
     * S3-multipart handler uses this to address its per-part objects through the
     * StorageDriver.
     */
    public function diskName(UploadSession $session): ?string
    {
        $storage = $session->storage instanceof Drive
            ? $session->storage
            : $session->storage()->first();

        return $storage?->disk;
    }

    /**
     * The current staged length on disk — the source of truth the manager reconciles
     * received_bytes against (a crashed PATCH must not advance the offset past the
     * bytes that actually landed). 0 when nothing has been staged yet.
     */
    public function size(UploadSession $session): int
    {
        $disk = $this->diskFor($session);
        $key = $this->keyFor($session);

        if ($session->protocol !== UploadProtocol::S3Multipart) {
            $last = $session->parts()->orderByDesc('part_no')->first();
            if ($last !== null && $last->etag !== null) {
                $partKey = $key.'.parts/'.$last->etag;

                return $disk->exists($partKey) ? $last->byte_offset + $disk->size($partKey) : 0;
            }
        }

        if (!$disk->exists($key)) {
            return 0;
        }

        return $disk->size($key);
    }

    /**
     * Legacy single-object helper. New tus PATCHes use bufferChunk instead.
     *
     * @param resource $chunk
     */
    public function append(UploadSession $session, mixed $chunk, int $offset, ?int $declaredTotal = null, ?int $maxBytes = null): int
    {
        $this->assertChunkWithinLimit($chunk);

        $disk = $this->diskFor($session);
        $key = $this->keyFor($session);

        if ($offset > 0 && !$disk->exists($key)) {
            throw StagedUploadMissingException::forSession($session->upload_id, $offset);
        }

        // A spill-to-disk buffer: it holds up to SPILL_BYTES in RAM then transparently
        // spills to a temp file, so assembling a multi-GB staged file peaks at the
        // ceiling, not the file size.
        $buffer = fopen('php://temp/maxmemory:'.self::SPILL_BYTES, 'r+b');

        if ($buffer === false) {
            throw new RuntimeException('Unable to open an assembly buffer for the upload chunk.');
        }

        try {
            // Honour the authoritative offset: stream only the bytes we already hold
            // up to it (anything past it is dropped — the server, not the client, owns
            // the resume point). Streamed, never materialised as a string.
            // Existence alone is not the prefix: an unreadable or short object would
            // splice this chunk onto what remains and report a regressed length.
            if ($offset > 0) {
                $existing = $disk->readStream($key);

                if (!is_resource($existing)) {
                    throw StagedUploadMissingException::forSession($session->upload_id, $offset);
                }

                try {
                    $copied = 0;

                    while ($copied < $offset) {
                        $read = stream_copy_to_stream($existing, $buffer, $offset - $copied);

                        if ($read === false || $read === 0) {
                            break;
                        }

                        $copied += $read;
                    }

                    if ($copied !== $offset) {
                        throw StagedUploadMissingException::forSession($session->upload_id, $offset);
                    }
                } finally {
                    fclose($existing);
                }
            }

            $this->copyChunkWithinLimit($chunk, $buffer);

            $size = ftell($buffer);
            if ($declaredTotal !== null && is_int($size) && $size > $declaredTotal) {
                throw ValidationException::withMessages([
                    'received_bytes' => "Upload session {$session->upload_id} would exceed its declared {$declaredTotal} bytes.",
                ]);
            }
            if ($maxBytes !== null && $maxBytes > 0 && is_int($size) && $size > $maxBytes) {
                throw ValidationException::withMessages([
                    'received_bytes' => "The upload exceeded the maximum allowed {$maxBytes} bytes.",
                ]);
            }
            if (!fflush($buffer)) {
                throw new RuntimeException('Unable to flush staged upload buffer.');
            }
            rewind($buffer);
            $disk->writeStream($key, $buffer);
        } finally {
            fclose($buffer);
        }

        return is_int($size) ? $size : 0;
    }

    /**
     * @param  resource           $chunk
     * @param  resource|null      $buffer Omit for a digest-only retransmit.
     * @return array{int, string}
     */
    public function bufferChunk(mixed $chunk, mixed $buffer, int $offset, ?int $total = null): array
    {
        $options = $this->driveConfig->uploads;
        $maximum = $options->resumable->maxChunkSize;
        $remaining = ($options->maxFileSize > 0 ? $options->maxFileSize : PHP_INT_MAX) - $offset;
        $hash = hash_init('sha256');
        $length = 0;
        $limit = min($maximum > 0 ? $maximum : PHP_INT_MAX, $remaining, ($total ?? PHP_INT_MAX) - $offset);
        while (!feof($chunk)) {
            $bytes = fread($chunk, max(1, min(65535, $limit - $length) + 1));
            if ($bytes === false || ($bytes === '' && !feof($chunk))) {
                throw new RuntimeException('Upload stream made no progress.');
            }
            $length += strlen($bytes);
            if ($maximum > 0 && $length > $maximum) {
                $this->rejectOversizeChunk(null, $maximum);
            }
            if ($length > $remaining) {
                throw ValidationException::withMessages(['received_bytes' => "The upload exceeded the maximum allowed {$options->maxFileSize} bytes."]);
            }
            if ($total !== null && $length > $total - $offset) {
                throw ValidationException::withMessages(['received_bytes' => "Upload would exceed its declared {$total} bytes."]);
            }
            hash_update($hash, $bytes);
            if ($buffer !== null && fwrite($buffer, $bytes) !== strlen($bytes)) {
                throw new RuntimeException('Unable to buffer upload chunk.');
            }
        }
        if ($buffer !== null && !rewind($buffer)) {
            throw new RuntimeException('Unable to rewind upload chunk.');
        }

        return [$length, hash_final($hash)];
    }

    /** Legacy single-object retransmit, including non-seekable short reads.
     * @param resource $chunk
     */
    public function rangeMatches(UploadSession $session, mixed $chunk, int $offset): bool
    {
        [$length, $digest] = $this->bufferChunk($chunk, null, $offset);
        if ($length === 0) {
            return true;
        }
        if ($session->received_bytes > 0 && $length > $session->received_bytes - $offset) {
            return false;
        }
        $existing = $this->readStream($session);
        if ($existing === null) {
            return false;
        }
        try {
            $hash = hash_init('sha256');

            return hash_update_stream(hash_init('sha256'), $existing, $offset) === $offset
                && hash_update_stream($hash, $existing, $length) === $length
                && hash_final($hash) === $digest;
        } finally {
            fclose($existing);
        }
    }

    public function legacyDigest(UploadSession $session): string
    {
        $stream = $this->readStream($session);
        if ($stream === null) {
            throw StagedUploadMissingException::forSession($session->upload_id, $session->received_bytes);
        }
        try {
            $hash = hash_init('sha256');
            if (hash_update_stream($hash, $stream, $session->received_bytes) !== $session->received_bytes) {
                throw StagedUploadMissingException::forSession($session->upload_id, $session->received_bytes);
            }

            return hash_final($hash);
        } finally {
            fclose($stream);
        }
    }

    public function tusStream(UploadSession $session, CompletionDeadline $deadline): ?StreamInterface
    {
        if ($session->protocol === UploadProtocol::S3Multipart || !$session->parts()->exists()) {
            return null;
        }

        return Utils::streamFor($this->verifiedChunks($session, $deadline));
    }

    /** @return Generator<int, string> */
    private function verifiedChunks(UploadSession $session, CompletionDeadline $deadline): Generator
    {
        $disk = $this->diskFor($session);
        $offset = 0;
        $ordinal = 1;
        foreach ($session->parts()->orderBy('part_no')->cursor() as $part) {
            $deadline->assertOpen($session->upload_id);
            if ($part->part_no !== $ordinal++ || $part->byte_offset !== $offset
                || ($part->etag === null && $offset !== 0)) {
                throw StagedUploadMissingException::forSession($session->upload_id, $offset);
            }
            $key = $this->keyFor($session).($part->etag === null ? '' : '.parts/'.$part->etag);
            $stream = $disk->readStream($key);
            if ($stream === null) {
                throw StagedUploadMissingException::forSession($session->upload_id, $offset);
            }
            try {
                $reader = $deadline->bound(stream: $stream, uploadId: $session->upload_id);
                if ($part->etag === null) {
                    $reader = new LimitStream($reader, $part->size_bytes);
                }
                $hash = hash_init('sha256');
                $length = 0;
                while (!$reader->eof()) {
                    $bytes = $reader->read(65536);
                    $length += strlen($bytes);
                    if (($bytes === '' && !feof($stream)) || $length > $part->size_bytes) {
                        throw StagedUploadMissingException::forSession($session->upload_id, $offset);
                    }
                    hash_update($hash, $bytes);
                    if ($bytes !== '') {
                        yield $bytes;
                    }
                }
                if ($length !== $part->size_bytes || hash_final($hash) !== $part->part_sha256) {
                    throw StagedUploadMissingException::forSession($session->upload_id, $offset);
                }
                $offset += $length;
            } finally {
                fclose($stream);
            }
        }
    }

    /**
     * Reject a PATCH chunk larger than the per-chunk hard ceiling BEFORE any bytes are
     * staged: an unbounded single PATCH is a memory/IO DoS
     * vector. This is `uploads.max_chunk_bytes` — the hard cap — NOT `chunk_size`, which
     * is only the advertised HINT. 0 disables the cap; the shipped default does NOT (it
     * is 64 MiB —review).
     *
     * This is the CHEAP pre-check and it only sees a stat-able stream (a seekable temp).
     * The real request body is `php://input`, whose fstat size is 0 — for that one the
     * barrier is {@see copyChunkWithinLimit()}, on the copy itself. Both are needed: the
     * caller may hand us either.
     *
     * @param resource $chunk
     */
    private function assertChunkWithinLimit(mixed $chunk): void
    {
        $max = $this->driveConfig->uploads->resumable->maxChunkSize;

        if ($max <= 0) {
            return;
        }

        $stat = is_resource($chunk) ? fstat($chunk) : false;
        $size = is_array($stat) ? $stat['size'] : 0;

        if ($size > $max) {
            $this->rejectOversizeChunk($size, $max);
        }
    }

    /**
     * Copy the chunk into the assembly buffer, refusing to read past the per-chunk ceiling
     * (review). A body whose length we cannot know up front (`php://input`
     * under chunked transfer-encoding, or any non-stat-able stream) would otherwise slip
     * past {@see assertChunkWithinLimit()} entirely — the check that the docblock there
     * promises happens "BEFORE any bytes are staged" — and stream in unbounded. We read at
     * most $max+1 bytes: one byte past the ceiling is already proof it was crossed, and the
     * refusal still happens before `writeStream()`, so nothing is staged.
     *
     * @param resource $chunk
     * @param resource $buffer
     */
    private function copyChunkWithinLimit(mixed $chunk, mixed $buffer): void
    {
        $max = $this->driveConfig->uploads->resumable->maxChunkSize;

        if ($max <= 0) {
            stream_copy_to_stream($chunk, $buffer);

            return;
        }

        $copied = stream_copy_to_stream($chunk, $buffer, $max + 1);

        if ($copied !== false && $copied > $max) {
            // We stopped reading at the ceiling, so the true body length is unknown — say
            // only what we KNOW, never a size we did not measure.
            $this->rejectOversizeChunk(null, $max);
        }
    }

    private function rejectOversizeChunk(?int $size, int $max): never
    {
        $measured = $size === null ? 'The upload chunk' : "The upload chunk of {$size} bytes";

        throw ValidationException::withMessages([
            'chunk' => "{$measured} exceeds the maximum chunk size of {$max} bytes.",
        ]);
    }

    /**
     * Overwrite the staged temp with $bytes in one shot (S3-multipart assemble):
     * the multipart parts have been stitched into the assembled object, which is
     * written here so the commit path can stream it through ContentStore::stage and
     * re-hash it server-side.
     */
    public function write(UploadSession $session, string $bytes): int
    {
        $disk = $this->diskFor($session);
        $disk->put($this->keyFor($session), $bytes);

        return strlen($bytes);
    }

    /**
     * Stream an assembled upload into the staged object without materialising the
     * complete payload in PHP memory.
     *
     * @param resource $stream
     */
    public function writeStream(UploadSession $session, mixed $stream): int
    {
        if (!is_resource($stream)) {
            throw new RuntimeException('Unable to stage upload from a non-resource stream.');
        }

        if (!$this->driver->put($this->keyFor($session), $stream, $this->diskName($session))) {
            throw new RuntimeException("Unable to write staged upload [{$session->upload_id}].");
        }

        return $this->size($session);
    }

    /**
     * A read stream over the staged temp, or null when nothing is staged. The commit
     * path feeds this to BlobStore.commit (which stages it locally and re-hashes —
     * ).
     *
     * @return resource|null
     */
    public function readStream(UploadSession $session): mixed
    {
        $disk = $this->diskFor($session);
        $key = $this->keyFor($session);

        if (!$disk->exists($key)) {
            return null;
        }

        $stream = $disk->readStream($key);

        return is_resource($stream) ? $stream : null;
    }

    /**
     * Remove the staged temp — called on commit AND on abort/expire so an
     * abandoned upload never leaves bytes behind. Idempotent.
     */
    public function discard(UploadSession $session): void
    {
        $disk = $this->diskFor($session);
        $key = $this->keyFor($session);

        if ($disk->exists($key)) {
            $disk->delete($key);
        }
        if ($session->protocol !== UploadProtocol::S3Multipart && !$disk->deleteDirectory($key.'.parts')) {
            throw new RuntimeException('Upload part deletion failed.');
        }
    }
}
