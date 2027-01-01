<?php

declare(strict_types=1);

namespace Vaulter\Drive\Data\Security;

use Illuminate\Support\Collection;
use LogicException;
use Packman\Attributes\Api;
use Packman\Attributes\Internal;
use Vaulter\Drive\Exceptions\Nodes\NodeNotFoundException;
use Vaulter\Drive\Models\Node;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Drive\Repositories\EscapedKeySet;
use Vaulter\Drive\Repositories\NodeReadRepository;
use Vaulter\Drive\Support\TreeGuard;
use Vaulter\Support\Identity;
use Vaulter\ValueObjects\Access\ActorRef;

#[Api(since: '1.0')]
final readonly class NodeDeletionCheck
{
    /**
     * @param 'trash_node'|'purge_node'|'delete_drive'|'purge_drive_finish'|'delete_file_revision' $operation
     * @param list<string>                                                                         $ancestorNodeIds     From the parent of the target to the root.
     * @param list<string>                                                                         $affectedNodeIds
     * @param list<string>                                                                         $affectedFileIds
     * @param list<string>                                                                         $affectedRevisionIds
     */
    public function __construct(
        public string $operation,
        public ?string $tenantId,
        public string $driveId,
        public ?string $nodeId,
        public array $ancestorNodeIds,
        public ?string $fileId,
        public ?string $revisionId,
        public string $actorRef,
        public array $affectedNodeIds = [],
        public array $affectedFileIds = [],
        public array $affectedRevisionIds = [],
    ) {}

    /**
     * The drive aggregate lock stabilizes the tree during discovery. Lock the union
     * once in ID order, then derive ancestry only from the locked parent pointers.
     *
     * @param  list<int|string>                              $affected
     * @return array{Collection<string, Node>, list<string>}
     */
    #[Internal]
    public static function lockNodes(TreeGuard $tree, NodeReadRepository $nodes, Node $node, array $affected): array
    {
        $fresh = $node->newQuery()->whereKey($node->id)->first() ?? throw NodeNotFoundException::forId($node->id);
        $ancestors = $nodes->ancestors($fresh);
        $locked = $tree->lock([...$affected, ...array_values($ancestors->modelKeys())]);
        $current = $tree->locked($locked, $node->id);
        $path = [];
        while ($current->parent_id !== null) {
            $parent = $tree->locked($locked, $current->parent_id);
            if (isset($path[$parent->id]) || !$tree->sameStorage($parent, $fresh->drive_id)) {
                throw new LogicException('Invalid ancestry in the locked deletion scope.');
            }
            $path[$parent->id] = (string) $parent->id;
            $current = $parent;
        }

        return [$locked->only(array_map(strval(...), $affected)), array_values($path)];
    }

    /**
     * @param 'trash_node'|'purge_node' $operation
     * @param Collection<string, Node>  $locked
     * @param list<string>              $ancestors
     */
    #[Internal]
    public static function forSubtree(string $operation, DriveContext $context, Node $node, Collection $locked, array $ancestors): self
    {
        $nodeIds = array_values($locked->map(static fn (Node $member): string => (string) $member->id)->all());
        $files = EscapedKeySet::whereIn($node->file()->getModel()->newQuery(), 'node_id', $nodeIds)
            ->orderBy('id')->lockForUpdate()->get(['id', 'node_id']);
        $fileIds = array_values(array_map(Identity::stringify(...), $files->modelKeys()));
        $file = $files->firstWhere('node_id', $node->id);
        $first = $files->first();
        $revisionIds = $first === null ? [] : array_values(EscapedKeySet::whereIn($first->versions()->getModel()->newQuery(), 'file_id', $fileIds)
            ->orderBy('id')->lockForUpdate()->pluck('id')->map(Identity::stringify(...))->all());

        return new self(
            operation: $operation,
            tenantId: $node->tenant_id === null ? null : (string) $node->tenant_id,
            driveId: (string) $context->driveId(),
            nodeId: (string) $node->id,
            ancestorNodeIds: $ancestors,
            fileId: $file === null ? null : (string) $file->id,
            revisionId: null,
            actorRef: self::actorReference($context->actor->ref()),
            affectedNodeIds: $nodeIds,
            affectedFileIds: $fileIds,
            affectedRevisionIds: $revisionIds,
        );
    }

    #[Internal]
    public static function actorReference(ActorRef $actor): string
    {
        return $actor->type.':'.($actor->id ?? $actor->reason);
    }
}
