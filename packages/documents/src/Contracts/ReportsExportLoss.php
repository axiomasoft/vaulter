<?php

declare(strict_types=1);

namespace Vaulter\Documents\Contracts;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** Optional exporter capability for reporting losses introduced when rendering decoded content. */
#[Spi(SpiKind::Implement)]
interface ReportsExportLoss
{
    public function isLossy(DocumentContent $content, DocumentType $type): bool;
}
