<?php

declare(strict_types=1);

namespace Vaulter\Sync;

use Illuminate\Support\ServiceProvider;
use Vaulter\Database\VaulterDatabase;

final class SyncServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(CommandLedger::class, static function ($app): CommandLedger {
            /** @var VaulterDatabase $database */
            $database = $app->make(VaulterDatabase::class);

            return new CommandLedger($database);
        });
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadRoutesFrom(__DIR__.'/../routes/sync.php');
    }
}
