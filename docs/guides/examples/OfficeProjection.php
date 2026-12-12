<?php

declare(strict_types=1);

namespace App\Office;

use Illuminate\Database\Connection;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Drive\Enums\Events\DriveEventType;
use Vaulter\Events\EventTypeContract;
use Vaulter\Events\Outbox\ConsumeResult;
use Vaulter\Events\Outbox\DeliveryClass;
use Vaulter\Events\Outbox\DeliveryControl;
use Vaulter\Events\Outbox\OutboxConsumer;
use Vaulter\Events\Outbox\OutboxEnvelope;

/** One review per scoped file. The host owns the assignment and its generation. */
final readonly class OfficeProjection implements OutboxConsumer
{
    public function __construct(private VaulterDatabase $database) {}

    public function id(): string
    {
        return 'office.reviews';
    }

    public function deliveryClass(): DeliveryClass
    {
        return DeliveryClass::Durable;
    }

    public function subscribes(EventTypeContract $type): bool
    {
        return in_array($type, [DriveEventType::FileUploaded, DriveEventType::FileRevisionAdded], true);
    }

    public function consume(OutboxEnvelope $envelope, DeliveryControl $control): ConsumeResult
    {
        $subject = $envelope->payload['subject'] ?? [];
        if ($envelope->scopeKind !== OutboxEnvelope::SCOPE_DRIVE || $envelope->scopeId === null
            || ($subject['type'] ?? null) !== 'node' || !is_string($subject['id'] ?? null)) {
            return ConsumeResult::dead('invalid_review_subject');
        }

        $key = self::key($envelope->tenantId, $envelope->scopeId, $subject['id']);
        $this->refresh($key, $envelope->eventId);

        return ConsumeResult::done();
    }

    public static function key(?string $tenant, string $drive, string $node): string
    {
        return hash('sha256', json_encode([$tenant, $drive, $node], JSON_THROW_ON_ERROR));
    }

    /** Also call with no event after reassignment, closure or a gap in retention. */
    public function refresh(string $key, ?string $event = null): void
    {
        $this->database->transaction(static function (Connection $db) use ($key, $event): void {
            $filter = ['review_key' => $key];
            $current = $db->table('office_assignments')->where($filter)->lockForUpdate()->first();
            if ($current === null) {
                // A file outside this workflow. The host retains closed rows as tombstones.
                return;
            }

            $tasks = $db->table('office_tasks')->where($filter);
            if ($current->reviewer === null) {
                $tasks->delete();
            } else {
                $tasks->updateOrInsert($filter, [
                    'reviewer' => $current->reviewer,
                    'generation' => $current->generation,
                ]);
            }

            // Redelivery still repairs a lost task, even after reassignment. Never mail inside the transaction.
            if ($event === null || $db->table('office_receipts')->where($filter)->where('event_id', $event)->exists()) {
                return;
            }
            $db->table('office_receipts')->insert($filter + ['event_id' => $event]);
            $notice = $filter + ['generation' => $current->generation];
            if ($current->reviewer !== null && !$db->table('office_notices')->where($notice)->exists()) {
                $db->table('office_notices')->insert($notice + ['reviewer' => $current->reviewer]);
            }
        });
    }
}
