<?php

declare(strict_types=1);

namespace Vaulter\Drive\Queries;

use Illuminate\Contracts\Auth\Access\Authorizable;
use InvalidArgumentException;
use JsonException;
use Packman\Attributes\Internal;
use Vaulter\Data\Page;
use Vaulter\Drive\Access\DriveCandidates;
use Vaulter\Drive\Access\ExactListing;
use Vaulter\Drive\Configuration\ListingOptions;
use Vaulter\Drive\Contracts\DriveHandleFactory;
use Vaulter\Drive\Data\ListOptions;
use Vaulter\Drive\Data\Snapshots\DriveSnapshot;
use Vaulter\Drive\Enums\NodeSort;
use Vaulter\Drive\Exceptions\Nodes\InvalidCursorException;
use Vaulter\Drive\Models\Drive;
use Vaulter\Exceptions\VaulterException;
use Vaulter\ValueObjects\Access\Actor;

/**
 * The drives an actor may open: a drive is listed only when the actor's own handle
 * answers View on its root, the same decision every operation of that drive makes. The
 * cursor tracks the last examined candidate, including hidden drives.
 */
#[Internal]
final readonly class VisibleDrivesQuery
{
    private const int CHUNK = 100;

    public function __construct(private DriveCandidates $drives, private ListingOptions $listing, private ExactListing $cursors) {}

    /** @return Page<DriveSnapshot> */
    public function execute(DriveHandleFactory $factory, Authorizable $actor, ListOptions $options): Page
    {
        if ($options->sort !== NodeSort::Default || $options->descending || $options->kinds !== []) {
            throw new InvalidArgumentException('Drive lists support perPage and cursor only.');
        }

        $after = $this->decode($options->cursor, $actor);
        $items = [];
        $scanned = 0;
        $query = $this->drives->query($actor)->orderBy('id');
        while (true) {
            $batch = clone $query;
            if ($after !== null) {
                $batch->where('id', '>', $after);
            }
            $limit = min(self::CHUNK, $this->listing->scanBudget - $scanned);
            $chunk = $batch->limit($limit)->get();
            foreach ($chunk as $index => $drive) {
                $scanned++;
                $after = $drive->id;
                $snapshot = $this->visible($factory, $actor, $drive);
                if ($snapshot !== null) {
                    $items[] = $snapshot;
                }
                if (count($items) === $options->perPage || $scanned >= $this->listing->scanBudget) {
                    $more = $index + 1 < $chunk->count()
                        || ($chunk->count() === $limit && $query->where('id', '>', $after)->exists());

                    return new Page(items: $items, nextCursor: $more ? $this->cursors->seal('drive-list', [Actor::user($actor)->ref()], [$after]) : null, scanned: $scanned);
                }
            }

            if ($chunk->count() < $limit) {
                return new Page(items: $items, nextCursor: null, scanned: $scanned);
            }
        }
    }

    private function visible(DriveHandleFactory $factory, Authorizable $actor, Drive $drive): ?DriveSnapshot
    {
        try {
            $handle = $factory->forDrive($drive)->actingAs($actor);
            $handle->root();

            return $handle->snapshot();
        } catch (VaulterException) {
            return null;
        }
    }

    private function decode(?string $cursor, Authorizable $actor): int|string|null
    {
        if ($cursor === null) {
            return null;
        }

        // Old cursors named visible drives. New positions can point at a hidden
        // drive, so only emit sealed cursors while accepting existing bookmarks.
        try {
            $decoded = json_decode((string) base64_decode(strtr($cursor, '-_', '+/'), true), true, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw InvalidCursorException::invalid();
        }

        $key = is_array($decoded) && isset($decoded['k'])
            ? $decoded['k']
            : ($this->cursors->open($cursor, 'drive-list', [Actor::user($actor)->ref()])[0] ?? null);

        return is_int($key) || (is_string($key) && $key !== '') ? $key : throw InvalidCursorException::invalid();
    }
}
