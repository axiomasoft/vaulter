<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Vaulter\Configuration\DatabaseOptions;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Drive\Content\FileContentLifecycle;
use Vaulter\Drive\Content\RevisionBlobLinks;
use Vaulter\Drive\Data\Security\NodeDeletionCheck;
use Vaulter\Drive\Models\Drive;
use Vaulter\Drive\Models\File;
use Vaulter\Drive\Models\Node;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Drive\Repositories\EscapedKeySet;
use Vaulter\Drive\Repositories\NodeStoreRepository;
use Vaulter\Drive\Security\AllowNodeDeletionGuard;
use Vaulter\Drive\Tests\Fixtures\RevisionBlobPins;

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

it('purges file heads and all revision pins in bounded batches after checking persisted custody', function (): void {
    $database = app(VaulterDatabase::class);
    $db = $database->connection();
    $schema = app(DatabaseOptions::class);
    $db->table($schema->table('drives'))->insert(['id' => 1, 'owner_type' => 'team', 'owner_id' => '1', 'name' => 'drive']);
    $context = DriveContext::system(Drive::query()->findOrFail(1), 'batch purge');
    $hash = hash('sha256', 'abc');
    $db->table($schema->table('blobs'))->insert([
        'id' => 1, 'scope_key' => 'global', 'storage_key' => 'batch', 'sha256' => $hash, 'size_bytes' => 3,
    ]);
    $db->table($schema->table('nodes'))->insert(['id' => 502, 'drive_id' => 1, 'kind' => 'folder', 'name' => 'root', 'name_key' => 'root']);
    // Two revisions per file take the first 500 files past the 900-binding limit.
    foreach (array_chunk(range(1, 501), 50) as $ids) {
        $db->table($schema->table('nodes'))->insert(array_map(static fn (int $id): array => [
            'id' => $id, 'drive_id' => 1, 'parent_id' => 502, 'kind' => 'file', 'name' => "f$id", 'name_key' => "f$id",
        ], $ids));
        $db->table($schema->table('files'))->insert(array_map(static fn (int $id): array => [
            'id' => $id, 'node_id' => $id,
        ], $ids));
        foreach ([1, 2] as $number) {
            $db->table($schema->table('file_revisions'))->insert(array_map(static fn (int $id): array => [
                'id' => 2 * $id + $number, 'file_id' => $id, 'number' => $number, 'blob_id' => 1,
                'sha256' => $hash, 'size_bytes' => 3, 'original_name' => "f$id", 'status' => 'committed',
            ], $ids));
            $db->table($schema->table('file_revision_blobs'))->insert(array_map(static fn (int $id): array => [
                'file_revision_id' => 2 * $id + $number, 'blob_id' => 1,
            ], $ids));
            $db->table($schema->table('blob_references'))->insert(array_map(static fn (int $id): array => [
                'blob_id' => 1, 'owner_type' => RevisionBlobLinks::OWNER_TYPE,
                'reference_key' => RevisionBlobLinks::referenceKey(2 * $id + $number),
            ], $ids));
        }
    }
    $db->table($schema->table('files'))->update(['current_revision_id' => $db->raw('2 * id + 2')]);
    $nodes = array_values(Node::query()->where('parent_id', 502)->orderBy('id')->get()->all());
    $lifecycle = app(FileContentLifecycle::class);
    $last = $db->table($schema->table('nodes'))->where('id', 501);
    $last->update(['properties' => json_encode(['custody' => ['litigation_hold' => true]], JSON_THROW_ON_ERROR)]);
    expect(fn () => $database->transaction(fn () => $lifecycle->purgeMany($context, $nodes)))->toThrow(HttpException::class)
        ->and(RevisionBlobPins::all())->toBe(1002)
        ->and(File::query()->whereNotNull('current_revision_id')->count())->toBe(501);
    $last->update(['properties' => null]);

    $db->flushQueryLog();
    $db->enableQueryLog();
    try {
        $database->transaction(function () use ($lifecycle, $nodes, $context): void {
            expect($lifecycle->preparePurge($nodes))->toBe(3006);
            $lifecycle->purgeMany($context, $nodes);
        });
        expect(count($db->getQueryLog()))->toBeLessThanOrEqual(24);
        foreach ($db->getQueryLog() as $query) {
            expect(count($query['bindings']))->toBeLessThanOrEqual(900);
        }
    } finally {
        $db->disableQueryLog();
        $db->flushQueryLog();
    }
    expect(RevisionBlobPins::all())->toBe(0)
        ->and($db->table($schema->table('file_revision_blobs'))->count())->toBe(0)
        ->and(File::query()->whereNotNull('current_revision_id')->count())->toBe(0);
});
