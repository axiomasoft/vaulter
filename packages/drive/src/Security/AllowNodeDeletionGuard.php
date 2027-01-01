<?php

declare(strict_types=1);

namespace Vaulter\Drive\Security;

use Packman\Attributes\Internal;
use Vaulter\Custody\NodeDeletionGuard as CustodyNodeDeletionGuard;
use Vaulter\Drive\Configuration\DriveOptions;
use Vaulter\Drive\Contracts\Security\NodeDeletionGuard;
use Vaulter\Drive\Data\Security\NodeDeletionCheck;
use Vaulter\Drive\Models\Node;
use Vaulter\Drive\Repositories\EscapedKeySet;

/**
 * Default Drive deletion guard.
 *
 * Enforces statutory custody retention and litigation holds stored in node `properties['custody']`
 * across every affected node (including descendants in a purged subtree, ancestors, and whole-drive
 * deletes), while allowing deletion of nodes without active custody holds.
 */
#[Internal]
final class AllowNodeDeletionGuard implements NodeDeletionGuard
{
    public function __construct(
        private readonly DriveOptions $config,
        private readonly CustodyNodeDeletionGuard $custodyGuard = new CustodyNodeDeletionGuard,
    ) {}

    public function assertDeletable(NodeDeletionCheck $check): void
    {
        $nodeClass = $this->config->model('node');
        $operation = $check->operation === 'purge_node' || $check->operation === 'purge_drive_finish'
            ? CustodyNodeDeletionGuard::OPERATION_PURGE
            : CustodyNodeDeletionGuard::OPERATION_DELETE;

        if ($check->nodeId === null) {
            /** @var iterable<int, Node> $nodes */
            $nodes = $nodeClass::query()
                ->where('drive_id', $check->driveId)
                ->whereNotNull('properties')
                ->get(['id', 'properties']);
        } else {
            $ids = array_values(array_unique([
                $check->nodeId,
                ...$check->affectedNodeIds,
                ...$check->ancestorNodeIds,
            ]));

            /** @var iterable<int, Node> $nodes */
            $nodes = EscapedKeySet::whereKey($nodeClass::query(), $ids)
                ->whereNotNull('properties')
                ->get(['id', 'properties']);
        }

        foreach ($nodes as $node) {
            $custodyState = CustodyNodeDeletionGuard::extractFromProperties($node->properties);
            if ($custodyState !== []) {
                $this->custodyGuard->assertDeletable($custodyState, operation: $operation);
            }
        }
    }
}
