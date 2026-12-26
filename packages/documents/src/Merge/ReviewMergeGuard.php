<?php

declare(strict_types=1);

namespace Vaulter\Documents\Merge;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Contract for evaluating whether a proposed document merge affects active review suggestions.
 * Implementations are provided by `vaulter-editor-pro/review` when installed.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface ReviewMergeGuard
{
    /**
     * @param  array<string, mixed>                                                     $base
     * @param  array<string, mixed>                                                     $local
     * @param  array<string, mixed>                                                     $remote
     * @param  array<string, mixed>                                                     $candidate
     * @return array{ok: bool, reason?: string, conflicts?: list<array<string, mixed>>}
     */
    public function evaluate(array $base, array $local, array $remote, array $candidate): array;
}
