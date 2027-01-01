<?php

declare(strict_types=1);

namespace Vaulter\Drive\Actions\Drives;

use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Packman\Attributes\Internal;
use Throwable;
use Vaulter\Configuration\TenancyOptions;
use Vaulter\Contracts\Tenancy\ResolvesOwnerTenant;
use Vaulter\Contracts\Tenancy\TenantResolver;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Drive\Access\OperationGuard;
use Vaulter\Drive\Actions\Trash\PurgeNodeAction;
use Vaulter\Drive\Configuration\DriveOptions;
use Vaulter\Drive\Content\RevisionBlobLinks;
use Vaulter\Drive\Contracts\Deletion\DriveContext as DeletionDriveContext;
use Vaulter\Drive\Contracts\Deletion\NodeDeletionGuard as LegacyDeletionGuard;
use Vaulter\Drive\Contracts\Security\NodeDeletionGuard;
use Vaulter\Drive\Data\Security\NodeDeletionCheck;
use Vaulter\Drive\Data\Trash\PurgeNodeInput;
use Vaulter\Drive\Enums\DriveStatus;
use Vaulter\Drive\Events\Drives\DriveDeleted;
use Vaulter\Drive\Exceptions\Nodes\NodeNotFoundException;
use Vaulter\Drive\Models\Drive;
use Vaulter\Drive\Models\Node;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Drive\Repositories\Changes\ChangeEntryRepository;
use Vaulter\Drive\Repositories\Changes\ChangeHeadRepository;
use Vaulter\Drive\Repositories\NodeStoreRepository;
use Vaulter\Drive\Uploads\UploadSessionManager;
use Vaulter\Events\EventRecorder;
use Vaulter\Exceptions\Tenancy\TenancyMisconfiguredException;
use Vaulter\Modules\ModuleId;
use Vaulter\Operations\OperationRunner;
use Vaulter\Operations\OperationSpec;
use Vaulter\Support\Identity;

/**
 * One resumable step of purging a drive that is being deleted: open uploads
 * are aborted, up to BATCH children of the root go one by one — each as its own
 * root operation `drive.trash.purge` through PurgeNodeAction as the system actor 'drive-purge', the same
 * lifecycle, CAS and quota path as an ordinary purge — and when the root has no
 * children left one last transaction removes the root, the drive's change journal and
 * the drive row. Activity and outbox rows stay as history. Safe to repeat after any crash.
 */
#[Internal]
final readonly class PurgeDriveStepAction
{
    public const int BATCH = 100;

    public function __construct(
        private DriveOptions $config,
        private VaulterDatabase $database,
        private PurgeNodeAction $purge,
        private UploadSessionManager $uploads,
        private DriveOptions $driveConfig,
        private NodeStoreRepository $nodes,
        private EventRecorder $recorder,
        private ChangeEntryRepository $changes,
        private ChangeHeadRepository $heads,
        private RevisionBlobLinks $links,
        private OperationRunner $runner,
        private LegacyDeletionGuard $legacyGuard,
        private NodeDeletionGuard $deletionGuard,
        private TenancyOptions $tenancyOptions,
        private Container $container,
    ) {}

    /** @return bool true when the drive is gone (or was never being deleted), false while children remain */
    public function execute(int|string $driveId, int|string|null $tenantId = null): bool
    {
        $effectiveTenant = $this->resolveTrustedTenant($tenantId);

        return $this->withTenantContext($effectiveTenant, function () use ($driveId, $effectiveTenant): bool {
            $state = $this->database->transaction(function () use ($driveId, $effectiveTenant): ?array {
                $this->establishTransactionRls($effectiveTenant);

                $drive = $this->config->model('drive')::query()->whereKey($driveId)->first();
                if ($drive instanceof Drive && $effectiveTenant !== null
                    && Identity::stringify($drive->tenant_id) !== Identity::stringify($effectiveTenant)) {
                    throw NodeNotFoundException::forId('drive');
                }
                if (!$drive instanceof Drive || $drive->status !== DriveStatus::Deleting) {
                    return null;
                }

                $this->legacyGuard->assertCanDelete(new DeletionDriveContext(
                    tenantId: $drive->tenant_id,
                    driveId: $drive->id,
                    nodeIds: [],
                    operation: 'drive.purge',
                ));

                $context = DriveContext::system(drive: $drive, reason: OperationGuard::PURGE_REASON);
                $this->abortUploads($context, $drive);

                $nodeClass = $this->config->model('node');
                $root = $drive->root_node_id === null ? null : $nodeClass::query()->whereKey($drive->root_node_id)->first();
                $children = $root instanceof Node
                    ? $nodeClass::query()->where('drive_id', $drive->getKey())->where('parent_id', $root->getKey())->orderBy('id')->limit(self::BATCH)->get()
                    : null;

                return [$context, $root, $children];
            });

            if ($state === null) {
                return true;
            }

            [$context, $root, $children] = $state;
            if (!$root instanceof Node || $children === null) {
                return $this->finish($context, null, $effectiveTenant);
            }

            // One root operation per child: the documents drain runs before its transaction. A child that stays
            // refused (document_state_pending after the drain) rolls back only itself; the others still go, and the
            // first refusal is raised once the batch is done, so the step is repeated.
            $refusal = null;
            foreach ($children as $child) {
                try {
                    $this->runner->write(new OperationSpec('drive.trash.purge', new ModuleId('drive')), $context->operation, function () use ($context, $child, $effectiveTenant): void {
                        $this->establishTransactionRls($effectiveTenant);
                        $this->purge->execute($context, new PurgeNodeInput(node: $child, bypassTrashRequirement: true));
                    });
                } catch (NodeNotFoundException) {
                    // Gone since the read: the purge converges.
                } catch (Throwable $exception) {
                    $refusal ??= $exception;
                }
            }
            if ($refusal !== null) {
                throw $refusal;
            }
            if ($children->count() === self::BATCH) {
                return false;
            }

            return $this->finish($context, $root, $effectiveTenant);
        });
    }

    private function abortUploads(DriveContext $context, Drive $drive): void
    {
        $class = $this->driveConfig->model('upload_session');
        foreach ($class::query()->where('drive_id', $drive->getKey())->whereIn('status', ['initiated', 'uploading', 'assembled'])->cursor() as $session) {
            $this->uploads->abort(session: $session, actor: $context->actor->ref(), correlationId: $context->correlationId);
        }
    }

    /**
     * The last transaction: the root and the drive row go together, only when nothing
     * is left under the root. A child created since the last batch keeps the purge going.
     *
     * @return bool true when nothing is left to do, false when children appeared
     */
    private function finish(DriveContext $context, ?Node $root, int|string|null $effectiveTenant): bool
    {
        return $this->database->transaction(function () use ($context, $root, $effectiveTenant): bool {
            $this->establishTransactionRls($effectiveTenant);
            $this->database->lockAggregate('drives', $context->driveId());
            $drive = $this->config->model('drive')::query()->whereKey($context->driveId())->lockForUpdate()->first();
            if (!$drive instanceof Drive || $drive->status !== DriveStatus::Deleting) {
                return true;
            }
            $this->deletionGuard->assertDeletable(new NodeDeletionCheck(
                operation: 'purge_drive_finish',
                tenantId: $drive->tenant_id === null ? null : (string) $drive->tenant_id,
                driveId: (string) $drive->id,
                nodeId: null,
                ancestorNodeIds: [],
                fileId: null,
                revisionId: null,
                actorRef: NodeDeletionCheck::actorReference($context->actor->ref()),
            ));
            $this->legacyGuard->assertCanDelete(new DeletionDriveContext(
                tenantId: $drive->tenant_id,
                driveId: $drive->id,
                nodeIds: [],
                operation: 'drive.purge',
            ));
            $nodeClass = $this->config->model('node');
            if ($root !== null && $nodeClass::query()->where('drive_id', $drive->getKey())->where('parent_id', $root->getKey())->exists()) {
                return false;
            }
            // The revisions left on the drive (none after the node purges, unless a node was out of the root's
            // subtree) lose their edges and pins before the cascade of the drive row would drop them.
            $files = $this->config->model('file')::query()->select('id')
                ->whereIn('node_id', $nodeClass::query()->select('id')->where('drive_id', $drive->getKey()));
            $this->links->detachAll($this->config->model('file_revision')::query()->whereIn('file_id', $files)->orderBy('id')->pluck('id')->all());
            // The final drive cascade also reaches nodes disconnected from the root.
            // Drain their dependent trees through the same handlers as a node purge.
            /** @var Collection<int, int|string> $remaining */
            $remaining = $nodeClass::query()->withoutGlobalScopes()->where('drive_id', $drive->getKey())
                ->orderBy('id')->lockForUpdate()->pluck('id');
            $this->nodes->purgeSubtree($remaining);
            // The foreign keys cascade, but not on a SQLite connection without them: the
            // journal goes explicitly, head last (the journal lock comes after the drive's).
            $this->changes->deleteForDrive($context->driveId());
            $this->heads->delete($context->driveId());
            $drive->delete();
            $this->recorder->record(new DriveDeleted(driveId: Identity::stringify($drive->getKey()), ownerType: $drive->owner_type,
                ownerId: Identity::stringify($drive->owner_id), tenantId: $drive->tenant_id,
                profile: $drive->profile, actor: $context->actor->ref(), correlationId: $context->correlationId));

            return true;
        });
    }

    private function resolveTrustedTenant(int|string|null $tenantId): int|string|null
    {
        $effectiveTenant = $tenantId;
        if ($effectiveTenant === null && $this->tenancyOptions->resolver !== null) {
            try {
                $effectiveTenant = $this->container->make(TenantResolver::class)->current();
            } catch (Throwable) {
                $effectiveTenant = null;
            }
        }

        if (($this->tenancyOptions->enabled || $this->tenancyOptions->rls) && ($effectiveTenant === null || $effectiveTenant === '')) {
            throw new TenancyMisconfiguredException('Purging a drive under strict tenancy or RLS requires a verified tenant context.');
        }

        return $effectiveTenant;
    }

    /**
     * @template T
     *
     * @param  Closure(): T $callback
     * @return T
     */
    private function withTenantContext(int|string|null $tenant, Closure $callback): mixed
    {
        if ($tenant === null || (!$this->tenancyOptions->enabled && !$this->tenancyOptions->rls)) {
            return $callback();
        }

        $previous = null;
        if ($this->tenancyOptions->resolver !== null) {
            try {
                $previous = $this->container->make(TenantResolver::class);
            } catch (Throwable) {
                $previous = null;
            }
        }

        $scoped = new readonly class($tenant, $previous) implements ResolvesOwnerTenant, TenantResolver
        {
            public function __construct(
                private int|string $tenant,
                private mixed $previous,
            ) {}

            public function current(): int|string
            {
                return $this->tenant;
            }

            public function tenantOf(Model $owner): int|string|null
            {
                return $this->previous instanceof ResolvesOwnerTenant
                    ? $this->previous->tenantOf($owner)
                    : $this->tenant;
            }
        };

        $this->container->instance(TenantResolver::class, $scoped);

        try {
            return $callback();
        } finally {
            if ($previous instanceof TenantResolver) {
                $this->container->instance(TenantResolver::class, $previous);
            } else {
                $this->container->forgetInstance(TenantResolver::class);
            }
        }
    }

    private function establishTransactionRls(int|string|null $tenant): void
    {
        if ($tenant === null || $this->database->driver() !== 'pgsql') {
            return;
        }

        $expected = Identity::stringify($tenant);
        $row = $this->database->connection()->selectOne(
            "SELECT pg_catalog.set_config('vaulter.tenant_id', ?, true) AS tid",
            [$expected],
        );

        if (!is_object($row) || ($row->tid ?? null) !== $expected) {
            throw new TenancyMisconfiguredException('Failed to establish PostgreSQL transaction-local tenant context for drive purge.');
        }
    }
}
