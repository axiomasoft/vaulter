<?php

declare(strict_types=1);

namespace Vaulter\Sync;

use Illuminate\Contracts\Container\Container;
use Illuminate\Support\ServiceProvider;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Documents\Merge\CommitSnapshotMerge;
use Vaulter\Sync\Branches\BranchRepository;
use Vaulter\Sync\Branches\BranchRetention;
use Vaulter\Sync\Merge\FileMergeOwner;
use Vaulter\Sync\Merge\PlanService;

final class SyncServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(CommandLedger::class, static fn (Container $app): CommandLedger => new CommandLedger(
            $app->make(VaulterDatabase::class),
        ));

        $this->app->scoped(BranchRepository::class, static fn (Container $app): BranchRepository => new BranchRepository(
            $app->make(VaulterDatabase::class),
        ));

        $this->app->scoped(BranchRetention::class, static fn (Container $app): BranchRetention => new BranchRetention(
            $app->make(BranchRepository::class),
        ));

        $this->app->scoped(PlanService::class, static fn (Container $app): PlanService => new PlanService(
            $app->make(VaulterDatabase::class),
            $app->make(CommandLedger::class),
        ));

        $this->app->scoped(FileMergeOwner::class, static fn (): FileMergeOwner => new FileMergeOwner);

        $this->app->bindIf(CommitSnapshotMerge::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadRoutesFrom(__DIR__.'/../routes/sync.php');
    }
}
