<?php

declare(strict_types=1);

namespace Vaulter\Documents\Repositories\Comments;

use Generator;
use Illuminate\Support\Carbon;
use Packman\Attributes\Internal;
use RuntimeException;
use Vaulter\Documents\Configuration\DocumentsOptions;
use Vaulter\Documents\Models\Comments\NodeComment;

/**
 * A tombstone stays visible to thread readers. Physical deletion removes an entire authorized subtree.
 *
 * @phpstan-type CommentRow \stdClass&object{id: int|string, author_type: string, author_id: int|string}
 */
#[Internal]
final class NodeCommentStoreRepository
{
    private const int PAGE_SIZE = 500;

    public function __construct(
        private readonly DocumentsOptions $documentsConfig,
    ) {}

    /**
     * @param array<string, mixed> $attributes
     */
    public function create(array $attributes): NodeComment
    {
        // forceFill: $attributes is a server-built literal array
        // from AddCommentAction, never raw request input.
        $model = $this->documentsConfig->model('node_comment');
        $comment = new $model;
        $comment->forceFill($attributes);
        $this->save($comment);

        return $comment;
    }

    /** The comment row, locked for the rest of the caller's transaction; null when it is gone. */
    public function lock(NodeComment $comment): ?NodeComment
    {
        $model = $this->documentsConfig->model('node_comment');

        /** @var NodeComment|null $row */
        $row = $model::query()->whereKey($comment->getKey())->lockForUpdate()->first();

        return $row;
    }

    /** @return Generator<int, CommentRow> */
    public function lockDescendants(NodeComment $root): Generator
    {
        foreach ($this->lockedPages([$root->node_id], [$root->id]) as $page) {
            yield from $page;
        }
    }

    /** @return Generator<int, NodeComment> Full models only for an authorized hard delete, children first. */
    public function descendantsForDeletion(NodeComment $root): Generator
    {
        foreach ($this->lockedPages([$root->node_id], [$root->id]) as $page) {
            yield from $root->newQuery()->withoutGlobalScopes()
                ->whereKey(array_column($page, 'id'))->orderByDesc('id')->lockForUpdate()->get();
        }
    }

    /** @param array<int, int|string> $nodeIds Already locked by the node or drive purge. */
    public function purgeNodes(array $nodeIds): void
    {
        $model = $this->documentsConfig->model('node_comment');
        foreach (array_chunk($nodeIds, self::PAGE_SIZE) as $nodes) {
            foreach ($this->lockedPages($nodes, null) as $page) {
                $model::query()->withoutGlobalScopes()->whereKey(array_column($page, 'id'))->toBase()->delete();
            }
        }
    }

    /**
     * Walk physical rows under the node lock. Keep one page per depth, even for
     * very wide threads. Yield a page only once all its children have been visited.
     *
     * @param  list<int|string>                 $nodes
     * @param  list<int|string>|null            $parents null starts at the top-level comments
     * @return Generator<int, list<CommentRow>>
     */
    private function lockedPages(array $nodes, ?array $parents): Generator
    {
        $model = $this->documentsConfig->model('node_comment');
        $path = [];
        $after = null;
        while (true) {
            $query = $model::query()->withoutGlobalScopes()->whereIn('node_id', $nodes);
            if ($parents === null) {
                $query->whereNull('parent_id');
            } else {
                $query->whereIn('parent_id', $parents);
            }
            if ($after !== null) {
                $query->where('id', '>', $after);
            }

            /** @var list<CommentRow> $page */
            $page = $query->orderBy('id')->limit(self::PAGE_SIZE)->lockForUpdate()->toBase()
                ->get(['id', 'parent_id', 'author_type', 'author_id', 'deleted_at'])->all();
            if ($page !== []) {
                $path[] = [$parents, $page];
                $parents = array_column($page, 'id');
                $after = null;

                continue;
            }

            while ($path !== []) {
                [$parents, $page] = array_pop($path);
                yield $page;
                if (count($page) === self::PAGE_SIZE) {
                    $after = $page[self::PAGE_SIZE - 1]->id;

                    continue 2;
                }
            }

            return;
        }
    }

    public function tombstone(NodeComment $comment): void
    {
        $comment->forceFill(['body' => '', 'deleted_at' => Carbon::now()]);
        $this->save($comment);
    }

    public function resolve(NodeComment $comment, int|string|null $resolvedBy = null): NodeComment
    {
        $comment->forceFill([
            'resolved_at' => Carbon::now(),
            'resolved_by' => $resolvedBy,
        ]);
        $this->save($comment);

        return $comment;
    }

    public function reopen(NodeComment $comment): NodeComment
    {
        $comment->forceFill(['resolved_at' => null, 'resolved_by' => null, 'updated_at' => Carbon::now()]);
        $this->save($comment);

        return $comment;
    }

    public function delete(NodeComment $comment): void
    {
        if ($comment->delete() !== true) {
            throw new RuntimeException('[Vaulter] Comment deletion was cancelled.');
        }
    }

    private function save(NodeComment $comment): void
    {
        if (!$comment->save()) {
            throw new RuntimeException('[Vaulter] Comment save was cancelled.');
        }
    }
}
