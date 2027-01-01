<?php

declare(strict_types=1);

namespace Vaulter\Drive\Queries;

use Illuminate\Contracts\Auth\Access\Authorizable;
use Packman\Attributes\Internal;
use Vaulter\Drive\Access\AccessResolver;
use Vaulter\Drive\Access\ExactListing;
use Vaulter\Drive\Configuration\DriveOptions;
use Vaulter\Drive\Data\ListOptions;
use Vaulter\Drive\Data\NodePage;
use Vaulter\Drive\Repositories\EscapedKeySet;
use Vaulter\ValueObjects\Access\Actor;

/** @internal The current global shared listing; each page evaluates exact View. */
#[Internal]
final readonly class SharedWithActorQuery
{
    public function __construct(private AccessResolver $access, private ExactListing $listing, private DriveOptions $config) {}

    public function execute(Authorizable $actor, ListOptions $options): NodePage
    {
        $model = $this->config->model('node');
        $query = EscapedKeySet::whereKey($model::query()->whereNull('trashed_at'), $this->access->sharedNodeIds($actor));

        return $this->listing->page(
            actor: $actor, candidates: $query,
            order: [['column' => 'name', 'direction' => 'asc'], ['column' => 'id', 'direction' => 'asc']],
            perPage: $options->perPage, cursor: $options->cursor, context: json_encode(['list' => 'shared', 'actor' => Actor::user($actor)->ref()], JSON_THROW_ON_ERROR),
        );
    }
}
