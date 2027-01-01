<?php

declare(strict_types=1);

namespace Vaulter\Drive\Providers;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Support\Facades\Gate;
use Packman\Attributes\Internal;
use Vaulter\Drive\Access\Drivers\SpatieMembershipCache;
use Vaulter\Drive\Access\OperationGuard;
use Vaulter\Drive\Access\PermissionDriverManager;
use Vaulter\Drive\Configuration\AccessOptions;
use Vaulter\Drive\Configuration\DriveOptions;
use Vaulter\Drive\Contracts\Access\PermissionDriver;
use Vaulter\Drive\Models\Node;
use Vaulter\Drive\Policies\NodePolicy;
use Vaulter\Modules\ModuleBindings;

/** Drive access, declared by DriveModule: permission drivers, the operation guard and the node policy. */
#[Internal]
final class AccessRegistrar implements ModuleBindings
{
    public function register(Application $app): void
    {
        $app->bind(OperationGuard::class);
        $app->scoped(SpatieMembershipCache::class);

        $app->scoped(
            PermissionDriverManager::class,
            static fn (Application $app): PermissionDriverManager => new PermissionDriverManager(
                accessOptions: $app->make(AccessOptions::class),
                container: $app,
                isProduction: $app->environment('production'),
            ),
        );

        $app->bind(
            PermissionDriver::class,
            static fn (Application $app): PermissionDriver => $app->make(PermissionDriverManager::class)->driver(),
        );
    }

    public function boot(Application $app): void
    {
        $events = $app->make(Dispatcher::class);
        // Rollbacks, including savepoint rollbacks, undo writes without a new pivot query.
        $events->listen(TransactionRolledBack::class, static function () use ($app): void {
            if ($app->resolved(SpatieMembershipCache::class)) {
                $app->make(SpatieMembershipCache::class)->clear();
            }
        });

        // Spatie's mutation events are optional. A pivot write must also evict
        // cached memberships when a host uses the default event configuration.
        $events->listen(QueryExecuted::class, static function (QueryExecuted $event) use ($app): void {
            if (!$app->resolved(SpatieMembershipCache::class) || preg_match('/^\s*(insert|delete|update|replace|truncate)\b/i', $event->sql) !== 1) {
                return;
            }
            $tables = $app->make(Repository::class)->get('permission.table_names', []);
            foreach (is_array($tables) ? $tables : [] as $table) {
                if (is_string($table) && str_contains($event->sql, $table)) {
                    $app->make(SpatieMembershipCache::class)->clear();

                    return;
                }
            }
        });

        $raw = $app->bound(Repository::class) ? $app->make(Repository::class)->get('vaulter-drive', []) : [];
        $nodeModel = DriveOptions::fromArray(is_array($raw) ? $raw : [], 'vaulter-drive')->models->node;
        Gate::policy($nodeModel, NodePolicy::class);

        // Cover the base model too, so a host that route-binds the base Node (not a
        // subclass) still hits the policy.
        if ($nodeModel !== Node::class) {
            Gate::policy(Node::class, NodePolicy::class);
        }
    }
}
