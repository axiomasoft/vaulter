<?php

declare(strict_types=1);

namespace Vaulter\Sync;

use Illuminate\Support\ServiceProvider;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Sync\Branches\BranchRepository;
use Vaulter\Sync\Branches\BranchRetention;

final class SyncServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(CommandLedger::class, static function ($app): CommandLedger {
            /** @var VaulterDatabase $database */
            $database = $app->make(VaulterDatabase::class);

            return new CommandLedger($database);
        });

        $this->app->singleton(BranchRepository::class, static function ($app): BranchRepository {
            /** @var VaulterDatabase $database */
            $database = $app->make(VaulterDatabase::class);

            return new BranchRepository($database);
        });

        $this->app->singleton(BranchRetention::class, static function ($app): BranchRetention {
            /** @var BranchRepository $branches */
            $branches = $app->make(BranchRepository::class);

            return new BranchRetention($branches);
        });
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadRoutesFrom(__DIR__.'/../routes/sync.php');
    }
}
