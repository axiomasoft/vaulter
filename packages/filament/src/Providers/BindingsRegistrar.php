<?php

declare(strict_types=1);

namespace Vaulter\Filament\Providers;

use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\View\Factory as ViewFactory;
use Packman\Attributes\Internal;
use Packman\Filament\PackmanFilamentServiceProvider;
use Vaulter\Configuration\CompiledOptionsCache;
use Vaulter\Configuration\TenancyOptions;
use Vaulter\Contracts\Tenancy\TenantResolver;
use Vaulter\Filament\Configuration\FilamentOptions;
use Vaulter\Filament\Support\MediaFieldAccess;
use Vaulter\Media\Contracts\Cas\BlobStore;
use Vaulter\Media\Contracts\Cas\ContentStore;
use Vaulter\Modules\ModuleBindings;

/** The container wiring of the Filament module: its config reader, panel gates, and form view namespace. */
#[Internal]
final class BindingsRegistrar implements ModuleBindings
{
    public function register(Application $app): void
    {
        $app->register(PackmanFilamentServiceProvider::class);
        $app->bind(FilamentOptions::class, static fn (Container $app): FilamentOptions => CompiledOptionsCache::resolve($app, 'vaulter-filament', static fn (array $raw): FilamentOptions => FilamentOptions::fromArray($raw)));
        $app->bind(MediaFieldAccess::class, static fn (Container $app): MediaFieldAccess => new MediaFieldAccess(
            resolveTenant: static fn (): int|string|null => $app->make(TenancyOptions::class)->enabled
                ? $app->make(TenantResolver::class)->current()
                : null,
            resolveBlobStore: static fn (): BlobStore => $app->make(BlobStore::class),
            resolveContentStore: static fn (): ContentStore => $app->make(ContentStore::class),
        ));
    }

    public function boot(Application $app): void
    {
        $app->make(ViewFactory::class)->addNamespace('vaulter-filament', dirname(__DIR__, 2).'/resources/views');

        // The surface gate admits an authorizable panel actor. Snapshot rows and all mutations
        // are independently authorized by the drive handles; no Eloquent write is exposed.
        $gate = $app->make(Gate::class);
        foreach ([
            'drive' => ['view_any', 'view'],
            'node' => ['view_any', 'rename', 'move', 'trash', 'restore', 'force_delete'],
            'grant' => ['view_any', 'create', 'revoke'],
            'share' => ['view_any', 'create', 'revoke', 'rotate'],
            'activity' => ['view_any', 'view'],
        ] as $resource => $abilities) {
            foreach ($abilities as $ability) {
                $key = 'vaulter.'.$resource.'.'.$ability;
                if (!$gate->has($key)) {
                    $gate->define($key, static fn (object $actor): bool => $actor instanceof Authorizable);
                }
            }
        }

        // Packman rewrites the row action named revoke to the ability delete
        // (vaulter.grant.delete / vaulter.share.delete). The published revoke
        // gates stay; a host denial of those must deny this alias too.
        foreach (['grant', 'share'] as $resource) {
            $revoke = 'vaulter.'.$resource.'.revoke';
            $delete = 'vaulter.'.$resource.'.delete';
            if (!$gate->has($delete)) {
                $gate->define($delete, static function (object $actor, mixed ...$records) use ($gate, $revoke): Response {
                    return $gate->forUser($actor)->inspect($revoke, $records);
                });
            }
        }
    }
}
