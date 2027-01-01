<?php

declare(strict_types=1);

namespace Vaulter\Webhooks;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Bus;
use Packman\Attributes\Internal;
use Vaulter\Contracts\Observability\MetricsRecorder;
use Vaulter\Contracts\Observability\TraceRecorder;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Observability\TracingAttributes;
use Vaulter\Observability\TracingSpanNames;
use Vaulter\Webhooks\Configuration\WebhooksOptions;
use Vaulter\Webhooks\Jobs\DeliverWebhook;
use Vaulter\Webhooks\Models\WebhookDelivery;

/**
 * The SINGLE owner of webhook-delivery re-dispatch: vaulter:webhooks:retry routes its
 * due-retry sweep through here, so two ticks can never fan the same failed delivery out
 * twice.
 *
 * A due batch is claimed under a row lock inside a transaction and its next_retry_at is
 * re-armed before dispatch. The wait doubles while a reservation is unclaimed. A
 * concurrent or immediately-following sweep no longer sees the row as due, and where
 * the row lock degrades (SQLite) the committed re-arm still guarantees a single owner
 * per claim. If a job is lost, another copy can be queued when the window lapses.
 * DeliverWebhook replaces the reservation with a worker lease and resets the
 * dispatch count before HTTP. Only an actual attempt advances the retry schedule.
 *
 * The sweep also recovers a 'pending' delivery whose first job never ran (lost
 * after the fan-out committed it): once it has sat unclaimed for
 * vaulter-webhooks.retry_claim_seconds past its due time, it is claimed like a retry.
 */
#[Internal]
final class WebhookRetryDispatcher
{
    private const int MAX_CLAIM_ROWS = 1000;

    // At most 32 claim windows (32 minutes with the default settings).
    private const int MAX_DISPATCH_DOUBLINGS = 5;

    public function __construct(
        private readonly WebhooksOptions $webhooksConfig,
        private readonly MetricsRecorder $metrics,
        private readonly TraceRecorder $tracer,
        private readonly VaulterDatabase $database,
    ) {}

    /**
     * Claim at most 1000 due retries and dispatch each delivery job once. Returns
     * how many were re-dispatched; later ticks drain the remaining due rows.
     */
    public function redispatchDue(): int
    {
        return $this->tracer->span(
            name: TracingSpanNames::WEBHOOK_RETRY,
            operation: fn (): int => $this->metrics->timing(
                name: 'vaulter_webhook_retry_tick_seconds',
                operation: function (): int {
                    $deliveries = $this->claimDue();

                    $this->metrics->histogram(
                        name: 'vaulter_webhook_retry_lockset_rows',
                        value: $deliveries->count(),
                    );

                    foreach ($deliveries as $delivery) {
                        Bus::dispatch(DeliverWebhook::forDelivery($delivery, $this->webhooksConfig));
                    }

                    return $deliveries->count();
                },
            ),
            attributes: TracingAttributes::forTarget(targetId: 'webhook.pipeline', layer: 'action'),
        );
    }

    /**
     * Atomically read the due retries under a row lock and re-arm their next_retry_at
     * forward by the claim window, so the same row is claimed once per call.
     *
     * @return Collection<int, WebhookDelivery>
     */
    private function claimDue(): Collection
    {
        /** @var class-string<WebhookDelivery> $deliveryClass */
        $deliveryClass = $this->webhooksConfig->model('webhook_delivery');

        return $this->database->transaction(function () use ($deliveryClass): Collection {
            $baseSeconds = $this->webhooksConfig->retryClaimSeconds();
            $query = $deliveryClass::query()->dueForRetry(pendingGraceSeconds: $baseSeconds);

            /** @var Collection<int, WebhookDelivery> $deliveries */
            $deliveries = $query
                ->orderBy('next_retry_at')
                ->orderBy($query->getModel()->getQualifiedKeyName())
                ->limit(self::MAX_CLAIM_ROWS)
                ->lockForUpdate()
                ->get();

            $now = now();
            foreach ($deliveries as $delivery) {
                // Every queued copy can exchange the same reservation for a lease.
                // An expired worker's token must be replaced to fence its settlement.
                $unclaimed = $delivery->claim_until === null;
                $reservation = $unclaimed ? $delivery->claim_token : null;
                $count = $unclaimed ? $delivery->dispatch_count : 0;
                $seconds = $baseSeconds * (2 ** min($count, self::MAX_DISPATCH_DOUBLINGS));

                $delivery->forceFill([
                    'next_retry_at' => $now->copy()->addSeconds($seconds),
                    'claim_token' => $reservation ?? bin2hex(random_bytes(16)),
                    'claim_until' => null,
                    'dispatch_count' => $count + 1,
                ])->save();
            }

            return $deliveries;
        });
    }
}
