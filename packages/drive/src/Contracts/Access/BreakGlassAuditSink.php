<?php

declare(strict_types=1);

namespace Vaulter\Drive\Contracts\Access;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Vaulter\Drive\Events\Access\BreakGlassAccessed;

/**
 * Optional host audit sink notified whenever read-only break-glass access is evaluated and active.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface BreakGlassAuditSink
{
    public function record(BreakGlassAccessed $event): void;
}
