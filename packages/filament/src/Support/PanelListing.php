<?php

declare(strict_types=1);

namespace Vaulter\Filament\Support;

use Closure;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Pagination\Paginator;
use Packman\Attributes\Internal;
use Vaulter\Data\Page;
use Vaulter\Drive\Contracts\DriveHandle;
use Vaulter\Drive\Data\ListOptions;
use Vaulter\Exceptions\VaulterException;

/** One instance per table. Only the selected, visible drive is opened for records. */
#[Internal]
final class PanelListing
{
    public const int LIMIT = 2000;

    private const int PAGE = 200;

    private const string FAILED = 'Unable to load this drive. Results may be incomplete.';

    private ?string $warning = null;

    /** @var array<int|string, string>|null */
    private ?array $options = null;

    public function warning(): ?string
    {
        return $this->warning;
    }

    public function setWarning(?string $warning): void
    {
        $this->warning = $warning;
    }

    public function filter(): SelectFilter
    {
        return SelectFilter::make('drive_id')
            ->label('Storage')
            ->options(fn (): array => $this->options())
            ->default(fn (): ?string => count($this->options()) === 1 ? (string) array_key_first($this->options()) : null)
            ->placeholder('Select a drive')
            ->selectablePlaceholder(false);
    }

    /** @return array<int|string, string> */
    private function options(): array
    {
        try {
            return $this->options ??= PanelDrives::options();
        } catch (VaulterException $exception) {
            report($exception);
            $this->warning = self::FAILED;

            return $this->options = [];
        }
    }

    public function description(Table $table): ?string
    {
        // Filament may render the header before the body. Both use its cached records.
        $table->getRecords();

        return $this->warning;
    }

    /**
     * @param  Closure(DriveHandle, PanelListing, ?string, array<string, mixed>): list<array<string, mixed>>                      $rows
     * @return Closure(?string, array<string, mixed>, ?string, ?string, int, int|string): Paginator<string, array<string, mixed>>
     */
    public function records(Closure $rows): Closure
    {
        return function (?string $search, array $filters, ?string $sortColumn, ?string $sortDirection, int $page, int|string $recordsPerPage) use ($rows): Paginator {
            /** @var array<string, mixed> $filters */
            $driveId = PanelRecords::filterValue($filters, 'drive_id');
            $records = [];
            try {
                $options = $this->options();
                if ($driveId === null) {
                    $this->warning ??= 'Select a drive to view records.';
                } elseif (!isset($options[$driveId]) || ($handle = PanelDrives::handle($driveId)) === null) {
                    $this->warning = self::FAILED;
                } else {
                    $this->warning = null;
                    $records = $rows($handle, $this, $search, $filters);
                }
            } catch (VaulterException $exception) {
                report($exception);
                $this->warning = self::FAILED;
            }

            return PanelRecords::paginate($records, $sortColumn, $sortDirection, $page, $recordsPerPage, 'created_at');
        };
    }

    /**
     * Non-table callers (e.g. form pickers) may need options across open drives.
     *
     * @template T
     *
     * @param  Closure(DriveHandle, PanelListing): list<T> $read
     * @return list<T>
     */
    public static function acrossDrives(Closure $read): array
    {
        $items = [];
        foreach (PanelDrives::handles() as $handle) {
            array_push($items, ...$read($handle, new self));
            if (count($items) >= self::LIMIT) {
                break;
            }
        }

        return array_slice($items, 0, self::LIMIT);
    }

    /**
     * Bound both rows and round trips. An exact ACL scan can have a continuation
     * even after a short or empty page, so never infer completeness from row count.
     *
     * @template T
     *
     * @param  Closure(ListOptions): Page<T> $read
     * @return list<T>
     */
    public function collect(Closure $read): array
    {
        $items = [];
        $cursor = null;
        for ($offset = 0; $offset < self::LIMIT; $offset += self::PAGE) {
            $page = $read(new ListOptions(perPage: self::PAGE, cursor: $cursor));
            array_push($items, ...$page->items);
            $cursor = $page->nextCursor;
            if ($cursor === null) {
                return $items;
            }
        }

        $this->warning = 'Results are limited to the first '.self::LIMIT.' records or the drive scan limit. Sorting applies only to loaded records.';

        return $items;
    }
}
