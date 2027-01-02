<?php

declare(strict_types=1);

namespace Vaulter\Observability;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Vaulter\Contracts\Observability\TraceRecorder;

/** Optional W3C trace context propagation for a {@see TraceRecorder}. */
#[Spi(SpiKind::Implement, since: '1.0')]
interface TraceparentProvider
{
    /** Returns the active span's traceparent, falling back to the inbound parent or null. */
    public function currentTraceparent(): ?string;

    /**
     * Run with a temporary inbound parent and restore the previous context on exit.
     * An active span takes precedence over the inbound parent.
     *
     * @template T
     *
     * @param  callable(): T $operation
     * @return T
     */
    public function withTraceparent(?string $traceparent, callable $operation): mixed;
}
