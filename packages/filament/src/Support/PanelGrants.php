<?php

declare(strict_types=1);

namespace Vaulter\Filament\Support;

use Carbon\CarbonImmutable;
use Packman\Attributes\Internal;
use Vaulter\Data\Page;
use Vaulter\Drive\Contracts\DriveHandle;
use Vaulter\Drive\Data\ListOptions;
use Vaulter\Drive\Enums\Access\GrantScope;

/**
 * Direct grants on live nodes the actor may view and manage.
 *
 * @phpstan-type GrantRow array{id: string, node_id: string, drive_id: string, subject_type: string, subject_id: string, role_key: string, role_version: int, scope: GrantScope, expires_at: ?CarbonImmutable, created_at: CarbonImmutable}
 */
#[Internal]
final class PanelGrants
{
    private function __construct() {}

    /**
     * @param  array<string, mixed> $filters
     * @return list<GrantRow>
     */
    public static function rows(?DriveHandle $handle = null, ?PanelListing $listing = null, ?string $search = null, array $filters = []): array
    {
        if ($handle === null) {
            return PanelListing::acrossDrives(self::rows(...));
        }

        $listing ??= new PanelListing;
        $role = PanelRecords::filterValue($filters, 'role_key');
        $listings = $handle->listings();
        $grants = $listing->collect(static fn (ListOptions $options): Page => $listings->grants($options, $role));
        $driveId = $handle->snapshot()->id;
        $rows = [];
        foreach ($grants as $grant) {
            if (!PanelRecords::contains($grant->subject->type.' '.$grant->subject->id, $search)) {
                continue;
            }
            $rows[] = [
                'id' => $grant->id,
                'node_id' => $grant->nodeId,
                'drive_id' => $driveId,
                'subject_type' => $grant->subject->type,
                'subject_id' => (string) $grant->subject->id,
                'role_key' => $grant->role,
                'role_version' => $grant->roleVersion,
                'scope' => $grant->scope,
                'expires_at' => $grant->expiresAt === null ? null : CarbonImmutable::instance($grant->expiresAt),
                'created_at' => CarbonImmutable::instance($grant->createdAt),
            ];
        }

        return $rows;
    }
}
