<?php

declare(strict_types=1);

namespace Vaulter\Filament\Support;

use Carbon\CarbonImmutable;
use Packman\Attributes\Internal;
use Vaulter\Data\Page;
use Vaulter\Drive\Contracts\DriveHandle;
use Vaulter\Drive\Data\ListOptions;
use Vaulter\Drive\Data\Snapshots\NodeSnapshot;
use Vaulter\Drive\Enums\Access\Ability;
use Vaulter\Drive\Enums\NodeKind;
use Vaulter\Exceptions\VaulterException;

/**
 * Flat node rows for the panel table, read through the authorized handle's public
 * listings and ability batches. A node the handle does not list is not a row, and an
 * action is offered only when the handle's abilities allow it.
 *
 * @phpstan-type NodeRow array{id: string, drive_id: string, parent_id: ?string, kind: NodeKind, name: string, size_bytes: int, trashed_at: ?CarbonImmutable, created_at: CarbonImmutable, abilities: array<string, bool>}
 */
#[Internal]
final class PanelNodes
{
    private function __construct() {}

    /**
     * @param  array<string, mixed> $filters
     * @return list<NodeRow>
     */
    public static function rows(?DriveHandle $handle = null, ?PanelListing $listing = null, ?string $search = null, array $filters = []): array
    {
        if ($handle === null) {
            return PanelListing::acrossDrives(static fn (DriveHandle $drive, PanelListing $read): array => [
                ...self::rows($drive, $read),
                ...self::rows($drive, $read, filters: ['trashed_at' => ['value' => true]]),
            ]);
        }

        $listing ??= new PanelListing;
        $kind = PanelRecords::filterValue($filters, 'kind');
        $trashed = PanelRecords::filterValue($filters, 'trashed_at') === '1';
        if ($kind !== null && NodeKind::tryFrom($kind) === null) {
            return [];
        }

        $listings = $handle->listings();
        $snapshots = $listing->collect(static fn (ListOptions $options): Page => $listings->nodes(
            $kind === null ? $options : $options->kinds([NodeKind::from($kind)]),
            $trashed,
            $search,
        ));

        $rows = [];
        $nodes = $handle->nodes();
        foreach (array_chunk($snapshots, 200) as $chunk) {
            $abilities = $nodes->abilitiesMany($chunk);
            foreach ($chunk as $snapshot) {
                $rows[] = [
                    'id' => $snapshot->id,
                    'drive_id' => $snapshot->driveId,
                    'parent_id' => $snapshot->parentId,
                    'kind' => $snapshot->kind,
                    'name' => $snapshot->name,
                    'size_bytes' => $snapshot->sizeBytes,
                    'trashed_at' => $snapshot->trashedAt === null ? null : CarbonImmutable::instance($snapshot->trashedAt),
                    'created_at' => CarbonImmutable::instance($snapshot->createdAt),
                    'abilities' => $abilities[$snapshot->id]->flags ?? [],
                ];
            }
        }

        return $rows;
    }

    /**
     * Folders of the node's drive the actor may create into, except the node itself and
     * every folder inside it. The move operation rejects that cycle; the picker does too.
     *
     * @return array<string, string> node id => name
     */
    public static function destinations(string $driveId, string $exceptId): array
    {
        $options = [];
        $handle = PanelDrives::handle($driveId);

        if ($handle === null) {
            return [];
        }

        $folders = self::movableFolders($handle, $exceptId);
        $abilities = $handle->nodes()->abilitiesMany(array_map(static fn (NodeSnapshot $node): string => $node->id, $folders));

        foreach ($folders as $folder) {
            if (($abilities[$folder->id] ?? null)?->flags[Ability::Create->value] ?? false) {
                $options[$folder->id] = $folder->name === '' ? '(root)' : $folder->name;
            }
        }

        asort($options);

        return $options;
    }

    /**
     * A node the acting admin may view, with the handle of its drive; null when no listed
     * drive shows it, which is how a hidden node and a missing node look alike.
     *
     * @return array{DriveHandle, NodeSnapshot}|null
     */
    public static function find(int|string|null $id): ?array
    {
        if ($id === null || $id === '') {
            return null;
        }

        foreach (PanelDrives::handles() as $handle) {
            try {
                return [$handle, $handle->nodes()->find((string) $id)];
            } catch (VaulterException) {
                // Not in this drive, or not visible there.
            }
        }

        return null;
    }

    /**
     * Folders the actor could move `$exceptId` into. The node itself and every folder
     * under it are absent: the move operation rejects that cycle, and the picker
     * should not offer it.
     *
     * @return list<NodeSnapshot>
     */
    private static function movableFolders(DriveHandle $handle, string $exceptId): array
    {
        $listings = $handle->listings();
        $folders = (new PanelListing)->collect(static fn (ListOptions $options): Page => $listings->nodes($options->kinds([NodeKind::Folder])));
        // A flat page may omit an ancestor (hidden or beyond the cap). Only offer
        // folders with a complete path to the root that avoids the moving node.
        $children = [];
        $pending = [];
        foreach ($folders as $folder) {
            if ($folder->id === $exceptId) {
                continue;
            }
            if ($folder->parentId === null) {
                $pending[] = $folder->id;
            } else {
                $children[$folder->parentId][] = $folder->id;
            }
        }
        $reachable = [];
        while ($pending !== []) {
            $id = array_pop($pending);
            $reachable[$id] = true;
            array_push($pending, ...($children[$id] ?? []));
        }

        return array_values(array_filter(
            $folders,
            static fn (NodeSnapshot $folder): bool => isset($reachable[$folder->id]),
        ));
    }
}
