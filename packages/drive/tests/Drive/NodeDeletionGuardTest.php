<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Vaulter\Drive\Actions\Drives\PurgeDriveStepAction;
use Vaulter\Drive\Configuration\DriveOptions;
use Vaulter\Drive\Contracts\Security\NodeDeletionGuard;
use Vaulter\Drive\Data\Security\NodeDeletionCheck;
use Vaulter\Drive\Data\UploadOptions;
use Vaulter\Drive\Data\UploadSource;
use Vaulter\Drive\Enums\DriveStatus;
use Vaulter\Drive\Exceptions\Security\NodeDeletionBlockedException;
use Vaulter\Drive\Testing\Drive\DriveTestHelpers;
use Vaulter\Schema\SchemaHelpers;

final class SubtreeTestHold implements NodeDeletionGuard
{
    public ?string $target = null;

    public bool $revisionHold = false;

    /** @var array<string, NodeDeletionCheck> */
    public array $checks = [];

    public function assertDeletable(NodeDeletionCheck $check): void
    {
        expect(DB::connection()->transactionLevel())->toBeGreaterThan(0);
        $this->checks[$check->operation] = $check;
        $targets = $this->revisionHold ? $check->affectedRevisionIds : [...$check->ancestorNodeIds, ...$check->affectedNodeIds];
        if ($this->target !== null && ($check->nodeId === null || in_array($this->target, $targets, true))) {
            throw new NodeDeletionBlockedException('retained');
        }
    }
}

it('rejects an invalid configured deletion guard before resolving an action', function (): void {
    expect(fn () => DriveOptions::fromArray(['access' => ['deletion_guard' => NodeDeletionGuard::class]], 'vaulter-drive'))
        ->toThrow(InvalidArgumentException::class, 'access.deletion_guard');
});

it('checks the locked ancestry and affected payload before every deletion', function (): void {
    DriveTestHelpers::insideOperation();
    $hold = new SubtreeTestHold;
    config(['vaulter-drive.access.deletion_guard' => SubtreeTestHold::class]);
    app()->instance(SubtreeTestHold::class, $hold);
    $drive = DriveTestHelpers::drive();
    $folder = $drive->folders()->create('retained');
    $file = $drive->files()->upload(UploadSource::fromString('one', 'note.txt'), new UploadOptions(parent: $folder));
    $drive->files()->addRevision($file, UploadSource::fromString('two', 'note.txt'));
    $payload = DriveTestHelpers::model($file)->file()->firstOrFail();
    $revisions = $payload->versions()->orderBy('id')->pluck('id')->map(strval(...))->all();
    $schema = app(SchemaHelpers::class);
    $references = DB::table($schema->table('blob_references'))->orderBy('id')->get()->all();
    $blobs = DB::table($schema->table('blobs'))->orderBy('id')->get()->all();
    $hold->target = $folder->id;
    expect(fn () => $drive->files()->deleteRevision($file, $revisions[0]))->toThrow(NodeDeletionBlockedException::class)
        ->and(fn () => $drive->nodes()->trash($file))->toThrow(NodeDeletionBlockedException::class)
        ->and(fn () => $drive->delete())->toThrow(NodeDeletionBlockedException::class);
    $check = $hold->checks['delete_file_revision'];
    expect($check->ancestorNodeIds)->toBe([$folder->id, $drive->root()->id])
        ->and($check->affectedNodeIds)->toBe([$file->id])
        ->and($check->affectedFileIds)->toBe([(string) $payload->id])
        ->and($check->affectedRevisionIds)->toBe([$revisions[0]])
        ->and($check->fileId)->toBe((string) $payload->id)
        ->and($check->revisionId)->toBe($revisions[0])
        ->and($check->actorRef)->not->toBeEmpty()
        ->and($hold->checks['trash_node']->affectedRevisionIds)->toBe($revisions)
        ->and($hold->checks['delete_drive']->driveId)->toBe((string) $drive->model()->id)
        ->and($drive->model()->refresh()->status)->toBe(DriveStatus::Active)
        ->and(DriveTestHelpers::model($file)->trashed_at)->toBeNull();

    $hold->target = null;
    $drive->nodes()->trash($folder);
    $hold->revisionHold = true;
    $hold->target = $revisions[0];
    expect(fn () => $drive->trash()->purge($folder))->toThrow(NodeDeletionBlockedException::class);
    $check = $hold->checks['purge_node'];
    expect($check->ancestorNodeIds)->toBe([$drive->root()->id])
        ->and($check->affectedNodeIds)->toContain($folder->id, $file->id)
        ->and($check->affectedFileIds)->toBe([(string) $payload->id])
        ->and($check->affectedRevisionIds)->toBe($revisions)
        ->and(DB::table($schema->table('blob_references'))->orderBy('id')->get()->all())->toEqual($references)
        ->and(DB::table($schema->table('blobs'))->orderBy('id')->get()->all())->toEqual($blobs);

    $other = $drive->folders()->create('expired');
    $drive->nodes()->trash($other);
    $this->artisan('vaulter:trash:purge', ['--days' => 0])->assertSuccessful();
    expect(DB::table($schema->table('nodes'))->where('id', $other->id)->exists())->toBeFalse()
        ->and(DB::table($schema->table('nodes'))->where('id', $folder->id)->exists())->toBeTrue();

    $hold->target = null;
    $drive->trash()->purge($folder);
    Queue::fake();
    $model = $drive->model();
    $drive->delete();
    $hold->revisionHold = false;
    $hold->target = $model->root_node_id === null ? null : (string) $model->root_node_id;
    $step = app(PurgeDriveStepAction::class);
    try {
        $step->execute($model->id);
        test()->fail('A hold on the root must block finalization.');
    } catch (NodeDeletionBlockedException $e) {
        expect($e->httpStatus())->toBe(423)
            ->and($e->problemCode())->toBe('vaulter.drive.deletion_blocked_by_hold')
            ->and($e->reason)->toBe('retained');
    }
    expect($hold->checks['purge_drive_finish']->nodeId)->toBeNull()
        ->and($model->refresh()->status)->toBe(DriveStatus::Deleting);
    $hold->target = null;
    expect($step->execute($model->id))->toBeTrue();
});
