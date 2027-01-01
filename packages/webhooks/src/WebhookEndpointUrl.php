<?php

declare(strict_types=1);

namespace Vaulter\Webhooks;

use Packman\Attributes\Internal;
use Vaulter\Webhooks\Exceptions\BlockedOutboundUrlException;

#[Internal]
final class WebhookEndpointUrl
{
    public const int MAX_LENGTH = 2048;

    public static function assertLength(string $url): void
    {
        if (mb_strlen($url) > self::MAX_LENGTH) {
            throw BlockedOutboundUrlException::tooLong(self::MAX_LENGTH);
        }
    }
}
