<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Vaulter\Configuration\TenancyOptions;
use Vaulter\Drive\Actions\Drives\DeleteDriveAction;
use Vaulter\Drive\Actions\Drives\PurgeDriveStepAction;
use Vaulter\Drive\Contracts\Deletion\DriveContext as DeletionDriveContext;
use Vaulter\Drive\Contracts\Deletion\NodeDeletionGuard;
use Vaulter\Drive\Data\UploadOptions;
use Vaulter\Drive\Data\UploadSource;
use Vaulter\Drive\Enums\DriveStatus;
use Vaulter\Drive\Exceptions\Nodes\NodeDeletionBlockedException;
use Vaulter\Drive\Jobs\PurgeDriveJob;
use Vaulter\Drive\Models\Drive;
use Vaulter\Drive\Models\Node;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Drive\Testing\Drive\DriveTestHelpers;
use Vaulter\Exceptions\Tenancy\TenancyMisconfiguredException;
use Vaulter\Tenancy\TenancyBypass;

beforeEach(fn () => DriveTestHelpers::insideOperation());

final class RecordingDeletionGuard implements NodeDeletionGuard
{
    public bool $blocked = true;

    /** @var list<DeletionDriveContext> */
    public array $calls = [];

    public function assertCanDelete(DeletionDriveContext $context): void
    {
        $this->calls[] = $context;
        if ($this->blocked) {
            throw NodeDeletionBlockedException::forOperation($context->operation, 'legal hold');
        }
    }
}

it('blocks all five delete paths with HTTP 423 NodeDeletionBlockedException when legal hold is active', function (): void {
    $guard = new RecordingDeletionGuard;
    app()->instance(NodeDeletionGuard::class, $guard);

    $drive = DriveTestHelpers::drive();
    $file = $drive->files()->upload(UploadSource::fromStream(DriveTestHelpers::streamFor('v1'), 'hold.txt'), new UploadOptions);
    $drive->files()->addRevision($file, UploadSource::fromStream(DriveTestHelpers::streamFor('v2'), 'hold.txt'));
    $model = DriveTestHelpers::model($file);
    $oldRev = $model->file()->firstOrFail()->versions()->orderBy('number')->firstOrFail();

    // 1. TrashNodeAction
    expect(fn () => $drive->nodes()->trash($file))->toThrow(NodeDeletionBlockedException::class);
    // 2. DeleteFileRevisionAction
    expect(fn () => $drive->files()->deleteRevision($file, $oldRev->id))->toThrow(NodeDeletionBlockedException::class);
    // 3. DeleteDriveAction
    expect(fn () => $drive->delete())->toThrow(NodeDeletionBlockedException::class);

    // 4. PurgeNodeAction (trash first while guard temporarily open, then block purge)
    $guard->blocked = false;
    $drive->nodes()->trash($file);
    $guard->blocked = true;
    expect(fn () => $drive->trash()->purge($file))->toThrow(NodeDeletionBlockedException::class);

    // 5. PurgeDriveStepAction (mark drive deleting while open, then block step purge)
    $driveModel = $drive->model();
    $driveId = $driveModel->id;
    $tenantId = $driveModel->tenant_id;
    $guard->blocked = false;
    Queue::fake();
    app(DeleteDriveAction::class)->execute(DriveContext::system($driveModel, 'test'));
    $guard->blocked = true;

    try {
        app(PurgeDriveStepAction::class)->execute($driveId, $tenantId);
        test()->fail('Expected NodeDeletionBlockedException from PurgeDriveStepAction.');
    } catch (NodeDeletionBlockedException $e) {
        expect($e->httpStatus())->toBe(423)
            ->and($e->problemCode())->toBe('node_deletion_blocked');
    }

    $ops = array_map(static fn (DeletionDriveContext $c): string => $c->operation, $guard->calls);
    expect($ops)->toContain('node.trash', 'revision.delete', 'drive.delete', 'node.purge', 'drive.purge');
});

it('propagates tenant_id into PurgeDriveJob and fails closed when tenancy or RLS is enabled without a tenant', function (): void {
    Queue::fake();
    $drive = DriveTestHelpers::drive();
    DB::table($drive->model()->getTable())->where('id', $drive->model()->id)->update(['tenant_id' => 'tenant-42']);
    $freshDrive = $drive->model()->refresh();

    app(DeleteDriveAction::class)->execute(DriveContext::system($freshDrive, 'test'));
    Queue::assertPushed(PurgeDriveJob::class, static fn (PurgeDriveJob $job): bool => (string) $job->driveId === (string) $freshDrive->id && $job->tenantId === 'tenant-42');

    config()->set('vaulter.tenancy.rls', true);
    app()->forgetInstance(TenancyOptions::class);
    app()->forgetInstance(PurgeDriveStepAction::class);

    expect(fn () => app(PurgeDriveStepAction::class)->execute($freshDrive->id, null))
        ->toThrow(TenancyMisconfiguredException::class);
});

it('purges deleting drive under PostgreSQL NOBYPASSRLS and FORCE RLS after establishing transaction-local RLS context', function (): void {
    if (DB::connection()->getDriverName() !== 'pgsql') {
        expect(true)->toBeTrue();

        return;
    }

    $guard = new RecordingDeletionGuard;
    app()->instance(NodeDeletionGuard::class, $guard);

    config()->set('vaulter.tenancy.rls', true);
    app()->forgetInstance(TenancyOptions::class);
    app()->forgetInstance(PurgeDriveStepAction::class);

    $drive = DriveTestHelpers::drive();
    $drive->folders()->create('Protected');
    $model = $drive->model();
    $tenant = '101';
    $table = $model->getTable();
    $nodeTable = (new Node)->getTable();
    DB::table($table)->where('id', $model->id)->update(['tenant_id' => $tenant, 'status' => DriveStatus::Deleting->value]);
    DB::table($nodeTable)->where('drive_id', $model->id)->update(['tenant_id' => $tenant]);

    DB::statement("DO $$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'vaulter_rls_worker') THEN CREATE ROLE vaulter_rls_worker NOBYPASSRLS NOLOGIN; END IF; END $$;");
    DB::statement('GRANT ALL ON ALL TABLES IN SCHEMA public TO vaulter_rls_worker');
    DB::statement('GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO vaulter_rls_worker');
    DB::statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
    DB::statement("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");
    DB::statement("DROP POLICY IF EXISTS p_rls_drive ON {$table}");
    DB::statement("CREATE POLICY p_rls_drive ON {$table} USING (tenant_id::text = current_setting('vaulter.tenant_id', true)) WITH CHECK (tenant_id::text = current_setting('vaulter.tenant_id', true))");
    DB::statement('SET LOCAL ROLE vaulter_rls_worker');

    $bypass = app(TenancyBypass::class);
    expect($bypass->active())->toBeFalse();

    // Guard blocks with 423 while row IS visible via set_config (never falsely returns true).
    expect(fn () => app(PurgeDriveStepAction::class)->execute($model->id, $tenant))
        ->toThrow(NodeDeletionBlockedException::class)
        ->and(DB::table($table)->where('id', $model->id)->whereRaw("current_setting('vaulter.tenant_id', true) = '' OR tenant_id::text = ?", [$tenant])->exists())->toBeFalse();

    // Lift hold: purge converges and deletes the drive under NOBYPASSRLS + FORCE RLS.
    $guard->blocked = false;
    expect(app(PurgeDriveStepAction::class)->execute($model->id, $tenant))->toBeTrue();

    DB::statement('RESET ROLE');
    expect(Drive::query()->whereKey($model->id)->exists())->toBeFalse();
});
