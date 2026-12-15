<?php

declare(strict_types=1);

namespace Vaulter\Drive\Support;

use Override;
use Packman\Attributes\Internal;
use Vaulter\Drive\Contracts\Deletion\DriveContext;
use Vaulter\Drive\Contracts\Deletion\NodeDeletionGuard;

#[Internal]
final readonly class NullNodeDeletionGuard implements NodeDeletionGuard
{
    #[Override]
    public function assertCanDelete(DriveContext $context): void {}
}
