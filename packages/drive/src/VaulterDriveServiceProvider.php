<?php

declare(strict_types=1);

namespace Vaulter\Drive;

use Closure;
use Illuminate\Container\Container as LaravelContainer;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Override;
use Packman\Attributes\Api;
use Packman\Foundation\Concerns\RegistersPackageRegistrars;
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
use Vaulter\Drive\Providers\DrivePackageRegistrar;
use Vaulter\Kernel;
use Vaulter\Modules\OffersModules;

/**
 * Vaulter Drive — workspace storage trees, files, uploads, ACL grants, sharing, and change journal.
 */
#[Api(since: '1.0')]
final class VaulterDriveServiceProvider extends ServiceProvider
{
    use OffersModules;
    use RegistersPackageRegistrars {
        RegistersPackageRegistrars::register as protected registerRegistrars;
        RegistersPackageRegistrars::boot as protected bootRegistrars;
    }

    /** @var list<class-string<PackageRegistrar>> */
    protected const array REGISTRARS = [
        DrivePackageRegistrar::class,
    ];

    /** @var array<class-string, array<string, mixed>> */
    private array $capturedHostBindings = [];

    private bool $hostBindingsCaptured = false;

    private ?Closure $wrappedDeletionGuardFactory = null;

    #[Override]
    public function register(): void
    {
        if ($this->moduleProviderRegistered()) {
            return;
        }

        $this->registerTaggedSlotMappings([
            DownloadGuard::class => 'drive',
            UploadInspector::class => 'drive',
        ]);

        $this->preserveHostSpiBindings([
            PermissionDriver::class,
            NodeDeletionGuard::class,
            MultipartUploadPort::class,
            ScanPolicyResolver::class,
            ScanWorkSettings::class,
            BreakGlassPolicy::class,
            BreakGlassAuditSink::class,
        ]);

        $this->registerRegistrars();
    }

    public function boot(): void
    {
        if ($this->moduleProviderBooted()) {
            return;
        }

        $this->bridgeTaggedContentLifecycles();
        $this->restoreHostSpiBindings();
        $this->wrapTaggedNodeDeletionGuards();
        $this->loadTranslationsFrom(__DIR__.'/../resources/lang', 'vaulter-drive');
        $this->bootRegistrars();
        $this->markModuleProviderBooted();
    }

    /** @param array<class-string, string> $slots */
    private function registerTaggedSlotMappings(array $slots): void
    {
        $existing = $this->app->bound('vaulter.host_tagged_slots')
            ? $this->app->make('vaulter.host_tagged_slots')
            : [];

        $this->app->instance('vaulter.host_tagged_slots', array_merge(is_array($existing) ? $existing : [], $slots));
    }

    private function bridgeTaggedContentLifecycles(): void
    {
        $readTags = Closure::bind(
            fn (string $tag): array => $this->tags[$tag] ?? [],
            $this->app,
            LaravelContainer::class,
        );

        $existing = array_fill_keys($readTags('vaulter.content_lifecycles'), true);

        foreach ([NodeContentLifecycle::class, PurgeOnlyContentLifecycle::class] as $tag) {
            foreach ($readTags($tag) as $abstract) {
                if (! is_string($abstract) || $abstract === '' || isset($existing[$abstract])) {
                    continue;
                }

                $this->app->tag([$abstract], 'vaulter.content_lifecycles');
                $existing[$abstract] = true;
            }
        }
    }

    private function wrapTaggedNodeDeletionGuards(): void
    {
        $bindings = $this->app->getBindings();
        $contract = NodeDeletionGuard::class;

        if ($this->wrappedDeletionGuardFactory !== null && ($bindings[$contract]['concrete'] ?? null) === $this->wrappedDeletionGuardFactory) {
            return;
        }

        $hasInstance = Closure::bind(
            fn (string $abstract): bool => array_key_exists($abstract, $this->instances),
            $this->app,
            LaravelContainer::class,
        );
        $readInstance = Closure::bind(
            fn (string $abstract): mixed => $this->instances[$abstract] ?? null,
            $this->app,
            LaravelContainer::class,
        );
        $isScopedCheck = Closure::bind(
            fn (string $abstract): bool => in_array($abstract, $this->scopedInstances, true),
            $this->app,
            LaravelContainer::class,
        );

        $hasBinding = isset($bindings[$contract]);
        $hasDirectInstance = ! $hasBinding && $hasInstance($contract);

        if (! $hasBinding && ! $hasDirectInstance && ! $this->app->isAlias($contract)) {
            return;
        }

        $isScoped = $hasBinding && $isScopedCheck($contract);
        $isShared = $hasBinding ? $bindings[$contract]['shared'] : true;
        $previousConcrete = $hasBinding ? $bindings[$contract]['concrete'] : null;
        $cachedSharedInstance = $hasBinding && $isShared && $hasInstance($contract)
            ? $readInstance($contract)
            : null;
        $directInstance = $hasDirectInstance ? $readInstance($contract) : null;
        $aliasTarget = (! $hasBinding && ! $hasDirectInstance && $this->app->isAlias($contract))
            ? $this->app->getAlias($contract)
            : null;

        $factory = static function (Application $app) use (
            $previousConcrete,
            $cachedSharedInstance,
            $directInstance,
            $aliasTarget,
        ): NodeDeletionGuard {
            $base = match (true) {
                $directInstance instanceof NodeDeletionGuard => $directInstance,
                $cachedSharedInstance instanceof NodeDeletionGuard => $cachedSharedInstance,
                $previousConcrete instanceof Closure => $previousConcrete($app, []),
                $aliasTarget !== null => $app->make($aliasTarget),
                default => null,
            };

            $baseGuard = $base instanceof NodeDeletionGuard ? $base : null;
            $tagged = [];

            foreach ($app->tagged(NodeDeletionGuard::class) as $guard) {
                if ($guard instanceof NodeDeletionGuard && $guard !== $baseGuard) {
                    $tagged[] = $guard;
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
            $this->app->scoped($contract, $factory);
        } else {
            $this->app->bind($contract, $factory, $isShared);
        }

        $this->wrappedDeletionGuardFactory = $this->app->getBindings()[$contract]['concrete'] ?? $factory;
    }

    /** @param list<class-string> $contracts */
    private function preserveHostSpiBindings(array $contracts): void
    {
        $capture = function () use ($contracts): void {
            if ($this->hostBindingsCaptured) {
                return;
            }

            $this->hostBindingsCaptured = true;
            $bindings = $this->app->getBindings();
            $hasInstance = Closure::bind(
                fn (string $abstract): bool => array_key_exists($abstract, $this->instances),
                $this->app,
                LaravelContainer::class,
            );
            $readInstance = Closure::bind(
                fn (string $abstract): mixed => $this->instances[$abstract] ?? null,
                $this->app,
                LaravelContainer::class,
            );
            $isScoped = Closure::bind(
                fn (string $abstract): bool => in_array($abstract, $this->scopedInstances, true),
                $this->app,
                LaravelContainer::class,
            );

            foreach ($contracts as $contract) {
                if (isset($bindings[$contract])) {
                    $cached = $bindings[$contract]['shared'] && $hasInstance($contract);
                    $this->capturedHostBindings[$contract] = [
                        'kind' => 'binding',
                        'concrete' => $bindings[$contract]['concrete'],
                        'shared' => $bindings[$contract]['shared'],
                        'scoped' => $isScoped($contract),
                        'hasCachedInstance' => $cached,
                        'cachedInstance' => $cached ? $readInstance($contract) : null,
                    ];
                } elseif ($hasInstance($contract)) {
                    $this->capturedHostBindings[$contract] = [
                        'kind' => 'instance',
                        'instance' => $readInstance($contract),
                    ];
                } elseif ($this->app->isAlias($contract)) {
                    $this->capturedHostBindings[$contract] = [
                        'kind' => 'alias',
                        'aliasTarget' => $this->app->getAlias($contract),
                    ];
                }
            }
        };

        $this->app->beforeResolving(Kernel::class, $capture);
        $this->app->booting(function () use ($capture): void {
            $capture();
            $this->bridgeTaggedContentLifecycles();
            $this->restoreHostSpiBindings();
            $this->wrapTaggedNodeDeletionGuards();
        });
    }

    private function restoreHostSpiBindings(): void
    {
        $writeCachedInstance = Closure::bind(
            function (string $abstract, mixed $value): void {
                $this->instances[$abstract] = $value;
            },
            $this->app,
            LaravelContainer::class,
        );

        foreach ($this->capturedHostBindings as $contract => $entry) {
            $kind = $entry['kind'] ?? null;

            if ($kind === 'binding' && ($entry['concrete'] ?? null) instanceof Closure) {
                if (($entry['scoped'] ?? false) === true) {
                    $this->app->scoped($contract, $entry['concrete']);
                } else {
                    $this->app->bind($contract, $entry['concrete'], ($entry['shared'] ?? false) === true);
                }

                if (($entry['hasCachedInstance'] ?? false) === true) {
                    $writeCachedInstance($contract, $entry['cachedInstance'] ?? null);
                }
            } elseif ($kind === 'instance') {
                $this->app->instance($contract, $entry['instance'] ?? null);
            } elseif ($kind === 'alias' && is_string($entry['aliasTarget'] ?? null)) {
                $this->app->alias($entry['aliasTarget'], $contract);
            }
        }
    }
}
