<?php

declare(strict_types=1);

namespace Vaulter\Drive\Events\Access;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Packman\Attributes\Api;
use Vaulter\Drive\Access\ValueObjects\AccessScope;
use Vaulter\Drive\Access\ValueObjects\Subject;

/**
 * Dispatched when an audited, TTL-bounded read-only break-glass decision contributes read access.
 */
#[Api(since: '1.0')]
final readonly class BreakGlassAccessed
{
    public function __construct(
        public Subject $subject,
        public AccessScope $scope,
        public int|string $nodeId,
        public string $reason,
        public DateTimeInterface $expiresAt,
        public CarbonImmutable $occurredAt,
    ) {}
}
