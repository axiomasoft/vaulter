<?php

declare(strict_types=1);

namespace Vaulter\Drive\Queries;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;
use Packman\Attributes\Internal;
use Vaulter\Data\Page;
use Vaulter\Drive\Access\ExactListing;
use Vaulter\Drive\Access\OperationGuard;
use Vaulter\Drive\Configuration\DriveOptions;
use Vaulter\Drive\Configuration\ListingOptions;
use Vaulter\Drive\Data\ListOptions;
use Vaulter\Drive\Data\Snapshots\GrantSnapshot;
use Vaulter\Drive\Data\Snapshots\Mapping\AccessSnapshotMapper;
use Vaulter\Drive\Data\Snapshots\ShareLinkSnapshot;
use Vaulter\Drive\Enums\Access\Ability;
use Vaulter\Drive\Enums\NodeSort;
use Vaulter\Drive\Exceptions\Nodes\InvalidCursorException;
use Vaulter\Drive\Models\Access\NodeGrant;
use Vaulter\Drive\Models\Sharing\NodeShare;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Drive\Tenancy\TenancyBoundary;

#[Internal]
final readonly class AccessPageQuery
{
    public function __construct(
        private DriveOptions $config,
        private ListingOptions $listing,
        private TenancyBoundary $tenancy,
        private NodePageQuery $nodes,
        private OperationGuard $guard,
        private ExactListing $cursors,
        private AccessSnapshotMapper $mapper,
    ) {}

    /** @return Page<GrantSnapshot> */
    public function grants(DriveContext $context, ListOptions $options, ?string $role): Page
    {
        $class = $this->config->model('grant');
        $query = $class::query();
        if ($role !== null) {
            $query->where('role_key', $role);
        }

        return $this->page($context, $options, $query, Ability::Manage, $role, $this->mapper->grant(...));
    }

    /** @return Page<ShareLinkSnapshot> */
    public function shares(DriveContext $context, ListOptions $options, ?bool $revoked): Page
    {
        $class = $this->config->model('node_share');
        $query = $class::query();
        if ($revoked !== null) {
            $revoked ? $query->whereNotNull('revoked_at') : $query->whereNull('revoked_at');
        }

        return $this->page($context, $options, $query, Ability::Share, $revoked, $this->mapper->share(...));
    }

    /**
     * Seek over access records, not the node tree. Even a batch of denied records advances
     * the sealed position. Only authorized records reach the snapshot mapper.
     *
     * @template T of NodeGrant|NodeShare
     * @template S of GrantSnapshot|ShareLinkSnapshot
     *
     * @param  Builder<T>    $query
     * @param  Closure(T): S $map
     * @return Page<S>
     */
    private function page(DriveContext $context, ListOptions $options, Builder $query, Ability $ability, string|bool|null $filter, Closure $map): Page
    {
        if ($options->sort !== NodeSort::Default || $options->descending || $options->kinds !== []) {
            throw new InvalidArgumentException('Access lists support only perPage and cursor options.');
        }

        $scope = [$context->driveId(), $context->drive->tenant_id, $context->actor->ref(), $ability->value, $filter];
        $after = null;
        if ($options->cursor !== null) {
            $after = $this->cursors->open($options->cursor, 'drive-access', $scope)[0] ?? null;
            if (!is_int($after) && !is_string($after)) {
                throw InvalidCursorException::invalid();
            }
        }

        $query = $this->tenancy->constrain($query, 'node.storage')
            ->whereIn('node_id', $this->nodes->candidates($context)->select('id'))
            ->orderByDesc('id');
        $items = [];
        $scanned = 0;
        $more = false;
        while ($scanned < $this->listing->scanBudget && count($items) < $options->perPage) {
            $batch = clone $query;
            if ($after !== null) {
                $batch->where('id', '<', $after);
            }
            $limit = min(max(50, $options->perPage), $this->listing->scanBudget - $scanned);
            /** @var list<T> $records */
            $records = $batch->limit($limit + 1)->get()->all();
            $more = count($records) > $limit;
            if ($more) {
                array_pop($records);
            }
            $ids = array_unique(array_map(static fn (NodeGrant|NodeShare $row): int|string => $row->node_id, $records));
            $abilities = $this->guard->abilitiesMany($context, $ids);
            foreach ($records as $index => $record) {
                $after = $record->id;
                $scanned++;
                $flags = $abilities[(string) $record->node_id]->flags ?? [];
                if (($flags[Ability::View->value] ?? false) && ($flags[$ability->value] ?? false)) {
                    $items[] = $map($record);
                    if (count($items) === $options->perPage) {
                        $more = $more || $index + 1 < count($records);
                        break;
                    }
                }
            }
            if (!$more) {
                break;
            }
        }

        return new Page(items: $items, nextCursor: $more ? $this->cursors->seal('drive-access', $scope, [$after]) : null, scanned: $scanned);
    }
}
