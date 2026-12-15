<?php

declare(strict_types=1);

namespace Vaulter\AzGuard;

use Illuminate\Contracts\Auth\Access\Authorizable;
use Override;
use Packman\Attributes\Api;
use Packman\Attributes\Internal;
use Vaulter\AzGuard\Contracts\SubjectEnumerator;
use Vaulter\Drive\Access\ValueObjects\AccessScope;
use Vaulter\Drive\Access\ValueObjects\Decision;
use Vaulter\Drive\Access\ValueObjects\Subject;
use Vaulter\Drive\Contracts\Access\EnumeratesRoleSubjects;
use Vaulter\Drive\Contracts\Access\PermissionDriver;
use Vaulter\Drive\Enums\Access\Effect;

/**
 * Role-enumerating AzGuard permission driver backed by {@see AzGuardPermissionDriver}
 * and an optional {@see SubjectEnumerator} SPI for role/group/team subject expansion.
 */
#[Api(since: '1.0')]
final class EnumeratingAzGuardPermissionDriver implements EnumeratesRoleSubjects, PermissionDriver
{
    #[Internal]
    public function __construct(
        private readonly AzGuardPermissionDriver $inner,
        private readonly ?SubjectEnumerator $enumerator = null,
    ) {}

    #[Override]
    public function resolve(Subject $subject, Authorizable $actor, AccessScope $scope): ?Decision
    {
        return $this->inner->resolve($subject, $actor, $scope);
    }

    #[Override]
    public function override(Authorizable $actor, AccessScope $scope): ?Effect
    {
        return $this->inner->override($actor, $scope);
    }

    /** @return list<Subject> */
    #[Override]
    public function subjectsFor(Authorizable $actor): array
    {
        $subjects = $this->inner->subjectsFor($actor);
        if ($this->enumerator === null) {
            return $subjects;
        }

        $seen = [];
        foreach ($subjects as $subject) {
            $seen[$subject->signature()] = true;
        }

        foreach ($this->enumerator->subjectsFor($actor) as $extra) {
            $signature = $extra->signature();
            if (!isset($seen[$signature])) {
                $seen[$signature] = true;
                $subjects[] = $extra;
            }
        }

        return $subjects;
    }

    #[Override]
    public function canCreateIn(Authorizable $actor, AccessScope $scope): bool
    {
        return $this->inner->canCreateIn($actor, $scope);
    }
}
