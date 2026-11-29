<?php

declare(strict_types=1);

namespace Vaulter\Drive\Exceptions\Nodes;

use Override;
use Packman\Attributes\Api;
use Packman\Errors\Data\ErrorDescriptor;
use Packman\Errors\Enums\ErrorCategory;
use Vaulter\Drive\Contracts\Deletion\NodeDeletionGuard;
use Vaulter\Drive\Errors\DriveErrorCode;
use Vaulter\Exceptions\Concerns\ProvidesProblemDetails;
use Vaulter\Exceptions\Contracts\ProblemException;
use Vaulter\Exceptions\VaulterException;

/**
 * Raised with HTTP 423 Locked when a {@see NodeDeletionGuard} blocks deletion.
 */
#[Api(since: '1.0')]
final class NodeDeletionBlockedException extends VaulterException implements ProblemException
{
    use ProvidesProblemDetails;

    private const string PROBLEM_CODE = 'node_deletion_blocked';

    private const int HTTP_STATUS = 423;

    public static function forOperation(string $operation, ?string $reason = null): self
    {
        $suffix = $reason !== null && $reason !== '' ? " Reason: {$reason}." : '';

        return new self(sprintf(
            '[Vaulter] Deletion blocked during [%s] by an active deletion guard.%s',
            $operation,
            $suffix,
        ));
    }

    public function problemCode(): string
    {
        return self::PROBLEM_CODE;
    }

    public function httpStatus(): int
    {
        return self::HTTP_STATUS;
    }

    #[Override]
    public function errorDescriptor(): ErrorDescriptor
    {
        return new ErrorDescriptor(
            code: DriveErrorCode::NodeDeletionBlocked,
            category: ErrorCategory::Validation,
        );
    }
}
