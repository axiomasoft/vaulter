<?php

declare(strict_types=1);

namespace Vaulter\Filament\Forms\Components;

use Packman\Attributes\Api;

/**
 * Filament 5 media picker combining direct Vaulter CAS uploads with zero-copy selection
 * from already-uploaded tenant assets.
 */
#[Api(since: '1.0')]
class VaulterMediaPicker extends VaulterFileUpload
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->allowLibraryPicker(true);
    }
}
