<?php

declare(strict_types=1);

use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Vaulter\Configuration\ConfigNormalizer;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Drive\Contracts\Deletion\NodeDeletionGuard;
use Vaulter\Drive\Contracts\DownloadGuard;
use Vaulter\Drive\Contracts\DriveHandleFactory as DriveHandleFactoryContract;
use Vaulter\Drive\Contracts\Uploads\MultipartUploadPort;
use Vaulter\Drive\Data\Snapshots\FileRevisionSnapshot;
use Vaulter\Drive\Data\Snapshots\NodeSnapshot;
use Vaulter\Drive\Data\Snapshots\ShareLinkSnapshot;
use Vaulter\Drive\DriveModule;
use Vaulter\Drive\DriveProvisioner;
use Vaulter\Drive\Exceptions\Nodes\NodeDeletionBlockedException;
use Vaulter\Drive\Models\Uploads\UploadPart;
use Vaulter\Drive\Models\Uploads\UploadSession;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Drive\Providers\BindingsRegistrar;
use Vaulter\Drive\Uploads\UploadSessionManager;
use Vaulter\Events\EventRecorder;
use Vaulter\Kernel;
use Vaulter\Media\Contracts\Cas\StorageDriver;
use Vaulter\Modules\ModuleApplier;
use Vaulter\Modules\ModuleCatalog;
use Vaulter\Modules\ModuleDeclarations;
use Vaulter\Testing\Concerns\FreshApplication;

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
    $state = (object) [
        'directVeto' => false,
        'directCalls' => 0,
        'unrelatedScopedBefore' => null,
        'guardOne' => null,
        'guardTwo' => null,
        'preResolvedUploadPort' => null,
    ];

    $hostProvider = new class(app()) extends ServiceProvider
    {
        public static ?object $state = null;

        public function register(): void
        {
            $state = self::$state;
            assert($state !== null);

            // Unrelated scoped service resolved before Vaulter boots must NOT be wiped by slot bridging.
            $this->app->scoped('host.unrelated.scoped', static fn (): stdClass => new stdClass);
            $state->unrelatedScopedBefore = $this->app->make('host.unrelated.scoped');

            // Direct host NodeDeletionGuard bound before VaulterDriveServiceProvider registers.
            $this->app->scoped(NodeDeletionGuard::class, static function () use ($state): NodeDeletionGuard {
                return new class($state) implements NodeDeletionGuard
                {
                    public function __construct(private object $state) {}

                    public function assertCanDelete(Vaulter\Drive\Contracts\Deletion\DriveContext $context): void
                    {
                        $this->state->directCalls++;
                        if ($this->state->directVeto) {
                            throw new NodeDeletionBlockedException('direct_host_veto');
                        }
                    }
                };
            });

            // Two distinct DownloadGuard instances of the EXACT SAME class must both run without class-name deduplication.
            $makeDownloadGuard = static fn (string $label): DownloadGuard => new readonly class($label) implements DownloadGuard
            {
                public function __construct(public string $label) {}

                public function check(DriveContext|ShareLinkSnapshot $context, NodeSnapshot $node, FileRevisionSnapshot $revision): void {}
            };
            $state->guardOne = $makeDownloadGuard('first');
            $state->guardTwo = $makeDownloadGuard('second');
            $this->app->instance('test.download.guard.1', $state->guardOne);
            $this->app->instance('test.download.guard.2', $state->guardTwo);
            $this->app->tag(['test.download.guard.1', 'test.download.guard.2'], DownloadGuard::class);

            // Pre-resolved transient host MultipartUploadPort must remain transient after boot.
            $this->app->bind(MultipartUploadPort::class, static fn (): MultipartUploadPort => new class implements MultipartUploadPort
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
            $state->preResolvedUploadPort = $this->app->make(MultipartUploadPort::class);
        }
    };
    $hostProvider::$state = $state;

    try {
        $app = FreshApplication::boot(before: [$hostProvider::class]);
    } finally {
        $hostProvider::$state = null;
    }

    expect($state->guardOne::class)->toBe($state->guardTwo::class);

    // Tag a second NodeDeletionGuard AFTER boot to prove tagged guards are resolved lazily inside the scoped factory.
    $taggedVeto = true;
    $taggedCalls = 0;
    $taggedGuard = new class($taggedVeto, $taggedCalls) implements NodeDeletionGuard
    {
        public function __construct(private bool &$veto, private int &$calls) {}

        public function assertCanDelete(Vaulter\Drive\Contracts\Deletion\DriveContext $context): void
        {
            $this->calls++;
            if ($this->veto) {
                throw new NodeDeletionBlockedException('tagged_guard_veto');
            }
        }
    };
    $app->instance('test.deletion.tagged', $taggedGuard);
    $app->tag(['test.deletion.tagged'], NodeDeletionGuard::class);

    $ctx = new Vaulter\Drive\Contracts\Deletion\DriveContext(tenantId: 't-1', driveId: 'd-1', nodeIds: ['n-1'], operation: 'trash');

    // Tagged guard vetoes even when direct host guard allows.
    expect(fn () => $app->make(NodeDeletionGuard::class)->assertCanDelete($ctx))
        ->toThrow(NodeDeletionBlockedException::class)
        ->and($state->directCalls)->toBe(1)
        ->and($taggedCalls)->toBe(1);

    // Direct host guard vetoes when tagged guard allows.
    $taggedVeto = false;
    $state->directVeto = true;
    $app->forgetInstance(NodeDeletionGuard::class);
    expect(fn () => $app->make(NodeDeletionGuard::class)->assertCanDelete($ctx))
        ->toThrow(NodeDeletionBlockedException::class)
        ->and($state->directCalls)->toBe(2)
        ->and($taggedCalls)->toBe(1);

    // Both same-class DownloadGuard instances run, unrelated scoped instance survived, and transient upload port stayed transient.
    $resolvedDownloadGuards = $app->make(Kernel::class)->extensions()->resolve(DownloadGuard::class);
    expect($resolvedDownloadGuards)->toContain($state->guardOne, $state->guardTwo)
        ->and($app->make('host.unrelated.scoped'))->toBe($state->unrelatedScopedBefore)
        ->and($app->isShared(MultipartUploadPort::class))->toBeFalse()
        ->and($app->make(MultipartUploadPort::class))->not->toBe($state->preResolvedUploadPort)
        ->and($app->make(MultipartUploadPort::class))
        ->not->toBe($app->make(MultipartUploadPort::class));
});
