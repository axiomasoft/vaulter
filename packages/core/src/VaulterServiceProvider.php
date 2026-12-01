<?php

declare(strict_types=1);

namespace Vaulter;

use Closure;
use Illuminate\Container\Container as LaravelContainer;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Override;
use Packman\Attributes\Api;
use Packman\Foundation\Concerns\RegistersPackageRegistrars;
use Packman\Foundation\Contracts\PackageRegistrar;
use Vaulter\Contracts\Modules\PluginActivationResolver;
use Vaulter\Contracts\Observability\MetricsRecorder;
use Vaulter\Contracts\Observability\TraceRecorder;
use Vaulter\Contracts\Security\ProductionInvariant;
use Vaulter\Contracts\Tenancy\ResolvesOwnerTenant;
use Vaulter\Contracts\Tenancy\TenantResolver;
use Vaulter\Modules\CompiledModules;
use Vaulter\Modules\InvalidModuleGraph;
use Vaulter\Modules\OffersModules;
use Vaulter\Modules\SlotContribution;
use Vaulter\Providers\CoreKernelRegistrar;
use Vaulter\Security\ProductionInvariants;

/**
 * The core provider offers {@see CoreModule} and delegates runtime wiring to {@see CoreKernelRegistrar}.
 */
#[Api(since: '1.0')]
final class VaulterServiceProvider extends ServiceProvider
{
    use OffersModules;
    use RegistersPackageRegistrars {
        RegistersPackageRegistrars::register as protected registerRegistrars;
        RegistersPackageRegistrars::boot as protected bootRegistrars;
    }

    /** @var list<class-string<PackageRegistrar>> */
    protected const array REGISTRARS = [
        CoreKernelRegistrar::class,
    ];

    /** @var array<class-string, array<string, mixed>> */
    private array $capturedHostBindings = [];

    private bool $hostBindingsCaptured = false;

    #[Override]
    public function register(): void
    {
        if ($this->moduleProviderRegistered()) {
            return;
        }

        if (! $this->app->bound('vaulter.host_tagged_slots')) {
            $this->app->instance('vaulter.host_tagged_slots', [
                ProductionInvariant::class => 'core',
            ]);
        }

        $contracts = [
            PluginActivationResolver::class,
            TenantResolver::class,
            ResolvesOwnerTenant::class,
            MetricsRecorder::class,
            TraceRecorder::class,
        ];

        $this->app->booting(function () use ($contracts): void {
            $this->captureHostSpiBindings($contracts);
        });

        $this->offerModule(CoreModule::class);
        $this->registerRegistrars();

        $this->app->booting(function (): void {
            $this->restoreHostSpiBindings();
            $this->bridgeHostTaggedSlotContributions();
        });
    }

    public function boot(): void
    {
        if ($this->moduleProviderBooted()) {
            return;
        }

        $this->restoreHostSpiBindings();
        $this->loadTranslationsFrom(__DIR__.'/../resources/lang', 'vaulter');
        $this->bootRegistrars();
        $this->app->make(CoreKernelRegistrar::class)->bootWithPublisher(
            $this->app,
            function (array $paths, string $tag): void {
                $this->publishes($paths, $tag);
            },
        );
        $this->markModuleProviderBooted();
    }

    /** @param list<class-string> $contracts */
    private function captureHostSpiBindings(array $contracts): void
    {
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

    private function bridgeHostTaggedSlotContributions(): void
    {
        if (! $this->app->bound(CompiledModules::class)) {
            return;
        }

        $compiled = $this->app->make(CompiledModules::class);
        $slotMap = $this->app->bound('vaulter.host_tagged_slots')
            ? $this->app->make('vaulter.host_tagged_slots')
            : [];

        if (! is_array($slotMap) || $slotMap === []) {
            return;
        }

        $readTaggedAbstracts = Closure::bind(
            fn (string $tag): array => $this->tags[$tag] ?? [],
            $this->app,
            LaravelContainer::class,
        );

        $contributions = $compiled->contributions;
        $added = false;
        $seq = 0;

        foreach ($slotMap as $slot => $moduleId) {
            if (! is_string($slot) || ! is_string($moduleId) || ! $compiled->isActive($moduleId)) {
                continue;
            }

            $existingBuiltIns = [];

            foreach ($contributions[$slot] ?? [] as $existing) {
                $existingBuiltIns[$existing->implementation] = true;
            }

            foreach ($readTaggedAbstracts($slot) as $abstract) {
                if (! is_string($abstract) || $abstract === '' || isset($existingBuiltIns[$abstract])) {
                    continue;
                }

                $contributions[$slot][] = new SlotContribution(
                    slot: $slot,
                    id: $moduleId.'.host-tagged.'.(++$seq),
                    module: $moduleId,
                    implementation: $abstract,
                );
                $added = true;
            }
        }

        if (! $added) {
            return;
        }

        $enriched = new CompiledModules(
            modules: $compiled->modules,
            capabilities: $compiled->capabilities,
            providers: $compiled->providers,
            slots: $compiled->slots,
            contributions: $contributions,
            configs: $compiled->configs,
            routes: $compiled->routes,
            translations: $compiled->translations,
            commands: $compiled->commands,
            listeners: $compiled->listeners,
            schedules: $compiled->schedules,
            routeMiddleware: $compiled->routeMiddleware,
            bindings: $compiled->bindings,
            events: $compiled->events,
            problems: $compiled->problems,
            operations: $compiled->operations,
            schemaPaths: $compiled->schemaPaths,
            fingerprint: $compiled->fingerprint,
        );

        $this->app->instance(CompiledModules::class, $enriched);
        $this->app->forgetInstance(Kernel::class);
        $this->app->forgetInstance(ProductionInvariants::class);
        $this->app->scoped(Kernel::class, static function (Application $scope): Kernel {
            $kernel = new Kernel($scope);

            if ($scope->bound(CompiledModules::class)) {
                $kernel->seal($scope->make(CompiledModules::class));
            } elseif ($scope->bound(InvalidModuleGraph::class)) {
                $kernel->seal($scope->make(InvalidModuleGraph::class));
            }

            return $kernel;
        });
    }
}
