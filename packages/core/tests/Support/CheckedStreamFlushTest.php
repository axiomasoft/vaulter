<?php

declare(strict_types=1);

use Vaulter\Exceptions\Io\StreamFlushException;
use Vaulter\Support\CheckedStream;

final class FailingFlushStreamWrapper
{
    public mixed $context = null;

    public static bool $failFlush = true;

    public static int $closeCount = 0;

    public static function register(): void
    {
        if (in_array('vaulterfail', stream_get_wrappers(), true)) {
            stream_wrapper_unregister('vaulterfail');
        }
        stream_wrapper_register('vaulterfail', self::class);
    }

    public static function unregister(): void
    {
        if (in_array('vaulterfail', stream_get_wrappers(), true)) {
            stream_wrapper_unregister('vaulterfail');
        }
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        return true;
    }

    public function stream_write(string $data): int
    {
        return strlen($data);
    }

    public function stream_flush(): bool
    {
        return !self::$failFlush;
    }

    public function stream_close(): void
    {
        self::$closeCount++;
    }
}

afterEach(function (): void {
    FailingFlushStreamWrapper::unregister();
});

it('throws StreamFlushException and still closes the stream when flush fails', function (): void {
    FailingFlushStreamWrapper::register();
    FailingFlushStreamWrapper::$failFlush = true;
    FailingFlushStreamWrapper::$closeCount = 0;

    $handle = fopen('vaulterfail://target', 'wb');
    expect($handle)->not->toBeFalse();
    fwrite($handle, 'payload');

    expect(fn () => CheckedStream::closeWrite($handle, 'vaulterfail://target'))
        ->toThrow(StreamFlushException::class)
        ->and(FailingFlushStreamWrapper::$closeCount)->toBe(1);
});

it('writes files safely and throws StreamFlushException on write or copy failure', function (): void {
    $dir = sys_get_temp_dir().'/vaulter-checked-io-'.bin2hex(random_bytes(4));
    mkdir($dir, 0777, true);
    $file = $dir.'/out.txt';

    try {
        expect(CheckedStream::writeFile($file, 'hello'))->toBe(5)
            ->and(file_get_contents($file))->toBe('hello');

        $missingTarget = $dir.'/missing/subdir/file.txt';
        expect(fn () => @CheckedStream::writeFile($missingTarget, 'x'))
            ->toThrow(StreamFlushException::class)
            ->and(fn () => @CheckedStream::copyFile($dir.'/nonexistent.txt', $file))
            ->toThrow(StreamFlushException::class);
    } finally {
        @unlink($file);
        @rmdir($dir);
    }
});
