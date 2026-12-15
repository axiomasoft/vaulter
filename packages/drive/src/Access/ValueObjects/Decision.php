<?php

declare(strict_types=1);

namespace Vaulter\Drive\Access\ValueObjects;

use DateTimeInterface;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use LogicException;
use Packman\Attributes\Api;
use Vaulter\Drive\Access\Roles\Role;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Enums\Access\Permission;

/**
 * A PermissionDriver's answer for one subject: the host role system gives this role
 * here. Decisions only add abilities — they are unioned with the node grants; an
 * administrative block is PermissionDriver::override(), not a Decision.
 */
#[Api]
final readonly class Decision
{
    public const int READ_ONLY_BITS = Permission::View->value | Permission::Download->value;

    public function __construct(
        public Role $role,
        public bool $readOnly = false,
        public ?DateTimeInterface $expiresAt = null,
        public ?string $breakGlassReason = null,
    ) {}

    /**
     * Construct an audited, TTL-bounded read-only break-glass decision that forbids all writes.
     */
    public static function allowReadOnlyBreakGlass(
        DateTimeInterface $expiresAt,
        string $reason,
        ?Role $role = null,
    ): self {
        if (trim($reason) === '') {
            throw new InvalidArgumentException('[Vaulter] A break-glass decision requires a non-empty audit reason.');
        }

        return new self(
            role: $role ?? (new RoleRegistry)->latest(RoleRegistry::READER),
            readOnly: true,
            expiresAt: $expiresAt,
            breakGlassReason: $reason,
        );
    }

    public function isExpired(): bool
    {
        return $this->expiresAt !== null && $this->expiresAt->getTimestamp() <= Carbon::now()->getTimestamp();
    }

    public function effectiveBits(): int
    {
        if ($this->isExpired()) {
            return 0;
        }

        return $this->readOnly ? ($this->role->bits & self::READ_ONLY_BITS) : $this->role->bits;
    }

    /**
     * The Decision for every role a host grants at once, or null for none. A role
     * map lists nesting roles, so their union is the role that covers the others.
     *
     * @param list<Role> $roles
     */
    public static function union(array $roles): ?self
    {
        if ($roles === []) {
            return null;
        }

        return new self(
            role: (new RoleRegistry)->covering($roles)
                ?? Role::covering($roles)
                ?? throw new LogicException('[Vaulter] A permission driver granted roles whose union is not a role.'),
        );
    }
}
