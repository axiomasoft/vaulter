<?php

declare(strict_types=1);

namespace Vaulter\Drive\Configuration;

use Packman\Attributes\Api;
use Packman\Config\Laravel\ConfigurationValidator;
use Vaulter\Drive\Contracts\Deletion\NodeDeletionGuard;
use Vaulter\Drive\Support\NullNodeDeletionGuard;

/**
 * Immutable deletion guard options for `vaulter-drive.deletion.*`.
 */
#[Api(since: '1.0')]
final readonly class DeletionOptions
{
    /**
     * @param class-string<NodeDeletionGuard>|null $guard
     */
    public function __construct(
        public ?string $guard = null,
    ) {}

    public static function fromArray(mixed $raw, string $path, ConfigurationValidator $validator): self
    {
        if (!is_array($raw)) {
            $validator->add($path, 'must be an array.');

            return new self;
        }

        $validator->rejectUnknownKeys($raw, ['guard'], $path);

        $rawGuard = $raw['guard'] ?? null;
        $guard = null;
        if ($rawGuard !== null) {
            if (!is_string($rawGuard) || $rawGuard === '' || !is_a($rawGuard, NodeDeletionGuard::class, true)) {
                $validator->add($path.'.guard', '[Vaulter] vaulter-drive.deletion.guard must be null or a FQCN implementing '.NodeDeletionGuard::class.'.');
            } else {
                /** @var class-string<NodeDeletionGuard> $guard */
                $guard = $rawGuard;
            }
        }

        return new self(guard: $guard);
    }

    /** @return class-string<NodeDeletionGuard> */
    public function guardClass(): string
    {
        return $this->guard ?? NullNodeDeletionGuard::class;
    }
}
