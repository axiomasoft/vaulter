<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Data\UploadSource;
use Vaulter\Drive\Enums\NodeKind;
use Vaulter\Drive\Exceptions\Access\PermissionDeniedException;
use Vaulter\Drive\Exceptions\Nodes\InvalidDestinationException;
use Vaulter\Drive\Exceptions\Nodes\InvalidNodeNameException;
use Vaulter\Drive\Models\Node;
use Vaulter\Drive\Repositories\NodeReadRepository;
use Vaulter\Drive\Testing\Access\AccessTestHelpers;
use Vaulter\Drive\Testing\Drive\DriveTestHelpers;

it('creates nested folders from array segments or a slash path idempotently', function (): void {
    $drive = DriveTestHelpers::drive();

    $leafA = $drive->folders()->ensurePath(['Clients', '2026', 'ACME']);
    $leafB = $drive->folders()->ensurePath('/Clients/2026/ACME/');
    $deeper = $drive->folders()->ensurePath(['Reports', 'Q1'], $leafA);

    expect($leafA->kind)->toBe(NodeKind::Folder)
        ->and($leafA->name)->toBe('ACME')
        ->and($leafB->id)->toBe($leafA->id)
        ->and($deeper->name)->toBe('Q1');

    $crumbNames = app(NodeReadRepository::class)
        ->breadcrumb(Node::query()->findOrFail($deeper->id))
        ->pluck('name')
        ->all();
    expect($crumbNames)->toContain('Clients', '2026', 'ACME', 'Reports', 'Q1');

    expect($drive->folders()->ensurePath([])->id)->toBe($drive->root()->id);
});

it('fails when an intermediate path segment is not a folder', function (): void {
    Storage::fake('local');
    $drive = DriveTestHelpers::drive();
    $drive->files()->upload(UploadSource::fromStream(stream: DriveTestHelpers::streamFor('hello'), name: 'report.txt'));

    expect(fn () => $drive->folders()->ensurePath(['report.txt', 'sub']))
        ->toThrow(InvalidDestinationException::class);

    expect(fn () => $drive->folders()->ensurePath(['Clients', '']))
        ->toThrow(InvalidNodeNameException::class);
});

it('allows traversing an existing path with view only but requires create to materialize missing segments', function (): void {
    config()->set('vaulter-drive.access.permission_driver', 'database');
    $drive = DriveTestHelpers::drive();
    $existing = $drive->folders()->ensurePath(['Shared', 'Docs']);

    AccessTestHelpers::grant($drive->model()->rootNode()->firstOrFail(), RoleRegistry::READER, subjectId: 7);
    $reader = $drive->actingAs(AccessTestHelpers::user(7));

    expect($reader->folders()->ensurePath(['Shared', 'Docs'])->id)->toBe($existing->id)
        ->and(fn () => $reader->folders()->ensurePath(['Shared', 'Docs', 'New']))->toThrow(PermissionDeniedException::class);
});
