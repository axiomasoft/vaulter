<?php

declare(strict_types=1);

use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Foundation\Application;
use Vaulter\Configuration\ConfigNormalizer;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Drive\Contracts\DriveHandleFactory as DriveHandleFactoryContract;
use Vaulter\Drive\DriveModule;
use Vaulter\Drive\DriveProvisioner;
use Vaulter\Drive\Models\Uploads\UploadPart;
use Vaulter\Drive\Models\Uploads\UploadSession;
use Vaulter\Drive\Providers\BindingsRegistrar;
use Vaulter\Drive\Uploads\UploadSessionManager;
use Vaulter\Events\EventRecorder;
use Vaulter\Media\Contracts\Cas\StorageDriver;
use Vaulter\Modules\ModuleApplier;
use Vaulter\Modules\ModuleCatalog;
use Vaulter\Modules\ModuleDeclarations;

/** What the module kernel does with the drive module's config declaration. */
function applyDriveConfig(Application $app): void
{
    $module = ModuleDeclarations::buildOffered(DriveModule::class, app(ModuleCatalog::class)->pluginSpec(DriveModule::class));
    $applier = new ModuleApplier($app);
    foreach ($module->configs() as $root => $file) {
        $applier->config($root, $file);
    }
    $applier->normalizeConfig();
}

it('fills upload model defaults during normalization without replacing host overrides', function (): void {
    $app = new Application;
    Container::setInstance($this->app);
    $config = new Repository([
        'vaulter-drive' => ['models' => ['upload_session' => 'Host\\UploadSession', 'node' => 'Host\\Node']],
    ]);
    $app->instance('config', $config);
    $app->singleton(ConfigNormalizer::class);

    // The module kernel merges the drive module's config and runs the shared normalizer once the graph is sealed.
    applyDriveConfig($app);

    expect($config->get('vaulter-drive.models.upload_session'))->toBe('Host\\UploadSession')
        ->and($config->get('vaulter-drive.models.upload_part'))->toBe(UploadPart::class)
        ->and($config->get('vaulter-drive.models.node'))->toBe('Host\\Node');
});

it('preserves singleton service lifetimes in a fresh container', function (): void {
    $app = new Application;
    Container::setInstance($this->app);
    $config = new Repository;
    $app->instance('config', $config);
    $app->instance(VaulterDatabase::class, $this->app->make(VaulterDatabase::class));
    $app->instance(EventRecorder::class, $this->app->make(EventRecorder::class));
    $app->instance(StorageDriver::class, $this->app->make(StorageDriver::class));
    $app->singleton(ConfigNormalizer::class);

    applyDriveConfig($app);
    (new BindingsRegistrar)->register($app);

    $provisioner = $app->make(DriveProvisioner::class);
    $uploads = $app->make(UploadSessionManager::class);

    // The drive handle factory is the drive module's capability (DriveModule::provides), not the registrar's binding.
    expect($app->bound(DriveHandleFactoryContract::class))->toBeFalse()
        ->and($provisioner)->toBeInstanceOf(DriveProvisioner::class)
        ->and($app->make(DriveProvisioner::class))->toBe($provisioner)
        ->and($uploads)->toBeInstanceOf(UploadSessionManager::class)
        ->and($app->make(UploadSessionManager::class))->toBe($uploads)
        ->and($config->get('vaulter-drive.models.upload_session'))->toBe(UploadSession::class)
        ->and($config->get('vaulter-drive.models.upload_part'))->toBe(UploadPart::class);
});

it('composes direct and lazily-resolved tagged NodeDeletionGuards so either vetoes, preserves distinct same-class slot instances without wiping unrelated scoped services, and keeps transient host bindings transient', function (): void {
    $app = new Application($this->app->basePath());
    Container::setInstance($this->app);
    $app->instance('config', new Repository([
        'app' => ['env' => 'testing', 'key' => 'base64:'.base64_encode(str_repeat('a', 32)), 'url' => 'http://localhost'],
        'database' => ['default' => 'sqlite', 'connections' => ['sqlite' => ['driver' => 'sqlite', 'database' => ':memory:']]],
        'cache' => ['default' => 'array', 'stores' => ['array' => ['driver' => 'array']]],
        'filesystems' => ['default' => 'local', 'disks' => ['local' => ['driver' => 'local', 'root' => sys_get_temp_dir()]]],
    ]));
    $app->register(\Illuminate\Events\EventServiceProvider::class);
    $app->register(\Illuminate\Filesystem\FilesystemServiceProvider::class);
    $app->register(\Illuminate\Cache\CacheServiceProvider::class);
    $app->register(\Illuminate\Database\DatabaseServiceProvider::class);
    $app->register(\Illuminate\Routing\RoutingServiceProvider::class);

    // Unrelated scoped service resolved before Vaulter boots must NOT be wiped by slot bridging.
    $app->scoped('host.unrelated.scoped', static fn (): stdClass => new stdClass);
    $unrelatedScopedBefore = $app->make('host.unrelated.scoped');

    // Direct host NodeDeletionGuard bound before VaulterDriveServiceProvider registers.
    $directVeto = false;
    $directCalls = 0;
    $app->scoped(\Vaulter\Drive\Contracts\Deletion\NodeDeletionGuard::class, static function () use (&$directVeto, &$directCalls): \Vaulter\Drive\Contracts\Deletion\NodeDeletionGuard {
        return new class($directVeto, $directCalls) implements \Vaulter\Drive\Contracts\Deletion\NodeDeletionGuard
        {
            public function __construct(private bool &$veto, private int &$calls) {}

            public function assertCanDelete(\Vaulter\Drive\Contracts\Deletion\DriveContext $context): void
            {
                $this->calls++;
                if ($this->veto) {
                    throw new \Vaulter\Drive\Exceptions\Nodes\NodeDeletionBlockedException('direct_host_veto');
                }
            }
        };
    });

    // Two distinct DownloadGuard instances of the EXACT SAME class must both run without class-name deduplication.
    $makeDownloadGuard = static fn (string $label): \Vaulter\Drive\Contracts\DownloadGuard => new readonly class($label) implements \Vaulter\Drive\Contracts\DownloadGuard
    {
        public function __construct(public string $label) {}

        public function check(\Vaulter\Drive\Operations\DriveContext|\Vaulter\Drive\Data\Snapshots\ShareLinkSnapshot $context, \Vaulter\Drive\Data\Snapshots\NodeSnapshot $node, \Vaulter\Drive\Data\Snapshots\FileRevisionSnapshot $revision): void {}
    };
    $guardOne = $makeDownloadGuard('first');
    $guardTwo = $makeDownloadGuard('second');
    expect($guardOne::class)->toBe($guardTwo::class);
    $app->instance('test.download.guard.1', $guardOne);
    $app->instance('test.download.guard.2', $guardTwo);
    $app->tag(['test.download.guard.1', 'test.download.guard.2'], \Vaulter\Drive\Contracts\DownloadGuard::class);

    // Pre-resolved transient host MultipartUploadPort must remain transient after boot.
    $app->bind(\Vaulter\Drive\Contracts\Uploads\MultipartUploadPort::class, static fn (): \Vaulter\Drive\Contracts\Uploads\MultipartUploadPort => new class implements \Vaulter\Drive\Contracts\Uploads\MultipartUploadPort
    {
        public function enabled(?string $disk): bool
        {
            return false;
        }

        public function initiate(?string $disk, string $key): string
        {
            return 'u';
        }

        public function presignPart(?string $disk, string $key, string $uploadId, int $part, int $size, DateTimeInterface $expires): string
        {
            return 'https://example.test';
        }

        public function complete(?string $disk, string $key, string $uploadId, int $total, int $partSize): array
        {
            return ['version' => '1', 'etag' => 'e'];
        }

        public function open(?string $disk, string $key, array $identity): mixed
        {
            return null;
        }

        public function discard(?string $disk, string $key, ?string $uploadId, ?array $identity): void {}
    });
    $preResolvedUploadPort = $app->make(\Vaulter\Drive\Contracts\Uploads\MultipartUploadPort::class);

    $app->register(\Vaulter\VaulterServiceProvider::class);
    $app->register(\Vaulter\Media\VaulterMediaServiceProvider::class);
    $app->register(\Vaulter\Drive\VaulterDriveServiceProvider::class);
    $app->boot();

    // Tag a second NodeDeletionGuard AFTER boot to prove tagged guards are resolved lazily inside the scoped factory.
    $taggedVeto = true;
    $taggedCalls = 0;
    $taggedGuard = new class($taggedVeto, $taggedCalls) implements \Vaulter\Drive\Contracts\Deletion\NodeDeletionGuard
    {
        public function __construct(private bool &$veto, private int &$calls) {}

        public function assertCanDelete(\Vaulter\Drive\Contracts\Deletion\DriveContext $context): void
        {
            $this->calls++;
            if ($this->veto) {
                throw new \Vaulter\Drive\Exceptions\Nodes\NodeDeletionBlockedException('tagged_guard_veto');
            }
        }
    };
    $app->instance('test.deletion.tagged', $taggedGuard);
    $app->tag(['test.deletion.tagged'], \Vaulter\Drive\Contracts\Deletion\NodeDeletionGuard::class);

    $ctx = new \Vaulter\Drive\Contracts\Deletion\DriveContext(tenantId: 't-1', driveId: 'd-1', nodeIds: ['n-1'], operation: 'trash');

    // Tagged guard vetoes even when direct host guard allows.
    expect(fn () => $app->make(\Vaulter\Drive\Contracts\Deletion\NodeDeletionGuard::class)->assertCanDelete($ctx))
        ->toThrow(\Vaulter\Drive\Exceptions\Nodes\NodeDeletionBlockedException::class)
        ->and($directCalls)->toBe(1)
        ->and($taggedCalls)->toBe(1);

    // Direct host guard vetoes when tagged guard allows.
    $taggedVeto = false;
    $directVeto = true;
    $app->forgetInstance(\Vaulter\Drive\Contracts\Deletion\NodeDeletionGuard::class);
    expect(fn () => $app->make(\Vaulter\Drive\Contracts\Deletion\NodeDeletionGuard::class)->assertCanDelete($ctx))
        ->toThrow(\Vaulter\Drive\Exceptions\Nodes\NodeDeletionBlockedException::class)
        ->and($directCalls)->toBe(2)
        ->and($taggedCalls)->toBe(1);

    // Both same-class DownloadGuard instances run, unrelated scoped instance survived, and transient upload port stayed transient.
    $resolvedDownloadGuards = $app->make(\Vaulter\Kernel::class)->extensions()->resolve(\Vaulter\Drive\Contracts\DownloadGuard::class);
    expect($resolvedDownloadGuards)->toContain($guardOne, $guardTwo)
        ->and($app->make('host.unrelated.scoped'))->toBe($unrelatedScopedBefore)
        ->and($app->isShared(\Vaulter\Drive\Contracts\Uploads\MultipartUploadPort::class))->toBeFalse()
        ->and($app->make(\Vaulter\Drive\Contracts\Uploads\MultipartUploadPort::class))->not->toBe($preResolvedUploadPort)
        ->and($app->make(\Vaulter\Drive\Contracts\Uploads\MultipartUploadPort::class))
        ->not->toBe($app->make(\Vaulter\Drive\Contracts\Uploads\MultipartUploadPort::class));
});
