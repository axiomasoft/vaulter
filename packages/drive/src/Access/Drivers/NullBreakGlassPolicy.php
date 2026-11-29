<?php

declare(strict_types=1);

namespace Vaulter\Drive\Access\Drivers;

use Illuminate\Contracts\Auth\Access\Authorizable;
use Override;
use Packman\Attributes\Internal;
use Vaulter\Drive\Access\ValueObjects\AccessScope;
use Vaulter\Drive\Access\ValueObjects\Decision;
use Vaulter\Drive\Contracts\Access\BreakGlassPolicy;
use Vaulter\Drive\Data\Snapshots\NodeSnapshot;

#[Internal]
final readonly class NullBreakGlassPolicy implements BreakGlassPolicy
{
    #[Override]
    public function resolve(Authorizable $actor, AccessScope $scope, ?NodeSnapshot $node = null): ?Decision
    {
        return null;
    }
}
