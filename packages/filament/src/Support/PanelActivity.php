<?php

declare(strict_types=1);

namespace Vaulter\Filament\Support;

use Carbon\CarbonImmutable;
use Packman\Attributes\Internal;
use Vaulter\Data\Page;
use Vaulter\Drive\Contracts\DriveHandle;
use Vaulter\Drive\Data\ListOptions;
use Vaulter\Events\EventCatalog;

/**
 * The audit-feed rows of the panel table, read through each listed drive's activity
 * operations: the drive's own projection decides which entries and which fields the admin sees.
 *
 * @phpstan-type ActivityRow array{id: string, verb: string, verb_label: string, drive_id: ?string, actor_type: ?string, actor_id: ?string, target_type: ?string, target_id: ?string, ip: ?string, user_agent: ?string, request_id: ?string, context: array<string, mixed>, created_at: CarbonImmutable}
 */
#[Internal]
final class PanelActivity
{
    private function __construct() {}

    /**
     * @param  array<string, mixed> $filters
     * @return list<ActivityRow>
     */
    public static function rows(?DriveHandle $handle = null, ?PanelListing $listing = null, ?string $search = null, array $filters = []): array
    {
        if ($handle === null) {
            return PanelListing::acrossDrives(self::rows(...));
        }

        $listing ??= new PanelListing;
        $drive = $handle->snapshot();
        // Cache the projected rows and their completeness together. The request owns
        // both, including when a long-lived worker serves the next admin.
        $key = self::class.json_encode([$handle->actor()->ref(), $drive->tenantId, $drive->id], JSON_THROW_ON_ERROR);
        $request = request();
        if (!$request->attributes->has($key)) {
            $request->attributes->set($key, [self::load($handle, $listing), $listing->warning()]);
        }

        /** @var array{list<ActivityRow>, ?string} $cached */
        $cached = $request->attributes->get($key);
        [$rows, $warning] = $cached;
        $listing->setWarning($warning);
        $verb = PanelRecords::filterValue($filters, 'verb');

        return $verb === null ? $rows : array_values(array_filter($rows, static fn (array $row): bool => $row['verb'] === $verb));
    }

    /** @return list<ActivityRow> */
    private static function load(DriveHandle $handle, PanelListing $listing): array
    {
        $catalog = app(EventCatalog::class);
        $activity = $handle->activity();
        $rows = [];
        foreach ($listing->collect(static fn (ListOptions $options): Page => $activity->forDrive($options)) as $entry) {
            $rows[] = [
                'id' => $entry->id,
                'verb' => $entry->verb,
                'verb_label' => $catalog->resolve($entry->verb)?->label() ?? $entry->verb,
                'drive_id' => $entry->driveId,
                'actor_type' => $entry->actorType,
                'actor_id' => $entry->actorId,
                'target_type' => $entry->targetType,
                'target_id' => $entry->targetId,
                'ip' => $entry->ip,
                'user_agent' => $entry->userAgent,
                'request_id' => $entry->requestId,
                'context' => $entry->context,
                'created_at' => CarbonImmutable::instance($entry->createdAt),
            ];
        }

        return $rows;
    }
}
