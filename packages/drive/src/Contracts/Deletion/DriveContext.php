<?php

declare(strict_types=1);

namespace Vaulter\Drive\Contracts\Deletion;

use Packman\Attributes\Api;

/**
 * Immutable context passed to {@see NodeDeletionGuard} across every drive/node/revision deletion path.
 */
#[Api(since: '1.0')]
final readonly class DriveContext
{
    /**
     * @param list<int|string> $nodeIds empty list for whole-drive deletion operations
     */
    public function __construct(
        public int|string|null $tenantId,
        public int|string $driveId,
        public array $nodeIds,
        public string $operation,
    ) {}
}
