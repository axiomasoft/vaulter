<?php

declare(strict_types=1);

namespace Vaulter\Tests\Observability;

use PHPUnit\Framework\TestCase;
use Vaulter\Observability\OtlpOpenTelemetryTraceRecorder;
use Vaulter\Observability\Traceparent;
use Vaulter\Observability\TraceparentProvider;

final class TraceparentTest extends TestCase
{
    private const string TRACE_ID = '0123456789abcdef0123456789abcdef';

    private const string SPAN_ID = '89abcdef01234567';

    public function test_it_normalizes_ids_and_preserves_all_inbound_flags(): void
    {
        $prefix = '00-'.self::TRACE_ID.'-'.self::SPAN_ID.'-';
        $header = ' '.strtoupper($prefix.'a3').' ';
        $parsed = ['traceId' => self::TRACE_ID, 'spanId' => self::SPAN_ID, 'flags' => 0xA3];

        self::assertSame($parsed, Traceparent::parse($header));
        self::assertSame($parsed, OtlpOpenTelemetryTraceRecorder::parseTraceparent($header));
        self::assertSame($prefix.'01', Traceparent::format(strtoupper(self::TRACE_ID), strtoupper(self::SPAN_ID)));
        self::assertSame($prefix.'00', Traceparent::format(self::TRACE_ID, self::SPAN_ID, sampled: false));
        self::assertSame($prefix.'00', OtlpOpenTelemetryTraceRecorder::formatTraceparent(self::TRACE_ID, self::SPAN_ID, sampled: false));
    }

    public function test_it_rejects_missing_malformed_and_zero_identifiers(): void
    {
        foreach ([
            null,
            'malformed',
            '01-'.self::TRACE_ID.'-'.self::SPAN_ID.'-01',
            '00-'.self::TRACE_ID.'-'.self::SPAN_ID.'-zz',
            '00-'.str_repeat('0', 32).'-'.self::SPAN_ID.'-01',
            '00-'.self::TRACE_ID.'-'.str_repeat('0', 16).'-01',
        ] as $invalid) {
            self::assertNull(Traceparent::parse($invalid));
        }
    }

    public function test_provider_exposes_the_active_span_and_restores_the_inbound_parent(): void
    {
        $recorder = new OtlpOpenTelemetryTraceRecorder;
        self::assertInstanceOf(TraceparentProvider::class, $recorder);
        self::assertNull($recorder->currentTraceparent());

        $parent = Traceparent::format(self::TRACE_ID, self::SPAN_ID, sampled: false);
        $child = $recorder->withTraceparent($parent, static function () use ($recorder, $parent): ?string {
            $active = $recorder->span('child', $recorder->currentTraceparent(...));
            self::assertSame($parent, $recorder->currentTraceparent());

            return $active;
        });

        $parsed = Traceparent::parse($child);
        self::assertNotNull($parsed);
        self::assertSame(self::TRACE_ID, $parsed['traceId']);
        self::assertNotSame(self::SPAN_ID, $parsed['spanId']);
        self::assertNull($recorder->currentTraceparent());
    }
}
