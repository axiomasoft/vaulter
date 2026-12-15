<?php

declare(strict_types=1);

namespace Vaulter\AzGuard\Contracts;

use Illuminate\Contracts\Auth\Access\Authorizable;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Vaulter\AzGuard\EnumeratingAzGuardPermissionDriver;
use Vaulter\Drive\Access\ValueObjects\Subject;

/**
 * Host SPI supplying additional role/group/team subjects for an actor when using
 * {@see EnumeratingAzGuardPermissionDriver}.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface SubjectEnumerator
{
    /** @return list<Subject> */
    public function subjectsFor(Authorizable $actor): array;
}
