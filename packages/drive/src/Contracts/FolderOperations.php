<?php

declare(strict_types=1);

namespace Vaulter\Drive\Contracts;

use Packman\Attributes\Api;
use Vaulter\Drive\Data\CreateFolderOptions;
use Vaulter\Drive\Data\Snapshots\NodeSnapshot;

#[Api]
interface FolderOperations
{
    public function create(string $name, NodeSnapshot|string|int|null $parent = null, ?CreateFolderOptions $options = null): NodeSnapshot;

    /**
     * Ensure every folder along a slash-separated path or segment list exists, creating missing segments.
     *
     * @param list<string>|string $segments
     */
    public function ensurePath(array|string $segments, NodeSnapshot|string|int|null $parent = null): NodeSnapshot;
}
