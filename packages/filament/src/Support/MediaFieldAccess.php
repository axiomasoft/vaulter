<?php

declare(strict_types=1);

namespace Vaulter\Filament\Support;

use Closure;
use Packman\Attributes\Internal;
use Vaulter\Media\Contracts\Cas\BlobStore;
use Vaulter\Media\Contracts\Cas\ContentStore;
use Vaulter\Media\Contracts\Cas\StagedObject;

/**
 * The container bridge for Filament media field components; container lookups stay in the provider.
 */
#[Internal]
final readonly class MediaFieldAccess
{
    /**
     * @param Closure(): (int|string|null) $resolveTenant
     * @param Closure(): BlobStore         $resolveBlobStore
     * @param Closure(): ContentStore      $resolveContentStore
     */
    public function __construct(
        private Closure $resolveTenant,
        private Closure $resolveBlobStore,
        private Closure $resolveContentStore,
    ) {}

    public function currentTenant(): int|string|null
    {
        return ($this->resolveTenant)();
    }

    /** @return resource|null */
    public function readBlob(string $id): mixed
    {
        return ($this->resolveBlobStore)()->read($id);
    }

    /** @param resource $stream */
    public function stageStream(mixed $stream): StagedObject
    {
        return ($this->resolveContentStore)()->stage($stream);
    }
}
