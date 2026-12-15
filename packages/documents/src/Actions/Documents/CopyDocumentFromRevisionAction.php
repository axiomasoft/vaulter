<?php

declare(strict_types=1);

namespace Vaulter\Documents\Actions\Documents;

use Packman\Attributes\Internal;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Documents\Content\ContentDecoder;
use Vaulter\Documents\Contracts\ManagedDocumentCodec;
use Vaulter\Documents\Data\Documents\CopyDocumentFromRevisionInput;
use Vaulter\Documents\Data\Documents\CreateDocumentInput;
use Vaulter\Documents\Exceptions\DocumentRevisionNotFoundException;
use Vaulter\Documents\Exceptions\NotADocumentException;
use Vaulter\Documents\Repositories\Documents\DocumentReadRepository;
use Vaulter\Documents\Repositories\Revisions\DocumentRevisionReadRepository;
use Vaulter\Drive\Exceptions\Nodes\InvalidDestinationException;
use Vaulter\Drive\Exceptions\Nodes\NodeNotFoundException;
use Vaulter\Drive\Models\Node;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Drive\Profiles\ProfilePolicy;
use Vaulter\Drive\Support\DriveLifecycle;
use Vaulter\Drive\Support\TreeGuard;
use Vaulter\Support\Identity;

#[Internal]
final readonly class CopyDocumentFromRevisionAction
{
    public function __construct(
        private VaulterDatabase $database,
        private DriveLifecycle $lifecycle,
        private TreeGuard $tree,
        private DocumentReadRepository $documents,
        private DocumentRevisionReadRepository $revisions,
        private ContentDecoder $decoder,
        private ProfilePolicy $profiles,
        private CreateDocumentAction $create,
    ) {}

    public function execute(DriveContext $context, CopyDocumentFromRevisionInput $data): Node
    {
        if (Identity::stringify($data->storage->getKey()) !== Identity::stringify($context->driveId())) {
            throw NodeNotFoundException::forId('drive');
        }
        $sourceId = $data->source->getKey();
        if (!is_int($sourceId) && !is_string($sourceId)) {
            throw NodeNotFoundException::forId('unpersisted');
        }
        $parentId = $this->tree->destinationId(storage: $data->storage, into: $data->parent);

        return $this->database->transaction(function () use ($context, $data, $sourceId, $parentId): Node {
            $this->database->lockAggregateShared('drives', $data->storage->id);
            $this->lifecycle->assertWritable($context);

            $ids = Identity::stringify($sourceId) === Identity::stringify($parentId)
                ? [$sourceId]
                : [$sourceId, $parentId];
            $locked = $this->tree->lock($ids);

            $source = $this->tree->locked($locked, $sourceId);
            if (!$this->tree->sameStorage($source, $data->storage->id)) {
                throw NodeNotFoundException::forId($sourceId);
            }
            $this->tree->assertLive($source);
            if (!$source->kind->isDocument()) {
                throw NotADocumentException::forNode($sourceId);
            }

            $parent = $this->tree->locked($locked, $parentId);
            if (!$this->tree->sameStorage($parent, $data->storage->id)) {
                throw InvalidDestinationException::otherDrive(destination: $parent, storageId: $data->storage->id);
            }
            $this->tree->assertActiveFolder($parent);

            $document = $this->documents->lockForNode($source) ?? throw NotADocumentException::forNode($sourceId);
            $revision = $data->revision !== ''
                ? $this->revisions->forRestore($document, $data->revision)
                : null;
            if ($revision === null) {
                throw DocumentRevisionNotFoundException::forNode($sourceId, $data->revision);
            }

            $type = $this->decoder->writable($revision->type);
            $this->profiles->assertDocumentType(drive: $data->storage, type: $type->key());

            $content = match (true) {
                $data->preparedContent !== null => $this->decoder->decodePrepared($type, $data->preparedContent, $revision->schema_version),
                $type->codec() instanceof ManagedDocumentCodec => $this->decoder->carriedContent($type->key(), $revision->payload, $revision->schema_version)
                    ?? $this->decoder->decode($type, null, $revision->schema_version),
                default => $this->decoder->decode($type, $this->decoder->payloadOf($type->key(), $revision->payload), $revision->schema_version),
            };

            return $this->create->execute($context, new CreateDocumentInput(
                storage: $data->storage,
                name: $data->name ?? $source->name,
                content: $content,
                parent: $parent,
                type: $type->key(),
                schemaVersion: $revision->schema_version,
                onConflict: $data->onConflict,
            ));
        });
    }
}
