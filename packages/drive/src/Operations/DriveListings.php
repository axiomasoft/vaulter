<?php

declare(strict_types=1);

namespace Vaulter\Drive\Operations;

use Packman\Attributes\Api;
use Packman\Attributes\Internal;
use Vaulter\Data\Page;
use Vaulter\Drive\Access\OperationGuard;
use Vaulter\Drive\Data\ListOptions;
use Vaulter\Drive\Data\Snapshots\GrantSnapshot;
use Vaulter\Drive\Data\Snapshots\Mapping\NodeSnapshotMapper;
use Vaulter\Drive\Data\Snapshots\NodeSnapshot;
use Vaulter\Drive\Data\Snapshots\ShareLinkSnapshot;
use Vaulter\Drive\Enums\Access\Ability;
use Vaulter\Drive\Exceptions\Nodes\NodeNotFoundException;
use Vaulter\Drive\Queries\AccessPageQuery;
use Vaulter\Drive\Queries\NodePageQuery;

/** Drive-wide reads require root View in addition to the current permissions on each target. */
#[Api(since: '1.0')]
final readonly class DriveListings
{
    #[Internal]
    public function __construct(
        private DriveContext $context,
        private NodeLocator $locator,
        private OperationGuard $guard,
        private NodePageQuery $nodes,
        private NodeSnapshotMapper $mapper,
        private AccessPageQuery $access,
    ) {}

    /**
     * Live nodes including the root, or explicit trash roots when $trashed is true.
     *
     * @return Page<NodeSnapshot>
     */
    public function nodes(?ListOptions $options = null, bool $trashed = false, ?string $search = null): Page
    {
        $this->authorize();
        $page = $this->nodes->flat($this->context, $options ?? new ListOptions, $trashed, $search);

        return $this->mapper->page($page, $this->context->actor->ref());
    }

    /**
     * Direct grants on live nodes the actor can view and manage, descending by id.
     *
     * @return Page<GrantSnapshot>
     */
    public function grants(?ListOptions $options = null, ?string $role = null): Page
    {
        $this->authorize();

        return $this->access->grants($this->context, $options ?? new ListOptions, $role);
    }

    /**
     * Links on live nodes the actor can view and share, descending by id.
     *
     * @return Page<ShareLinkSnapshot>
     */
    public function shares(?ListOptions $options = null, ?bool $revoked = null): Page
    {
        $this->authorize();

        return $this->access->shares($this->context, $options ?? new ListOptions, $revoked);
    }

    private function authorize(): void
    {
        $root = $this->locator->find($this->context, $this->context->drive->root_node_id ?? throw NodeNotFoundException::forId('root'));
        $this->guard->authorize($this->context, Ability::View, $root);
    }
}
