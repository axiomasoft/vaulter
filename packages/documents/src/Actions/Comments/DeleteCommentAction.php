<?php

declare(strict_types=1);

namespace Vaulter\Documents\Actions\Comments;

use Packman\Attributes\Internal;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Documents\Data\Comments\DeleteCommentInput;
use Vaulter\Documents\Data\Snapshots\CommentSnapshot;
use Vaulter\Documents\Data\Snapshots\Mapping\DocumentSnapshotMapper;
use Vaulter\Documents\Events\Comments\CommentDeleted;
use Vaulter\Documents\Exceptions\CommentNotFoundException;
use Vaulter\Documents\Idempotency\CommentDeleteReceipt;
use Vaulter\Documents\Idempotency\CommentReplayAuthorizer;
use Vaulter\Documents\Models\Comments\NodeComment;
use Vaulter\Documents\Repositories\Comments\NodeCommentStoreRepository;
use Vaulter\Drive\Access\OperationGuard;
use Vaulter\Drive\Enums\Access\Ability;
use Vaulter\Drive\Exceptions\Nodes\NodeNotFoundException;
use Vaulter\Drive\Models\Node;
use Vaulter\Drive\Operations\AggregateVersion;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Drive\Support\DriveLifecycle;
use Vaulter\Drive\Support\TreeGuard;
use Vaulter\Events\EventRecorder;
use Vaulter\Support\Identity;

/**
 * Delete a subtree or retain a placeholder for other authors’ replies, under T
 * (shared) → N → the comment row with the drive writable and the node live
 * ({@see AddCommentAction}): deleting a comment is a mutation, whoever wrote it.
 * {@see CommentDeleted} is delivered after the outermost commit; the in-memory model
 * still carries its id/node_id for the broadcast payload.
 */
#[Internal]
final readonly class DeleteCommentAction
{
    public function __construct(
        private NodeCommentStoreRepository $comments,
        private VaulterDatabase $database,
        private OperationGuard $guard,
        private TreeGuard $tree,
        private DriveLifecycle $lifecycle,
        private EventRecorder $recorder,
        private AggregateVersion $versions,
        private DocumentSnapshotMapper $documentSnapshots,
    ) {}

    public function execute(DriveContext $context, DeleteCommentInput $data): CommentDeleteReceipt|CommentSnapshot
    {
        return $this->database->transaction(function () use ($context, $data): CommentDeleteReceipt|CommentSnapshot {
            $driveId = $context->driveId();
            $nodeId = $data->comment->node_id;
            $this->database->lockAggregateShared('drives', $driveId);
            $this->lifecycle->assertWritable($context);
            $current = $this->tree->locked($this->tree->lock([$nodeId]), $nodeId);
            if (!$this->tree->sameStorage($current, $driveId)) {
                throw NodeNotFoundException::forId($nodeId);
            }
            $this->tree->assertLive($current);
            $row = $this->comments->lock($data->comment) ?? throw CommentNotFoundException::forNode($nodeId, $data->comment->getKey());
            $this->versions->assertExpected($row, 'version', $data->expectedVersion, NodeComment::AGGREGATE);

            $foreign = false;
            $hasReplies = false;
            foreach ($this->comments->lockDescendants($row) as $child) {
                $hasReplies = true;
                $foreign = $foreign || !CommentReplayAuthorizer::isAuthor($context, $child->author_type, $child->author_id);
            }

            if ($foreign && !$this->guard->abilities($context, $current)->flags[Ability::Manage->value]) {
                $this->comments->tombstone($row);
                $this->versions->bump($row, 'version', NodeComment::AGGREGATE);
                $this->recordDeletion($row, $current, $context);

                return $this->documentSnapshots->comment($row);
            }

            $receipt = new CommentDeleteReceipt(
                id: Identity::stringify($row->id),
                nodeId: Identity::stringify($nodeId),
                driveId: Identity::stringify($driveId),
                byAuthor: !$foreign && CommentReplayAuthorizer::isAuthor($context, $row->author_type, $row->author_id),
            );
            if ($hasReplies) {
                foreach ($this->comments->descendantsForDeletion($row) as $child) {
                    $this->comments->delete($child);
                    $this->recordDeletion($child, $current, $context);
                }
            }
            $this->comments->delete($row);
            $this->recordDeletion($row, $current, $context);

            return $receipt;
        });
    }

    private function recordDeletion(NodeComment $comment, Node $node, DriveContext $context): void
    {
        $comment->setRelation('node', $node);
        $this->recorder->record(new CommentDeleted(comment: $comment, actor: $context->actor->ref(), correlationId: $context->correlationId, documents: $this->documentSnapshots));
    }
}
