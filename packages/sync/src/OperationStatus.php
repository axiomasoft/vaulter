<?php

declare(strict_types=1);

namespace Vaulter\Sync;

/**
 * Outcome status for a sync v1 command ledger entry.
 */
enum OperationStatus: string
{
    case Applied = 'applied';
    case Duplicate = 'duplicate';
    case Conflict = 'conflict';
    case InProgress = 'in_progress';
    case Unknown = 'unknown';
    case Rejected = 'rejected';

    public function allowsAutoRetry(): bool
    {
        return $this === self::InProgress;
    }

    public function isTerminal(): bool
    {
        return match ($this) {
            self::Applied, self::Duplicate, self::Conflict, self::Rejected => true,
            self::InProgress, self::Unknown => false,
        };
    }
}
