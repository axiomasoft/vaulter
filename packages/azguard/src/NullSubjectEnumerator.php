<?php

declare(strict_types=1);

namespace Vaulter\AzGuard;

use Illuminate\Contracts\Auth\Access\Authorizable;
use Override;
use Packman\Attributes\Internal;
use Vaulter\AzGuard\Contracts\SubjectEnumerator;
use Vaulter\Drive\Access\ValueObjects\Subject;

#[Internal]
final readonly class NullSubjectEnumerator implements SubjectEnumerator
{
    /** @return list<Subject> */
    #[Override]
    public function subjectsFor(Authorizable $actor): array
    {
        return [];
    }
}
