<?php

declare(strict_types=1);

namespace Vaulter\Drive\Providers;

use Closure;
use Illuminate\Container\Container as LaravelContainer;
use Illuminate\Contracts\Foundation\Application;
use Override;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Foundation\Contracts\PackageRegistrar;
use Vaulter\Drive\Contracts\Access\BreakGlassAuditSink;
use Vaulter\Drive\Contracts\Access\BreakGlassPolicy;
use Vaulter\Drive\Contracts\Access\PermissionDriver;
use Vaulter\Drive\Contracts\Content\ScanPolicyResolver;
use Vaulter\Drive\Contracts\Content\ScanWorkSettings;
use Vaulter\Drive\Contracts\Deletion\DriveContext as DeletionDriveContext;
use Vaulter\Drive\Contracts\Deletion\NodeDeletionGuard;
use Vaulter\Drive\Contracts\DownloadGuard;
use Vaulter\Drive\Contracts\NodeContentLifecycle;
use Vaulter\Drive\Contracts\PurgeOnlyContentLifecycle;
use Vaulter\Drive\Contracts\Uploads\MultipartUploadPort;
use Vaulter\Drive\Contracts\Uploads\UploadInspector;
use Vaulter\Drive\DriveModule;
use Vaulter\Laravel\VaulterPluginRegistrar;
use Vaulter\Modules\HostSpiBridge;

/**
 * Registers Packman plugin/extension facets and Vaulter module runtime metadata for {@see DriveModule}.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class DrivePackageRegistrar implements PackageRegistrar
{
    #[Override]
    public function register(Application $app): void
    {
        $bridge = HostSpiBridge::of($app);
        $bridge->registerTaggedSlots([
            DownloadGuard::class => 'drive',
            UploadInspector::class => 'drive',
        ]);
        $bridge->registerTagAliases([
            NodeContentLifecycle::class => 'vaulter.content_lifecycles',
            PurgeOnlyContentLifecycle::class => 'vaulter.content_lifecycles',
        ]);
        $bridge->preserveContracts([
            PermissionDriver::class,
            NodeDeletionGuard::class,
            MultipartUploadPort::class,
            ScanPolicyResolver::class,
            ScanWorkSettings::class,
            BreakGlassPolicy::class,
            BreakGlassAuditSink::class,
        ]);
        $bridge->afterRestore(static function (Application $scope) use ($bridge): void {
            self::wrapTaggedNodeDeletionGuards($scope, $bridge);
        });

        VaulterPluginRegistrar::register($app, DriveModule::class, dirname(__DIR__, 2).'/composer.json');
    }

    #[Override]
    public function boot(Application $app): void
    {
        $bridge = HostSpiBridge::of($app);
        $bridge->bridgeTagAliases($app);
        $bridge->restoreBindings($app);
    }

    private static function wrapTaggedNodeDeletionGuards(Application $app, HostSpiBridge $bridge): void
    {
        if (!$app instanceof LaravelContainer) {
            return;
        }

        $contract = NodeDeletionGuard::class;
        if ($bridge->isWrapped($app, $contract)) {
            return;
        }

        $snapshot = HostSpiBridge::inspectBinding($app, $contract);
        if ($snapshot === null) {
            return;
        }

        $isScoped = $snapshot['kind'] === 'binding' && $snapshot['scoped'];
        $isShared = $snapshot['kind'] === 'binding' ? $snapshot['shared'] : true;
        $previousConcrete = $snapshot['kind'] === 'binding' ? $snapshot['concrete'] : null;
        $cachedSharedInstance = $snapshot['kind'] === 'binding' && $snapshot['hasCachedInstance']
            ? $snapshot['cachedInstance']
            : null;
        $directInstance = $snapshot['kind'] === 'instance' ? $snapshot['instance'] : null;
        $aliasTarget = $snapshot['kind'] === 'alias' ? $snapshot['aliasTarget'] : null;

        $factory = static function (Application $scope) use (
            $previousConcrete,
            $cachedSharedInstance,
            $directInstance,
            $aliasTarget,
        ): NodeDeletionGuard {
            $base = match (true) {
                $directInstance instanceof NodeDeletionGuard => $directInstance,
                $cachedSharedInstance instanceof NodeDeletionGuard => $cachedSharedInstance,
                $previousConcrete instanceof Closure && $scope instanceof LaravelContainer => $previousConcrete($scope, []),
                $aliasTarget !== null => $scope->make($aliasTarget),
                default => null,
            };

            $baseGuard = $base instanceof NodeDeletionGuard ? $base : null;
            $tagged = [];

            if ($scope instanceof LaravelContainer) {
                foreach ($scope->tagged(NodeDeletionGuard::class) as $guard) {
                    if ($guard instanceof NodeDeletionGuard && $guard !== $baseGuard) {
                        $tagged[] = $guard;
                    }
                }
            }

            if ($tagged === [] && $baseGuard !== null) {
                return $baseGuard;
            }

            return new readonly class($baseGuard, $tagged) implements NodeDeletionGuard
            {
                /** @param list<NodeDeletionGuard> $guards */
                public function __construct(
                    private ?NodeDeletionGuard $base,
                    private array $guards,
                ) {}

                public function assertCanDelete(DeletionDriveContext $context): void
                {
                    $this->base?->assertCanDelete($context);

                    foreach ($this->guards as $guard) {
                        $guard->assertCanDelete($context);
                    }
                }
            };
        };

        if ($isScoped) {
            $app->scoped($contract, $factory);
        } else {
            $app->bind($contract, $factory, $isShared);
        }

        $installedBinding = $app->getBindings()[$contract] ?? null;
        $installed = is_array($installedBinding) ? ($installedBinding['concrete'] ?? null) : null;
        if ($installed instanceof Closure) {
            /** @var Closure(LaravelContainer, array<int|string, mixed>): mixed $installed */
            $bridge->recordWrappedConcrete($contract, $installed);
        }
    }
}
