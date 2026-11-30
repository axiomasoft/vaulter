<?php

declare(strict_types=1);

namespace Vaulter\Drive\Exceptions\Security;

use DateTimeImmutable;
use Override;
use Packman\Attributes\Api;
use Packman\Errors\Data\ErrorDescriptor;
use Packman\Errors\Enums\ErrorCategory;
use Vaulter\Drive\Errors\DriveErrorCode;
use Vaulter\Exceptions\Concerns\ProvidesProblemDetails;
use Vaulter\Exceptions\Contracts\ProblemException;
use Vaulter\Exceptions\VaulterException;

#[Api(since: '1.0')]
final class NodeDeletionBlockedException extends VaulterException implements ProblemException
{
    use ProvidesProblemDetails;

    public function __construct(public readonly string $reason, public readonly ?DateTimeImmutable $holdUntil = null)
    {
        parent::__construct('[Vaulter] An active hold prevents deletion.');
    }

    public function problemCode(): string
    {
        return 'vaulter.drive.deletion_blocked_by_hold';
    }

    public function httpStatus(): int
    {
        return 423;
    }

    #[Override]
    public function errorDescriptor(): ErrorDescriptor
    {
        return new ErrorDescriptor(code: DriveErrorCode::NodeDeletionBlocked, category: ErrorCategory::Validation);
    }
}
