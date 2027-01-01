<?php

declare(strict_types=1);

namespace Vaulter\Events\Outbox;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** Optional overrides for an OutboxConsumer. Return null to inherit the configured value. */
#[Spi(SpiKind::Implement)]
interface OutboxConsumerTuning
{
    /** Positive number of deliveries per pass, overridden by an explicit --limit. */
    public function batchSize(): ?int;

    /** Positive delivery lease duration, renewed before each call to consume(). */
    public function leaseSeconds(): ?int;
}
