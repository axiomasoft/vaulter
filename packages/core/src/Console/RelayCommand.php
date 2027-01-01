<?php

declare(strict_types=1);

namespace Vaulter\Console;

use Illuminate\Console\Command;
use Packman\Attributes\Internal;
use Vaulter\Console\Concerns\OpensWriteScope;
use Vaulter\Events\Outbox\OutboxRelay;

/**
 * The outbox relay: registers the outbox consumers of the module graph, reconciles the delivery rows they
 * missed, delivers the due ones and detaches consumers paused past their hold. Without --once it repeats passes
 * while work remains or --daemon is set, for at most --max-seconds. Idempotent and fenced: overlapping runs never deliver one row
 * twice under the same lease; the schedule runs it every minute without overlapping.
 */
#[Internal]
final class RelayCommand extends Command
{
    use OpensWriteScope;

    protected $signature = 'vaulter:relay
        {--consumer= : Only this outbox consumer (registration and holds still cover all)}
        {--limit= : Deliveries leased per consumer and pass (default vaulter.outbox.batch)}
        {--once : Run a single pass}
        {--daemon : Keep polling when idle}
        {--sleep-ms=250 : Milliseconds between idle daemon polls}
        {--skip-maintenance : Let another relay handle registration, holds and gauges}
        {--max-seconds=50 : Stop starting passes after this many seconds}';

    protected $description = 'Relay the outbox to its consumers: register, reconcile, deliver, hold.';

    private bool $stop = false;

    public function handle(OutboxRelay $relay): int
    {
        $limit = $this->positive('limit');
        $maxSeconds = $this->positive('max-seconds');
        $sleepMs = $this->positive('sleep-ms');
        if ($limit === false || $maxSeconds === false || $sleepMs === false) {
            $this->components->error('--limit, --sleep-ms and --max-seconds must be positive integers.');

            return self::INVALID;
        }
        $consumer = $this->option('consumer');
        $consumer = is_string($consumer) && $consumer !== '' ? $consumer : null;
        if ($consumer !== null && !array_key_exists($consumer, $relay->consumers())) {
            $this->components->error(sprintf('The outbox consumer "%s" is not in the active module graph.', $consumer));

            return self::FAILURE;
        }

        $daemon = $this->option('daemon') === true && $this->option('once') !== true;
        $maintenance = $this->option('skip-maintenance') !== true;
        $this->stop = false;
        if ($daemon) {
            $this->trap(static fn (): array => [SIGTERM, SIGINT], function (): void {
                $this->stop = true;
            });
        }

        $deadline = hrtime(true) + ($maxSeconds ?? 50) * 1_000_000_000;
        $total = 0;
        while (!$this->stop && hrtime(true) < $deadline) {
            $count = array_sum($relay->pass($consumer, $limit, $maintenance));
            $total += $count;
            if ($this->option('once') === true || (!$daemon && $count === 0)) {
                break;
            }
            if ($count === 0) {
                $this->sleepUntilNextPoll($sleepMs ?? 250, $deadline);
            }
        }

        $this->components->info(sprintf('Relayed %d outbox deliver%s.', $total, $total === 1 ? 'y' : 'ies'));

        return self::SUCCESS;
    }

    private function sleepUntilNextPoll(int $sleepMs, int|float $deadline): void
    {
        $remainingUs = (int) (($deadline - hrtime(true)) / 1000);
        if (!$this->stop && $remainingUs > 0) {
            usleep(min($sleepMs * 1000, $remainingUs));
        }
    }

    private function positive(string $option): int|false|null
    {
        $value = $this->option($option);
        if ($value === null || $value === '') {
            return null;
        }
        $value = is_scalar($value) ? (string) $value : '';

        return preg_match('/^[1-9]\d*$/', $value) === 1 ? (int) $value : false;
    }
}
