<?php

declare(strict_types=1);

namespace Vaulter\Documents\Providers;

use Illuminate\Contracts\Foundation\Application;
use Override;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Foundation\Contracts\PackageRegistrar;
use Vaulter\Documents\Contracts\AtomicDocumentMutation;
use Vaulter\Documents\Contracts\CollaborationProtocolDriver;
use Vaulter\Documents\Contracts\DocumentExporter;
use Vaulter\Documents\Contracts\DocumentType;
use Vaulter\Documents\Contracts\ExportFilenameResolver;
use Vaulter\Documents\Contracts\RevisionPruneProtection;
use Vaulter\Documents\Contracts\SnapshotWriteHook;
use Vaulter\Documents\DocumentsModule;
use Vaulter\Documents\State\CollaborativeState;
use Vaulter\Laravel\VaulterPluginRegistrar;
use Vaulter\Modules\HostSpiBridge;

/**
 * Registers Packman plugin/extension facets and Vaulter module runtime metadata for {@see DocumentsModule}.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class DocumentsPackageRegistrar implements PackageRegistrar
{
    #[Override]
    public function register(Application $app): void
    {
        $bridge = HostSpiBridge::of($app);
        $bridge->registerTaggedSlots([
            SnapshotWriteHook::class => 'documents',
            RevisionPruneProtection::class => 'documents',
            CollaborationProtocolDriver::class => 'documents',
        ]);
        $bridge->registerTagAliases([
            DocumentType::class => 'vaulter.document_types',
            DocumentExporter::class => 'vaulter.exporters',
        ]);
        $bridge->preserveContracts([
            AtomicDocumentMutation::class,
            CollaborativeState::class,
            ExportFilenameResolver::class,
        ]);

        VaulterPluginRegistrar::register($app, DocumentsModule::class, dirname(__DIR__, 2).'/composer.json');
    }

    #[Override]
    public function boot(Application $app): void
    {
        $bridge = HostSpiBridge::of($app);
        $bridge->bridgeTagAliases($app);
        $bridge->restoreBindings($app);
    }
}
