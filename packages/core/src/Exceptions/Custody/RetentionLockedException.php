<?php

declare(strict_types=1);

namespace Vaulter\Exceptions\Custody;

use Override;
use Packman\Attributes\Api;
use Packman\Errors\Contracts\DescribesError;
use Packman\Errors\Data\ErrorDescriptor;
use Packman\Errors\Enums\ErrorCategory;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Vaulter\Errors\VaulterErrorCode;
use Vaulter\Exceptions\Concerns\ProvidesProblemDetails;
use Vaulter\Exceptions\Contracts\ProblemException;

/** Keep concrete HttpException catches working for the transition release. */
#[Api(since: '1.0')]
final class RetentionLockedException extends HttpException implements DescribesError, ProblemException
{
    use ProvidesProblemDetails;

    private const int HTTP_STATUS = 423;

    public function __construct(
        string $message,
        private readonly string $reason,
        private readonly ?string $profile,
        private readonly ?string $retainUntil,
    ) {
        parent::__construct(self::HTTP_STATUS, $message, code: self::HTTP_STATUS);
    }

    public function problemCode(): string
    {
        return 'retention_locked';
    }

    public function httpStatus(): int
    {
        return self::HTTP_STATUS;
    }

    /** @return array{reason: string, profile: ?string, retain_until: ?string} */
    public function problemDetails(): array
    {
        return ['reason' => $this->reason, 'profile' => $this->profile, 'retain_until' => $this->retainUntil];
    }

    #[Override]
    public function errorDescriptor(): ErrorDescriptor
    {
        return new ErrorDescriptor(
            code: VaulterErrorCode::RetentionLocked,
            category: ErrorCategory::Validation,
            details: $this->problemDetails(),
        );
    }
}
