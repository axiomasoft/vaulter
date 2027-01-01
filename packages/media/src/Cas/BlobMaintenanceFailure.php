<?php

declare(strict_types=1);

namespace Vaulter\Media\Cas;

use Illuminate\Database\LostConnectionDetector;
use Illuminate\Database\LostConnectionException;
use Packman\Attributes\Internal;
use PDOException;
use Throwable;
use Vaulter\Contracts\Observability\MetricsRecorder;
use Vaulter\Database\VaulterDatabase;

#[Internal]
final class BlobMaintenanceFailure
{
    public static function report(Throwable $error, VaulterDatabase $database, MetricsRecorder $metrics, string $phase): void
    {
        // Only the outer transaction can safely roll back and retry a nested deadlock.
        if ($database->isConcurrencyFailure($error)) {
            throw $error;
        }

        // A broken database session invalidates the run, even when wrapped by a driver.
        for ($cause = $error; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof LostConnectionException) {
                throw $error;
            }

            if (!$cause instanceof PDOException) {
                continue;
            }

            // SQLSTATE class 08 covers connection exceptions. Some drivers use
            // HY000 instead, so also check Laravel's driver-specific patterns.
            $state = $cause->errorInfo[0] ?? (string) $cause->getCode();
            if ((is_string($state) && str_starts_with($state, '08'))
                || str_starts_with($cause->getMessage(), 'SQLSTATE[08')
                || (new LostConnectionDetector)->causedByLostConnection($cause)) {
                throw $error;
            }
        }

        report($error);
        $metrics->counter(name: 'vaulter_gc_failures_total', labels: ['phase' => $phase]);
    }
}
