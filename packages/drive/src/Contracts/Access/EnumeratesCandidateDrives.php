<?php

declare(strict_types=1);

namespace Vaulter\Drive\Contracts\Access;

use Illuminate\Contracts\Auth\Access\Authorizable;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** Optional permission driver capability. Candidates still require exact access checks. */
#[Spi(SpiKind::Implement)]
interface EnumeratesCandidateDrives
{
    /**
     * Include every drive reachable through this driver, including overrides and
     * grants to expanded subjects. Vaulter applies profile and tenant boundaries.
     *
     * @return list<int|string>
     */
    public function candidateDriveIds(Authorizable $actor): array;
}
