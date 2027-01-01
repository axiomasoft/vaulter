<?php

declare(strict_types=1);

namespace Vaulter\Events\Outbox;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Config\Repository;
use Packman\Attributes\Internal;
use Vaulter\Configuration\ScheduleFrequency;
use Vaulter\Kernel;
use Vaulter\Modules\ModuleSchedule;
use Vaulter\Providers\SchedulingRegistrar;

/**
 * Puts the outbox relay (`vaulter.schedule.outbox_relay`, every minute) and its retention
 * (`vaulter.schedule.outbox_prune`, hourly) on the host scheduler, without overlapping. null switches one off.
 */
#[Internal]
final readonly class OutboxSchedule implements ModuleSchedule
{
    public const array KEYS = ['outbox_relay', 'outbox_prune'];

    public function __construct(private Kernel $kernel) {}

    public function define(Schedule $schedule, Repository $config): void
    {
        $frequencies = ScheduleFrequency::fromMap('vaulter.schedule', $config->get('vaulter.schedule', []), self::KEYS);
        $relay = $frequencies['outbox_relay'] ?? null;
        if ($relay !== null) {
            $consumers = $this->kernel->extensions()->contributions(OutboxConsumer::class);
            if ($consumers === []) {
                // Still pause and detach consumers that left the registry.
                SchedulingRegistrar::task($schedule, 'vaulter:relay', $relay, SchedulingRegistrar::RECOVERY_EXPIRY);
            }
            foreach ($consumers as $index => $consumer) {
                $arguments = ['--consumer='.$consumer->id];
                if ($index !== 0) {
                    $arguments[] = '--skip-maintenance';
                }
                SchedulingRegistrar::task($schedule, 'vaulter:relay', $relay, SchedulingRegistrar::RECOVERY_EXPIRY, $arguments)
                    ->name('vaulter:relay --consumer='.$consumer->id)
                    ->runInBackground();
            }
        }

        $prune = $frequencies['outbox_prune'] ?? null;
        if ($prune !== null) {
            SchedulingRegistrar::task($schedule, 'vaulter:outbox:prune', $prune, SchedulingRegistrar::DEFAULT_EXPIRY);
        }
    }
}
