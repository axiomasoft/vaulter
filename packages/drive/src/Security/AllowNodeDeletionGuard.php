<?php

declare(strict_types=1);

namespace Vaulter\Drive\Security;

use Packman\Attributes\Internal;
use Vaulter\Drive\Contracts\Security\NodeDeletionGuard;
use Vaulter\Drive\Data\Security\NodeDeletionCheck;

#[Internal]
final class AllowNodeDeletionGuard implements NodeDeletionGuard
{
    public function assertDeletable(NodeDeletionCheck $check): void {}
}
