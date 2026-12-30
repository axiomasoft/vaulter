<?php

declare(strict_types=1);

namespace Vaulter\Media\Tests\Fixtures;

use Vaulter\Contracts\Tenancy\TenantResolver;

/**
 * Mutable in-memory {@see TenantResolver} for multi-tenant isolation tests.
 */
final class MutableTestTenantResolver implements TenantResolver
{
    private static ?string $current = null;

    public static function set(?string $tenant): void
    {
        self::$current = $tenant;
    }

    public function current(): ?string
    {
        return self::$current;
    }
}
