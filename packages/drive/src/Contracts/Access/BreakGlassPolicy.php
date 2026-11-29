<?php

declare(strict_types=1);

namespace Vaulter\Drive\Contracts\Access;

use Illuminate\Contracts\Auth\Access\Authorizable;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Vaulter\Drive\Access\ValueObjects\AccessScope;
use Vaulter\Drive\Access\ValueObjects\Decision;
use Vaulter\Drive\Data\Snapshots\NodeSnapshot;

/**
 * Host SPI for audited, TTL-bounded read-only break-glass access.
 * Implementations MUST only return decisions created via {@see Decision::allowReadOnlyBreakGlass()}.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface BreakGlassPolicy
{
    public function resolve(Authorizable $actor, AccessScope $scope, ?NodeSnapshot $node = null): ?Decision;
}
