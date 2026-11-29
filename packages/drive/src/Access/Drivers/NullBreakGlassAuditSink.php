<?php

declare(strict_types=1);

namespace Vaulter\Drive\Access\Drivers;

use Override;
use Packman\Attributes\Internal;
use Vaulter\Drive\Contracts\Access\BreakGlassAuditSink;
use Vaulter\Drive\Events\Access\BreakGlassAccessed;

#[Internal]
final readonly class NullBreakGlassAuditSink implements BreakGlassAuditSink
{
    #[Override]
    public function record(BreakGlassAccessed $event): void {}
}
