<?php

declare(strict_types=1);

namespace Vaulter\Observability;

use Packman\Attributes\Api;

/**
 * W3C traceparent version 00.
 *
 * @phpstan-type ParsedTraceparent array{traceId: string, spanId: string, flags: int}
 */
#[Api(since: '1.0')]
final class Traceparent
{
    private function __construct() {}

    /**
     * Normalize whitespace and case, returning null for invalid or unsupported headers.
     *
     * @return array{traceId: string, spanId: string, flags: int}|null
     */
    public static function parse(?string $traceparent): ?array
    {
        if ($traceparent === null) {
            return null;
        }

        $normalized = strtolower(trim($traceparent));
        if (preg_match('/^00-([0-9a-f]{32})-([0-9a-f]{16})-([0-9a-f]{2})$/', $normalized, $matches) !== 1) {
            return null;
        }

        $traceId = $matches[1];
        $spanId = $matches[2];
        $flags = hexdec($matches[3]);

        if ($traceId === str_repeat('0', 32) || $spanId === str_repeat('0', 16)) {
            return null;
        }

        return ['traceId' => $traceId, 'spanId' => $spanId, 'flags' => (int) $flags];
    }

    /** Format a 32-digit hexadecimal trace ID and a 16-digit hexadecimal span ID without validating them. */
    public static function format(string $traceId, string $spanId, bool $sampled = true): string
    {
        return '00-'.strtolower($traceId).'-'.strtolower($spanId).'-'.($sampled ? '01' : '00');
    }
}
