<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Packman\Config\Exceptions\InvalidConfiguration;
use Vaulter\Configuration\ScheduleOptions;
use Vaulter\Configuration\VaulterOptions;
use Vaulter\Media\Providers\BindingsRegistrar;

/** @return array<string, Event> keyed by the task name */
function bootMediaSchedule(array $config = []): array
{
    config($config);
    app()->forgetInstance(VaulterOptions::class);
    app()->forgetInstance(ScheduleOptions::class);
    app()->forgetInstance(Schedule::class);

    $tasks = [];
    foreach (app(Schedule::class)->events() as $event) {
        if (str_starts_with((string) $event->description, 'vaulter:blobs:')) {
            $tasks[$event->description] = $event;
        }
    }

    return $tasks;
}

it('schedules blob gc and reconcile with overlap and single-server guards', function (): void {
    $tasks = bootMediaSchedule();

    expect(array_keys($tasks))->toEqualCanonicalizing(['vaulter:blobs:gc', 'vaulter:blobs:reconcile'])
        ->and($tasks['vaulter:blobs:gc']->command)->toContain('--pending')
        ->and($tasks['vaulter:blobs:gc']->expression)->toBe('0 4 * * *')
        ->and($tasks['vaulter:blobs:reconcile']->expression)->toBe('30 4 * * 0');
    foreach ($tasks as $task) {
        expect($task->withoutOverlapping)->toBeTrue()->and($task->onOneServer)->toBeTrue()->and($task->expiresAt)->toBe(120);
    }
});

it('registers nothing when scheduling is disabled', function (): void {
    expect(bootMediaSchedule(['vaulter.schedule.enabled' => false]))->toBe([]);
});

it('turns a task off with null', function (): void {
    expect(bootMediaSchedule(['vaulter-media.schedule.blobs_gc' => null]))->toHaveKey('vaulter:blobs:reconcile')->not->toHaveKey('vaulter:blobs:gc');
});

it('rejects an invalid frequency at boot', function (): void {
    config(['vaulter-media.schedule.blobs_gc' => 'whenever']);

    (new BindingsRegistrar)->boot(app());
})->throws(InvalidConfiguration::class);

it('opts into a separate report-only orphan walk', function (): void {
    $tasks = bootMediaSchedule(['vaulter-media.schedule.blobs_orphans' => 'dailyAt:05:15']);
    $walk = $tasks['vaulter:blobs:reconcile --orphans'];

    expect($walk->command)->toContain('vaulter:blobs:reconcile', '--orphans')->not->toContain('--prune')
        ->and($walk->expression)->toBe('15 5 * * *')
        ->and($walk->withoutOverlapping)->toBeTrue()
        ->and($walk->onOneServer)->toBeTrue()
        ->and($tasks['vaulter:blobs:reconcile']->command)->not->toContain('--orphans');
});

it('rejects an invalid orphan schedule at boot', function (): void {
    config(['vaulter-media.schedule.blobs_orphans' => 'whenever']);

    (new BindingsRegistrar)->boot(app());
})->throws(InvalidConfiguration::class);
