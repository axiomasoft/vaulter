<?php

declare(strict_types=1);

namespace Vaulter\Drive\Access\Drivers;

use Illuminate\Database\Eloquent\Model;
use Packman\Attributes\Internal;
use WeakMap;

#[Internal]
final class SpatieMembershipCache
{
    /** @var WeakMap<Model, array<string, array<string, mixed>>> */
    public private(set) WeakMap $relations;

    public function __construct()
    {
        $this->relations = new WeakMap;
    }

    public function clear(): void
    {
        // In-flight checks may still write to the old map after invalidation.
        $this->relations = new WeakMap;
    }
}
