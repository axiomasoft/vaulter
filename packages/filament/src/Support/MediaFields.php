<?php

declare(strict_types=1);

namespace Vaulter\Filament\Support;

use Illuminate\Support\Facades\Facade;
use Packman\Attributes\Internal;
use Vaulter\Media\Contracts\Cas\StagedObject;

/**
 * Facade over {@see MediaFieldAccess} for Filament form components and static field helpers.
 *
 * @method static int|string|null currentTenant()
 * @method static resource|null   readBlob(string $id)
 * @method static StagedObject    stageStream(resource $stream)
 */
#[Internal]
final class MediaFields extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return MediaFieldAccess::class;
    }
}
