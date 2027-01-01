<?php

declare(strict_types=1);

namespace Vaulter\Drive\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Packman\Attributes\Internal;
use Throwable;
use Vaulter\Console\Concerns\OpensWriteScope;
use Vaulter\Contracts\Observability\MetricsRecorder;
use Vaulter\Drive\Actions\Trash\PurgeNodeAction;
use Vaulter\Drive\Configuration\DriveOptions;
use Vaulter\Drive\Exceptions\Nodes\NodeDeletionBlockedException as LegacyDeletionBlocked;
use Vaulter\Drive\Exceptions\Security\NodeDeletionBlockedException;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Drive\Profiles\ProfileRegistry;
use Vaulter\Drive\Repositories\NodeReadRepository;
use Vaulter\Exceptions\Contracts\ProblemException;
use Vaulter\Modules\ModuleId;
use Vaulter\Operations\OperationRunner;
use Vaulter\Operations\OperationSpec;
use Vaulter\Support\Identity;
use Vaulter\Tenancy\Tenancy;

#[Internal]
final class PurgeTrashCommand extends Command
{
    use OpensWriteScope;

    protected $signature = 'vaulter:trash:purge {--days= : Override the retention window}';

    protected $description = 'Permanently delete trashed nodes whose retention window has elapsed.';

    public function __construct(
        private readonly ProfileRegistry $profiles,
    ) {
        parent::__construct();
    }

    public function handle(
        NodeReadRepository $nodes,
        PurgeNodeAction $purge,
        MetricsRecorder $metrics,
        OperationRunner $runner,
        DriveOptions $driveOptions,
    ): int {
        return Tenancy::without(fn (): int => $this->runMaintenance($nodes, $purge, $metrics, $runner, $driveOptions));
    }

    private function runMaintenance(
        NodeReadRepository $nodes,
        PurgeNodeAction $purge,
        MetricsRecorder $metrics,
        OperationRunner $runner,
        DriveOptions $driveOptions,
    ): int {
        $purgedRoots = 0;
        $purgedNodeCount = 0;
        $skipped = 0;
        $failed = false;
        $metrics->timing(name: 'vaulter_purge_duration_seconds', operation: function () use (
            $nodes, $purge, $metrics, $runner, $driveOptions, &$purgedRoots, &$purgedNodeCount, &$skipped, &$failed,
        ): void {
            $override = self::retentionOverride($this->option('days'));
            $minimumDays = $driveOptions->trash->retentionDays;
            if ($override === null) {
                foreach ($this->profiles->all() as $profile) {
                    $minimumDays = min($minimumDays, $profile->getTrashRetentionDays() ?? $minimumDays);
                }
            }
            // Drop trashed_at ordering so the ID cursor cannot skip older or newer roots.
            $candidates = $nodes->trashedBefore(Carbon::now()->subDays($override ?? $minimumDays))
                ->reorder()->lazyById(200);
            foreach ($candidates as $node) {
                $context = null;
                try {
                    $drive = $node->storage()->first();
                    if ($drive === null) {
                        continue;
                    }
                    $context = DriveContext::system(drive: $drive, reason: 'retention');
                    $days = $override ?? $this->profiles->get($drive->profile)->getTrashRetentionDays() ?? $driveOptions->trash->retentionDays;
                    $threshold = Carbon::now()->subDays($days);
                    // Each root is one root operation `drive.trash.purge`: the documents drain runs before its
                    // transaction, and a root that stays refused (document_state_pending) rolls back only itself.
                    $purged = $runner->write(
                        new OperationSpec('drive.trash.purge', new ModuleId('drive')),
                        $context->operation,
                        fn (): int => $purge->purgeExpired($context, $node, $threshold),
                    );
                    if ($purged > 0) {
                        $purgedRoots++;
                        $purgedNodeCount += $purged;
                        $metrics->histogram(name: 'vaulter_purge_batch_nodes', value: $purged);
                    }
                } catch (NodeDeletionBlockedException|LegacyDeletionBlocked $exception) {
                    $skipped++;
                    Log::info('Vaulter retention skipped a held trash root.', [
                        'root_id' => $node->id,
                        'code' => $exception->problemCode(),
                    ]);
                } catch (Throwable $exception) {
                    $failed = true;
                    $skipped++;
                    Log::error('Vaulter retention purge root failed.', [
                        'root_id' => $node->id,
                        'correlation_id' => $context?->correlationId,
                        'code' => $exception instanceof ProblemException ? $exception->problemCode() : 'unexpected_failure',
                    ]);
                    $this->error('Purge failed for trash root '.Identity::stringify($node->id).'.');
                }
            }
        });
        if ($purgedNodeCount > 0) {
            $metrics->counter(name: 'vaulter_purge_nodes_total', amount: $purgedNodeCount);
        }
        if ($purgedRoots > 0) {
            $metrics->counter(name: 'vaulter_purge_roots_total', amount: $purgedRoots, labels: ['outcome' => 'purged']);
        }
        if ($skipped > 0) {
            $metrics->counter(name: 'vaulter_purge_roots_total', amount: $skipped, labels: ['outcome' => 'skipped']);
        }
        $this->info(sprintf('Purged %d trashed subtree%s.', $purgedRoots, $purgedRoots === 1 ? '' : 's').($skipped > 0 ? sprintf(' Skipped %d.', $skipped) : ''));

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /** Artisan::call can supply integer options; CLI input supplies strings. */
    private static function retentionOverride(mixed $value): ?int
    {
        return (is_string($value) || is_int($value)) && is_numeric($value) ? max((int) $value, 0) : null;
    }
}
