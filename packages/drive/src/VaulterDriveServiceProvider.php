<?php

declare(strict_types=1);

namespace Vaulter\Drive;

use Closure;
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

    /** @var array<class-string, array{instance: ?object, binding: ?array{concrete: Closure, shared: bool}}> */
    private array $capturedHostBindings = [];

    private bool $hostBindingsCaptured = false;

    private bool $deletionGuardsWrapped = false;

    #[Override]
    public function register(): void
    {
        if ($this->moduleProviderRegistered()) {
            return;
        }

        $this->registerTaggedSlotMappings([
            DownloadGuard::class => 'drive',
            UploadInspector::class => 'drive',
            PermissionDriver::class => 'drive',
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
        $existing = [];

        foreach ($this->app->tagged('vaulter.content_lifecycles') as $item) {
            if (is_object($item)) {
                $existing[spl_object_id($item)] = true;
            }
        }

        $seq = 0;

        foreach ([NodeContentLifecycle::class, PurgeOnlyContentLifecycle::class] as $tag) {
            foreach ($this->app->tagged($tag) as $lifecycle) {
                if (! $lifecycle instanceof NodeContentLifecycle || isset($existing[spl_object_id($lifecycle)])) {
                    continue;
                }

                $abstract = 'vaulter.drive.bridged_lifecycle.'.(++$seq).'.'.spl_object_id($lifecycle);
                $this->app->instance($abstract, $lifecycle);
                $this->app->tag([$abstract], 'vaulter.content_lifecycles');
                $existing[spl_object_id($lifecycle)] = true;
            }
        }
    }

    private function wrapTaggedNodeDeletionGuards(): void
    {
        if ($this->deletionGuardsWrapped || isset($this->capturedHostBindings[NodeDeletionGuard::class])) {
            return;
        }

        $tagged = [];

        foreach ($this->app->tagged(NodeDeletionGuard::class) as $guard) {
            if ($guard instanceof NodeDeletionGuard) {
                $tagged[] = $guard;
            }
        }

        if ($tagged === []) {
            return;
        }

        $this->deletionGuardsWrapped = true;
        $previous = $this->app->getBindings()[NodeDeletionGuard::class]['concrete'] ?? null;

        $this->app->scoped(NodeDeletionGuard::class, static function (Application $app) use ($previous, $tagged): NodeDeletionGuard {
            $base = $previous !== null ? $previous($app, []) : null;

            return new readonly class($base instanceof NodeDeletionGuard ? $base : null, $tagged) implements NodeDeletionGuard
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
        });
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

            foreach ($contracts as $contract) {
                if ($this->app->resolved($contract)) {
                    $this->capturedHostBindings[$contract] = ['instance' => $this->app->make($contract), 'binding' => null];
                } elseif (isset($bindings[$contract])) {
                    $this->capturedHostBindings[$contract] = ['instance' => null, 'binding' => $bindings[$contract]];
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
        foreach ($this->capturedHostBindings as $contract => $entry) {
            if ($entry['instance'] !== null) {
                $this->app->instance($contract, $entry['instance']);
            } elseif ($entry['binding'] !== null) {
                $this->app->bind($contract, $entry['binding']['concrete'], $entry['binding']['shared']);
            }
        }
    }
}
