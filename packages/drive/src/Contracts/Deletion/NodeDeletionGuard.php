<?php

declare(strict_types=1);

namespace Vaulter\Drive\Contracts\Deletion;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Vaulter\Drive\Exceptions\Nodes\NodeDeletionBlockedException;

/**
 * Host SPI consulted before any drive, node, or file revision deletion proceeds.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface NodeDeletionGuard
{
    /**
     * Assert that deletion is permitted for the given context or throw NodeDeletionBlockedException (HTTP 423).
     *
     * @throws NodeDeletionBlockedException
     */
    public function assertCanDelete(DriveContext $context): void;
}
