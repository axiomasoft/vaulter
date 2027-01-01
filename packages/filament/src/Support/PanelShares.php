<?php

declare(strict_types=1);

namespace Vaulter\Filament\Support;

use Carbon\CarbonImmutable;
use Packman\Attributes\Internal;
use Vaulter\Data\Page;
use Vaulter\Drive\Contracts\DriveHandle;
use Vaulter\Drive\Data\ListOptions;
use Vaulter\Drive\Enums\Access\GrantScope;
use Vaulter\Drive\Enums\Sharing\ShareAudience;

/**
 * Share links the actor may inspect. Only the non-secret prefix reaches the table.
 *
 * @phpstan-type ShareRow array{id: string, node_id: string, drive_id: string, token_prefix: string, role_key: string, audience: ShareAudience, scope: GrantScope, status: string, use_count: int, max_uses: ?int, expires_at: ?CarbonImmutable, revoked_at: ?CarbonImmutable, created_at: CarbonImmutable}
 */
#[Internal]
final class PanelShares
{
    public const string LIVE = 'Live';

    public const string REVOKED = 'Revoked';

    public const string EXPIRED = 'Expired';

    public const string EXHAUSTED = 'Exhausted';

    private function __construct() {}

    /**
     * @param  array<string, mixed> $filters
     * @return list<ShareRow>
     */
    public static function rows(?DriveHandle $handle = null, ?PanelListing $listing = null, ?string $search = null, array $filters = []): array
    {
        if ($handle === null) {
            return PanelListing::acrossDrives(self::rows(...));
        }

        $listing ??= new PanelListing;
        $filter = match (PanelRecords::filterValue($filters, 'revoked')) {
            '1' => true,
            '0' => false,
            default => null,
        };
        $listings = $handle->listings();
        $shares = $listing->collect(static fn (ListOptions $options): Page => $listings->shares($options, $filter));
        $driveId = $handle->snapshot()->id;
        $rows = [];
        foreach ($shares as $share) {
            $revoked = $share->revokedAt === null ? null : CarbonImmutable::instance($share->revokedAt);
            $expires = $share->expiresAt === null ? null : CarbonImmutable::instance($share->expiresAt);
            $rows[] = [
                'id' => $share->id,
                'node_id' => $share->nodeId,
                'drive_id' => $driveId,
                'token_prefix' => $share->tokenPrefix,
                'role_key' => $share->role,
                'audience' => $share->audience,
                'scope' => $share->scope,
                'status' => match (true) {
                    $revoked !== null => self::REVOKED,
                    $expires?->isPast() === true => self::EXPIRED,
                    $share->maxUses !== null && $share->useCount >= $share->maxUses => self::EXHAUSTED,
                    default => self::LIVE,
                },
                'use_count' => $share->useCount,
                'max_uses' => $share->maxUses,
                'expires_at' => $expires,
                'revoked_at' => $revoked,
                'created_at' => CarbonImmutable::instance($share->createdAt),
            ];
        }

        return $rows;
    }
}
