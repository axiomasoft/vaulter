<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Vaulter\Configuration\DatabaseOptions;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Drive\Data\UploadSource;
use Vaulter\Drive\Repositories\NodeReadRepository;
use Vaulter\Drive\Repositories\TenantDriveQueries;
use Vaulter\Drive\Testing\Drive\DriveTestHelpers;

it('scopes revision joins, node batches and physical blobs before host filtering', function (): void {
    Storage::fake('local');
    config()->set('vaulter-media.dedup.scope', 'tenant');
    $drive = DriveTestHelpers::drive();
    $file = $drive->files()->upload(UploadSource::fromStream(DriveTestHelpers::streamFor('scope'), 'notes.txt'));
    $database = app(VaulterDatabase::class);
    $db = $database->connection();
    $tables = app(DatabaseOptions::class);
    $database->write(static function () use ($db, $tables): void {
        foreach (['nodes', 'files', 'file_revisions', 'blobs'] as $name) {
            $db->table($tables->table($name))->update(['tenant_id' => 42]);
        }
    });

    $nodes = app(NodeReadRepository::class);
    $inventory = new TenantDriveQueries($db, 42, $tables);
    $other = new TenantDriveQueries($db, 43, $tables);
    $driveId = $drive->model()->getKey();
    expect($nodes->liveByIds(['invalid', $file->id])->where('name', 'notes.txt')->count())->toBe(1)
        ->and($nodes->liveByIds([])->count())->toBe(0)
        ->and($inventory->liveNodes($driveId)->where('n.name', 'notes.txt')->count())->toBe(1)
        ->and($other->liveNodes($driveId)->count())->toBe(0)
        ->and((string) $inventory->revisions()->first()->node_id)->toBe((string) $file->id)
        ->and($other->revisions()->count())->toBe(0)
        ->and($inventory->storedBlobs()->count())->toBe(1)
        ->and($other->storedBlobs()->count())->toBe(0)
        ->and($inventory->reservedUploads()->count())->toBe(0)
        ->and($inventory->grants()->count())->toBe(0);

    $database->write(static fn () => $db->table($tables->table('files'))->update(['tenant_id' => 43]));
    expect($inventory->revisions()->count())->toBe(0);
});
