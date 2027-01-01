<?php

declare(strict_types=1);

namespace Vaulter\Drive\Console;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Packman\Attributes\Internal;
use Vaulter\Console\Concerns\OpensWriteScope;
use Vaulter\Drive\Actions\Drives\RecomputeNameKeysAction;
use Vaulter\Drive\Configuration\DriveOptions;
use Vaulter\Drive\Enums\DriveStatus;
use Vaulter\Tenancy\Tenancy;

#[Internal]
final class RecomputeNameKeysCommand extends Command
{
    use OpensWriteScope;

    protected $signature = 'vaulter:drives:recompute-name-keys {--drive=* : Only these drive ids} {--dry-run : Report changes without writing}';

    protected $description = 'Recompute node name keys and report live sibling collisions.';

    public function handle(RecomputeNameKeysAction $recompute, DriveOptions $config): int
    {
        $only = $this->option('drive');
        $dryRun = $this->option('dry-run');
        $failed = false;
        /** @var list<int|string> $ids */
        $ids = Tenancy::without(fn (): array => $config->model('drive')::query()
            ->where('status', '!=', DriveStatus::Deleting->value)
            ->when($only !== [], static fn (Builder $query): Builder => $query->whereKey($only))
            ->orderBy('id')->pluck('id')->all());

        foreach ($ids as $id) {
            $report = Tenancy::without(fn (): array => $recompute->execute($id, $dryRun));
            foreach ($report['collisions'] as $collision) {
                $this->error(sprintf('Collision in drive %s, parent %s, nodes %s and %s.', $id, $collision['parent'], $collision['first'], $collision['second']));
            }
            if ($report['collisions'] !== []) {
                $failed = true;
                $this->warn("Skipped drive {$id}. Resolve collisions and rerun.");

                continue;
            }
            $this->info(sprintf('Drive %s: %d name keys %s.', $id, $report['changed'], $dryRun ? 'would change (dry run)' : 'updated'));
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
