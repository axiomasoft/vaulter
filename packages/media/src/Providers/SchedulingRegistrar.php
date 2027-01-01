<?php

declare(strict_types=1);

namespace Vaulter\Media\Providers;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Config\Repository;
use Packman\Attributes\Internal;
use Vaulter\Configuration\ScheduleFrequency;
use Vaulter\Modules\ModuleSchedule;
use Vaulter\Providers\SchedulingRegistrar as CoreSchedulingRegistrar;

/** Puts the blob maintenance commands of the media module on the host scheduler. */
#[Internal]
final class SchedulingRegistrar implements ModuleSchedule
{
    public const array KEYS = ['blobs_gc', 'blobs_reconcile', 'blobs_orphans'];

    private const array COMMANDS = [
        'blobs_gc' => ['vaulter:blobs:gc', ['--pending']],
        'blobs_reconcile' => ['vaulter:blobs:reconcile', []],
        'blobs_orphans' => ['vaulter:blobs:reconcile', ['--orphans']],
    ];

    public function define(Schedule $schedule, Repository $config): void
    {
        foreach (self::frequencies($config) as $key => $frequency) {
            if ($frequency !== null) {
                [$command, $arguments] = self::COMMANDS[$key];
                $event = CoreSchedulingRegistrar::task($schedule, $command, $frequency, CoreSchedulingRegistrar::DEFAULT_EXPIRY, $arguments);
                if ($key === 'blobs_orphans') {
                    $event->name('vaulter:blobs:reconcile --orphans');
                }
            }
        }
    }

    /** @return array<string, ScheduleFrequency|null> */
    public static function frequencies(Repository $config): array
    {
        return ScheduleFrequency::fromMap('vaulter-media.schedule', $config->get('vaulter-media.schedule', []), self::KEYS);
    }
}
