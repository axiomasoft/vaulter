<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Vaulter\Drive\Access\AccessResolver;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Enums\Access\Ability;
use Vaulter\Drive\Enums\Access\GrantScope;
use Vaulter\Drive\Models\Access\NodeGrant;
use Vaulter\Drive\Models\Node;
use Vaulter\Drive\Repositories\NodeReadRepository;
use Vaulter\Drive\Testing\Access\AccessTestHelpers;

beforeEach(function (): void {
    config()->set('vaulter-drive.access.permission_driver', 'database');
});

it('lists the nodes a subject is granted access to', function (): void {
    $storage = AccessTestHelpers::storage();
    $a = AccessTestHelpers::folder($storage, null, 'a');
    $b = AccessTestHelpers::folder($storage, null, 'b');
    AccessTestHelpers::folder($storage, null, 'c'); // ungranted

    AccessTestHelpers::grant($a, RoleRegistry::READER, scope: GrantScope::Item);
    AccessTestHelpers::grant($b, RoleRegistry::READER, scope: GrantScope::Item);

    $resolver = app(AccessResolver::class);
    $ids = $resolver->sharedNodeIds(AccessTestHelpers::user());

    expect($ids)->toHaveCount(2)
        ->and($ids)->toContain($a->id)
        ->and($ids)->toContain($b->id);
});

it('excludes a candidate cut off by an inheritance boundary on re-resolution', function (): void {
    $storage = AccessTestHelpers::storage();
    $parent = AccessTestHelpers::folder($storage, null, 'parent');
    $child = AccessTestHelpers::folder($storage, $parent, 'child', inheritGrants: false);

    // The subject is granted on the parent (subtree) — so it appears in the raw
    // "shared" index for the parent; the child's boundary cuts that grant off.
    AccessTestHelpers::grant($parent, RoleRegistry::READER, scope: GrantScope::Subtree);

    $resolver = app(AccessResolver::class);
    $actor = AccessTestHelpers::user();

    // Re-resolving each candidate node drops the walled child.
    $candidates = Node::query()->whereIn('id', [$parent->id, $child->id])->get();
    $visible = $resolver->filterSharedWith($actor, $candidates);
    $visibleIds = array_map(static fn (Node $n): int|string => $n->id, $visible);

    expect($visibleIds)->toContain($parent->id)
        ->and($visibleIds)->not->toContain($child->id);
});

it('reads the subject index once for drives that expand the actor alike', function (): void {
    $granted = [];
    foreach (range(1, 6) as $i) {
        $storage = AccessTestHelpers::storage();
        $node = AccessTestHelpers::folder($storage, null, 'shared-'.$i);
        AccessTestHelpers::folder($storage, null, 'private-'.$i);
        AccessTestHelpers::grant($node, RoleRegistry::READER, scope: GrantScope::Item);
        $granted[] = $node->id;
    }
    $grants = (new NodeGrant)->getTable();
    $reads = 0;
    DB::listen(static function (QueryExecuted $query) use ($grants, &$reads): void {
        if (str_contains($query->sql, $grants)) {
            $reads++;
        }
    });

    $ids = app(AccessResolver::class)->sharedNodeIds(AccessTestHelpers::user());

    sort($ids);
    sort($granted);
    expect($ids)->toBe($granted)
        ->and($reads)->toBe(1);
});

it('reads the grants once for the candidate ids of drives that expand the actor alike', function (): void {
    $expected = [];
    foreach (range(1, 6) as $i) {
        $storage = AccessTestHelpers::storage();
        $node = AccessTestHelpers::folder($storage, null, 'shared-'.$i);
        AccessTestHelpers::folder($storage, null, 'private-'.$i);
        AccessTestHelpers::grant($node, RoleRegistry::READER, scope: GrantScope::Item);
        $expected[] = $node->id;
    }
    $grants = (new NodeGrant)->getTable();
    $reads = 0;
    DB::listen(static function (QueryExecuted $query) use ($grants, &$reads): void {
        if (str_contains($query->sql, $grants)) {
            $reads++;
        }
    });

    $ids = app(NodeReadRepository::class)->candidateNodeIds(AccessTestHelpers::user());

    sort($ids);
    sort($expected);
    expect($ids)->toBe($expected)
        ->and($reads)->toBe(1);
});

it('resolves a page in one ancestor walk and keeps the reference order across boundaries', function (): void {
    $actor = AccessTestHelpers::user();
    $drive = AccessTestHelpers::storage();
    $root = AccessTestHelpers::folder($drive, null, 'Root');
    AccessTestHelpers::grant($root, RoleRegistry::READER, scope: GrantScope::Subtree);
    $rows = [];
    foreach (range(1, 50) as $index) {
        $parent = AccessTestHelpers::folder($drive, $root, 'Folder '.$index, inheritGrants: $index % 3 !== 0);
        $child = AccessTestHelpers::folder($drive, $parent, 'Same name');
        if ($index % 5 === 0) {
            AccessTestHelpers::grant($child, RoleRegistry::READER, scope: GrantScope::Item);
        }
        $rows[] = $child;
    }
    $resolver = app(AccessResolver::class);
    $reference = array_filter($rows, static fn (Node $node): bool => $resolver->can($actor, Ability::View, $node));
    $walks = 0;
    $reads = 0;
    $table = (new NodeGrant)->getTable();
    DB::listen(static function (QueryExecuted $event) use (&$walks, &$reads, $table): void {
        $walks += (int) str_contains(strtolower($event->sql), 'with recursive');
        $reads += (int) str_contains($event->sql, $table);
    });
    $stream = static function () use ($rows): Generator {
        foreach ($rows as $node) {
            yield 0 => $node;
        }
    };
    $visible = $resolver->filterSharedWith($actor, $stream());
    expect(array_column($visible, 'id'))->toBe(array_column($reference, 'id'))
        ->and($walks)->toBe(1)
        ->and($reads)->toBe(1);
});

it('starts shared and candidate lookups at the grant index without hydrating unrelated drives', function (): void {
    $actor = AccessTestHelpers::user();
    $drive = AccessTestHelpers::storage();
    $node = AccessTestHelpers::folder($drive, null, 'Granted');
    AccessTestHelpers::grant($node, RoleRegistry::READER, scope: GrantScope::Item);
    foreach (range(1, 5) as $_) {
        AccessTestHelpers::storage();
    }

    $hydrated = [];
    $drive::retrieved(static function ($row) use (&$hydrated): void {
        $hydrated[] = $row->id;
    });
    foreach ([app(AccessResolver::class)->sharedNodeIds(...), app(NodeReadRepository::class)->candidateNodeIds(...)] as $lookup) {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $ids = $lookup($actor);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        expect($ids)->toBe([$node->id])
            ->and($queries[0]['query'])->toContain((new NodeGrant)->getTable(), 'subject_type', 'subject_id')
            ->and(array_diff($hydrated, [$drive->id]))->toBe([]);
    }
});
