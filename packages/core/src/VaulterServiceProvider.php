<?php

declare(strict_types=1);

namespace Vaulter;

use Closure;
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

    /** @var array<class-string, array{instance: ?object, binding: ?array{concrete: Closure, shared: bool}}> */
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

        foreach ($contracts as $contract) {
            if ($this->app->resolved($contract)) {
                $this->capturedHostBindings[$contract] = ['instance' => $this->app->make($contract), 'binding' => null];
            } elseif (isset($bindings[$contract])) {
                $this->capturedHostBindings[$contract] = ['instance' => null, 'binding' => $bindings[$contract]];
            }
        }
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

        $contributions = $compiled->contributions;
        $added = false;
        $seq = 0;

        foreach ($slotMap as $slot => $moduleId) {
            if (! is_string($slot) || ! is_string($moduleId) || ! $compiled->isActive($moduleId)) {
                continue;
            }

            $existingClasses = [];

            foreach ($contributions[$slot] ?? [] as $existing) {
                $existingClasses[$existing->implementation] = true;
            }

            foreach ($this->app->tagged($slot) as $item) {
                if (! is_object($item) || ! $item instanceof $slot) {
                    continue;
                }

                $class = $item::class;

                if (isset($existingClasses[$class])) {
                    continue;
                }

                if (! $this->app->bound($class)) {
                    $this->app->instance($class, $item);
                }

                $priority = method_exists($item, 'priority') && is_int($p = $item->priority()) ? $p : 0;
                $key = method_exists($item, 'key') && is_string($k = $item->key()) ? $k : null;

                $contributions[$slot][] = new SlotContribution(
                    slot: $slot,
                    id: $moduleId.'.host-tagged.'.(++$seq),
                    module: $moduleId,
                    implementation: $class,
                    priority: $priority,
                    key: $key,
                );
                $existingClasses[$class] = true;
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
        $this->app->forgetScopedInstances();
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
