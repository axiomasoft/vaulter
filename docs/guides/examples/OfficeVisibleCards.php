<?php

declare(strict_types=1);

namespace App\Office;

use Closure;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Vaulter\Drive\Contracts\DriveHandle;
use Vaulter\Drive\Enums\Access\Ability;

/** Filter one host-authorized page for one tenant and drive before building any card metadata. */
final class OfficeVisibleCards
{
    /**
     * @template T
     *
     * @param  array<array-key, list<string>>    $links  Card ID to all required node IDs, including companion sources.
     * @param  Closure(string): T                $render Load only permitted metadata. Check content access separately for excerpts.
     * @return array{items: list<T>, count: int}
     */
    public static function page(DriveHandle $drive, Authorizable $viewer, array $links, Closure $render): array
    {
        $ids = array_values(array_unique(array_merge(...array_values($links))));
        $abilities = $drive->actingAs($viewer)->nodes()->abilitiesMany($ids);
        $items = [];
        foreach ($links as $card => $required) {
            if ($required === []) {
                continue;
            }

            foreach ($required as $id) {
                if (!($abilities[$id]->flags[Ability::View->value] ?? false)) {
                    continue 2;
                }
            }

            $items[] = $render((string) $card);
        }

        return ['items' => $items, 'count' => count($items)];
    }
}
