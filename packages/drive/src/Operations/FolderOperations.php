<?php

declare(strict_types=1);

namespace Vaulter\Drive\Operations;

use Packman\Attributes\Api;
use Packman\Attributes\Internal;
use Vaulter\Drive\Access\OperationGuard;
use Vaulter\Drive\Actions\Nodes\CreateFolderAction;
use Vaulter\Drive\Contracts\FolderOperations as Contract;
use Vaulter\Drive\Data\CreateFolderOptions;
use Vaulter\Drive\Data\Nodes\CreateFolderInput;
use Vaulter\Drive\Data\Snapshots\Mapping\NodeSnapshotMapper;
use Vaulter\Drive\Data\Snapshots\NodeSnapshot;
use Vaulter\Drive\Enums\Access\Ability;
use Vaulter\Drive\Enums\NodeKind;
use Vaulter\Drive\Enums\OnNameConflict;
use Vaulter\Drive\Enums\Operations\OperationKind;
use Vaulter\Drive\Exceptions\Nodes\InvalidDestinationException;
use Vaulter\Drive\Exceptions\Nodes\NodeNameConflictException;
use Vaulter\Drive\Exceptions\Nodes\NodeNotFoundException;
use Vaulter\Drive\Idempotency\NodeReplayAuthorizer;
use Vaulter\Drive\Idempotency\NodeSnapshotCodec;
use Vaulter\Drive\Models\Node;
use Vaulter\Drive\Repositories\NodeReadRepository;
use Vaulter\Drive\Support\TreeGuard;
use Vaulter\Idempotency\IdempotentWrite;
use Vaulter\Modules\ModuleId;
use Vaulter\Operations\OperationRunner;
use Vaulter\Operations\OperationSpec;

#[Api]
final readonly class FolderOperations implements Contract
{
    #[Internal]
    public function __construct(
        private DriveContext $context,
        private NodeLocator $locator,
        private OperationGuard $guard,
        private CreateFolderAction $createAction,
        private NodeReadRepository $nodes,
        private TreeGuard $tree,
        private NodeSnapshotMapper $mapper,
        private OperationRunner $runner,
    ) {}

    public function create(string $name, NodeSnapshot|string|int|null $parent = null, ?CreateFolderOptions $options = null): NodeSnapshot
    {
        $options ??= new CreateFolderOptions;
        $parentId = $parent instanceof NodeSnapshot ? $parent->id : ($parent === null ? null : (string) $parent);
        // Idempotent by key: the receipt is the snapshot; a replay needs Create where the folder is now.
        $idempotency = new IdempotentWrite(
            codec: new NodeSnapshotCodec,
            authorizer: NodeReplayAuthorizer::forCreate($this->context, $this->locator, $this->guard, $parentId),
            fingerprint: ['parent' => $parentId ?? (string) $this->context->drive->root_node_id, 'name' => $name, 'on_conflict' => $options->onConflict->value],
        );

        $created = $this->runner->write(new OperationSpec('drive.folders.create', new ModuleId('drive')), $this->context->operation, function () use ($name, $parent, $options): NodeSnapshot {
            $parent = $this->locator->find($this->context, $parent ?? $this->context->drive->root_node_id ?? throw NodeNotFoundException::forId('root'));
            $this->guard->authorizeCreate($this->context, $parent);

            return $this->mapper->map($this->createAction->execute($this->context, new CreateFolderInput($this->context->drive, $name, $parent, $options->onConflict)), $this->context->actor->ref());
        }, $idempotency);

        // A replayed receipt is semantic and keyless: the authorized replay gets the reader key afresh.
        return $created->syncKey === null ? $this->mapper->withSyncKey($created, $this->context->actor->ref()) : $created;
    }

    /** @param list<string>|string $segments */
    public function ensurePath(array|string $segments, NodeSnapshot|string|int|null $parent = null): NodeSnapshot
    {
        $parts = is_string($segments)
            ? array_values(array_filter(explode('/', $segments), static fn (string $part): bool => $part !== ''))
            : $segments;

        $current = $this->locator->find($this->context, $parent ?? $this->context->drive->root_node_id ?? throw NodeNotFoundException::forId('root'));
        $this->guard->authorize($this->context, Ability::View, $current, OperationKind::Metadata);
        $this->tree->assertActiveFolder($current);

        foreach ($parts as $segment) {
            $currentId = $current->getKey();
            if (!is_int($currentId) && !is_string($currentId)) {
                throw NodeNotFoundException::forId('unpersisted');
            }
            $existing = $this->nodes->findSibling($this->context->drive, $currentId, $segment);
            if ($existing !== null) {
                $this->guard->authorize($this->context, Ability::View, $existing, OperationKind::Metadata);
                if ($existing->kind !== NodeKind::Folder) {
                    throw InvalidDestinationException::notAFolder($existing);
                }
                $current = $existing;

                continue;
            }

            try {
                $current = $this->runner->write(
                    new OperationSpec('drive.folders.ensure_path', new ModuleId('drive')),
                    $this->context->operation,
                    function () use ($segment, $current): Node {
                        $this->guard->authorizeCreate($this->context, $current);

                        return $this->createAction->execute($this->context, new CreateFolderInput($this->context->drive, $segment, $current, OnNameConflict::Fail));
                    },
                );
            } catch (NodeNameConflictException $conflict) {
                $raced = $this->nodes->findSibling($this->context->drive, $currentId, $segment);
                if ($raced === null) {
                    throw $conflict;
                }
                $this->guard->authorize($this->context, Ability::View, $raced, OperationKind::Metadata);
                if ($raced->kind !== NodeKind::Folder) {
                    throw InvalidDestinationException::notAFolder($raced);
                }
                $current = $raced;
            }
        }

        return $this->mapper->map($current, $this->context->actor->ref());
    }
}
