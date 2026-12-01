<?php

declare(strict_types=1);

namespace Vaulter\Documents;

use Closure;
use Illuminate\Support\ServiceProvider;
use Override;
use Packman\Attributes\Api;
use Packman\Foundation\Concerns\RegistersPackageRegistrars;
use Packman\Foundation\Contracts\PackageRegistrar;
use Vaulter\Documents\Contracts\AtomicDocumentMutation;
use Vaulter\Documents\Contracts\CollaborationProtocolDriver;
use Vaulter\Documents\Contracts\DocumentExporter;
use Vaulter\Documents\Contracts\DocumentType;
use Vaulter\Documents\Contracts\ExportFilenameResolver;
use Vaulter\Documents\Contracts\RevisionPruneProtection;
use Vaulter\Documents\Contracts\SnapshotWriteHook;
use Vaulter\Documents\Providers\DocumentsPackageRegistrar;
use Vaulter\Documents\State\CollaborativeState;
use Vaulter\Kernel;
use Vaulter\Modules\OffersModules;

/**
 * Vaulter Documents — collaborative document aggregates, revisions, comments, and exports.
 */
#[Api(since: '1.0')]
final class VaulterDocumentsServiceProvider extends ServiceProvider
{
    use OffersModules;
    use RegistersPackageRegistrars {
        RegistersPackageRegistrars::register as protected registerRegistrars;
        RegistersPackageRegistrars::boot as protected bootRegistrars;
    }

    /** @var list<class-string<PackageRegistrar>> */
    protected const array REGISTRARS = [
        DocumentsPackageRegistrar::class,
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

        $this->registerTaggedSlotMappings([
            SnapshotWriteHook::class => 'documents',
            RevisionPruneProtection::class => 'documents',
            CollaborationProtocolDriver::class => 'documents',
            DocumentType::class => 'documents',
            DocumentExporter::class => 'documents',
        ]);

        $this->preserveHostSpiBindings([
            AtomicDocumentMutation::class,
            CollaborativeState::class,
            ExportFilenameResolver::class,
        ]);

        $this->registerRegistrars();
    }

    public function boot(): void
    {
        if ($this->moduleProviderBooted()) {
            return;
        }

        $this->restoreHostSpiBindings();
        $this->loadTranslationsFrom(__DIR__.'/../resources/lang', 'vaulter-documents');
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
            $this->restoreHostSpiBindings();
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
