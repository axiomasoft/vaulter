<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Drive\Content\FileContentLifecycle;
use Vaulter\Drive\Data\Security\NodeDeletionCheck;
use Vaulter\Drive\Models\Drive;
use Vaulter\Drive\Models\File;
use Vaulter\Drive\Models\Node;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Drive\Repositories\EscapedKeySet;
use Vaulter\Drive\Repositories\NodeStoreRepository;
use Vaulter\Drive\Security\AllowNodeDeletionGuard;

it('keeps escaped key groups inside adjacent filters and preserves quoted keys', function (): void {
    $db = app(VaulterDatabase::class)->connection();
    $keys = $db->query()->selectRaw('? as id, 1 as active', ["O'Brien"])
        ->unionAll($db->query()->selectRaw('? as id, 0 as active', ['excluded']))
        ->unionAll($db->query()->selectRaw('? as id, 1 as active', ['18446744073709551615']));
    $query = $db->query()->fromSub($keys, 'k')->where('k.active', 1);
    $ids = ["O'Brien", ...array_fill(0, 1000, 'missing'), 'excluded', '18446744073709551615'];

    expect(EscapedKeySet::whereIn(clone $query, 'k.id', [])->count())->toBe(0)
        ->and(EscapedKeySet::whereIn($query, 'k.id', $ids)->pluck('id')->all())
        ->toEqualCanonicalizing(["O'Brien", '18446744073709551615']);
});

it('locks a wide subtree once in id order and bounds deletion checks and writes', function (): void {
    $db = app(VaulterDatabase::class)->connection();
    $db->table((new Drive)->getTable())->insert(['id' => 1, 'owner_type' => 'team', 'owner_id' => '1', 'name' => 'drive']);
    $drive = Drive::query()->findOrFail(1);
    $db->table((new Node)->getTable())->insert([
        ['id' => 1, 'drive_id' => 1, 'parent_id' => null, 'kind' => 'folder', 'name' => 'outside', 'name_key' => 'outside'],
        ['id' => 2, 'drive_id' => 1, 'parent_id' => 1, 'kind' => 'folder', 'name' => 'wide', 'name_key' => 'wide'],
    ]);
    $root = Node::query()->findOrFail(2);
    $store = app(NodeStoreRepository::class);
    $context = DriveContext::system($drive, 'wide subtree');
    $ids = range(9_007_199_254_740_993, 9_007_199_254_741_994);
    foreach (array_chunk($ids, 100) as $chunk) {
        $db->table($root->getTable())->insert(array_map(static fn (int $id): array => [
            'id' => $id, 'drive_id' => $drive->id, 'parent_id' => $root->id,
            'kind' => 'file', 'name' => "leaf-$id", 'name_key' => "leaf-$id",
        ], $chunk));
        $db->table((new File)->getTable())->insert(array_map(static fn (int $id): array => [
            'id' => $id, 'node_id' => $id,
        ], $chunk));
    }
    array_unshift($ids, $root->getKey());
    $members = collect($ids);
    $expected = array_map(strval(...), $ids);
    $db->flushQueryLog();
    $db->enableQueryLog();
    try {
        // Missing keys take the single lock statement past 65,535 without a large fixture.
        $locked = $store->lockForUpdate([null, ...array_reverse($expected), ...range(3, 65_538), $ids[0]]);
        expect($db->getQueryLog())->toHaveCount(1)
            ->and(array_map(strval(...), $locked->keys()->all()))->toBe($expected);
        $check = NodeDeletionCheck::forSubtree('purge_node', $context, $root, $locked, []);
        app(AllowNodeDeletionGuard::class)->assertDeletable($check);
        expect($check->affectedNodeIds)->toBe($expected)
            ->and($check->affectedFileIds)->toBe(array_slice($expected, 1))
            ->and(app(FileContentLifecycle::class)->preparePurge($locked))->toBe(0);
        $store->trashSubtree($members, $root, null, Carbon::now());
        expect($root->newQuery()->where('trash_root_id', $root->id)->count())->toBe(count($ids));
        $store->restoreSubtree($members);
        expect($root->newQuery()->where('trash_root_id', $root->id)->count())->toBe(0);
        $store->purgeSubtree($members);
        expect($root->newQuery()->where('parent_id', $root->id)->count())->toBe(0)
            ->and($root->fresh())->toBeNull()
            ->and(Node::query()->pluck('id')->all())->toBe([1]);
        expect(collect($db->getQueryLog())->pluck('bindings')->map(static fn (array $bindings): int => count($bindings))->max())->toBeLessThanOrEqual(900);
    } finally {
        $db->disableQueryLog();
        $db->flushQueryLog();
    }
});
