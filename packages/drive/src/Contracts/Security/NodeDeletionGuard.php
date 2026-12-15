<?php

declare(strict_types=1);

namespace Vaulter\Drive\Contracts\Security;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Vaulter\Drive\Data\Security\NodeDeletionCheck;
use Vaulter\Drive\Exceptions\Security\NodeDeletionBlockedException;

/**
 * A host installing a hold must acquire the same drive aggregate lock first
 * (VaulterDatabase::lockAggregate), then lock nodes, files and file revisions,
 * each in ascending primary-key order, before writing the hold.
 * For whole-drive checks, query all active holds scoped to the tenant and drive,
 * including holds on descendants. A drive hold's target must be the drive itself.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface NodeDeletionGuard
{
    /** @throws NodeDeletionBlockedException */
    public function assertDeletable(NodeDeletionCheck $check): void;
}
