<?php

declare(strict_types=1);

namespace App\Office;

use Illuminate\Contracts\Auth\Access\Authorizable;
use Throwable;
use Vaulter\Drive\Contracts\DriveHandle;
use Vaulter\Drive\Data\FileStream;

/** Stage the complete plaintext before sending any headers or bytes to this viewer. */
final class OfficeFileDelivery
{
    public static function open(
        DriveHandle $drive,
        Authorizable $viewer,
        string $node,
        string $revision,
        string $expectedDigest,
        int $limit = 67_108_864,
    ): ?FileStream {
        $source = $copy = null;
        try {
            $files = $drive->actingAs($viewer)->files();
            $source = $files->read($node, $revision);
            $meta = $source->revision;
            if ($meta->id !== $revision || $meta->fileNodeId !== $node || $source->size > $limit
                || $meta->sizeBytes !== $source->size || !hash_equals($expectedDigest, $meta->sha256)
                || !hash_equals($expectedDigest, $source->sha256)) {
                return null;
            }

            $copy = self::stage($source->stream, $source->size, $expectedDigest, $limit);
            if ($copy === null) {
                return null;
            }

            // The grant may have changed during the copy. Re-open the selected revision as this viewer.
            $authorized = $files->read($node, $revision);
            fclose($authorized->stream);
            $verified = new FileStream($copy, $authorized->filename, $authorized->mimeType, $source->size, $expectedDigest, $meta);
            $copy = null;

            return $verified;
        } catch (Throwable $failure) {
            // Keep storage details out of the viewer's response.
            return null;
        } finally {
            if (is_resource($source?->stream)) {
                fclose($source->stream);
            }
            if (is_resource($copy)) {
                fclose($copy);
            }
        }
    }

    /**
     * @param  resource      $input Caller owns the original stream.
     * @return resource|null Verified, rewound copy for the response.
     */
    public static function stage(mixed $input, int $size, string $expectedDigest, int $limit = 67_108_864): mixed
    {
        if (!is_resource($input) || $size < 0 || $size > $limit || $size === PHP_INT_MAX) {
            return null;
        }
        $copy = tmpfile();
        try {
            if ($copy === false || stream_copy_to_stream($input, $copy, $size + 1) !== $size
                || fread($input, 1) !== '' || !feof($input) || !rewind($copy)) {
                return null;
            }
            $hash = hash_init('sha256');
            if (hash_update_stream($hash, $copy) !== $size
                || !hash_equals($expectedDigest, hash_final($hash)) || !rewind($copy)) {
                return null;
            }
            $verified = $copy;
            $copy = null;

            return $verified;
        } finally {
            if (is_resource($copy)) {
                fclose($copy);
            }
        }
    }
}
