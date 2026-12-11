<?php

declare(strict_types=1);

namespace Vaulter\Drive\Actions\Access;

use Illuminate\Support\Carbon;
use LogicException;
use Packman\Attributes\Internal;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Drive\Access\Roles\Role;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Data\Snapshots\Mapping\AccessSnapshotMapper;
use Vaulter\Drive\Data\Snapshots\Mapping\NodeSnapshotMapper;
use Vaulter\Drive\Enums\Access\GrantScope;
use Vaulter\Drive\Enums\Access\InheritanceRestriction;
use Vaulter\Drive\Enums\Events\DriveEventType;
use Vaulter\Drive\Events\Access\EffectivePermissionsChanged;
use Vaulter\Drive\Events\Access\NodeGrantCreated;
use Vaulter\Drive\Events\Access\NodeInheritanceChanged;
use Vaulter\Drive\Exceptions\Nodes\NodeNotFoundException;
use Vaulter\Drive\Models\Access\NodeGrant;
use Vaulter\Drive\Models\Node;
use Vaulter\Drive\Operations\AggregateVersion;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Drive\Operations\NodeLocator;
use Vaulter\Drive\Repositories\Access\GrantReadRepository;
use Vaulter\Drive\Repositories\Access\GrantStoreRepository;
use Vaulter\Drive\Repositories\NodeReadRepository;
use Vaulter\Drive\Repositories\NodeStoreRepository;
use Vaulter\Events\EventRecorder;
use Vaulter\Support\Identity;

/**
 * Opens or closes a node to grants from above (inherit_grants). Restoring keeps the
 * node's direct grants. Restricting with copy_current first gives each subject that
 * currently inherits access a direct subtree grant on the node — never broader or
 * longer-lived than what it inherits: per subject the role covering the inherited
 * roles, until the latest expiry among the grants that carry that role. One row per
 * subject and scope cannot hold two lifetimes, so where a direct subtree grant
 * already exists the conflict resolves towards less access (see keepsDirect()).
 *
 * The node row is locked, the expected access_version compared under the lock and a
 * change raises it; the node sequence does not move. Restoring or
 * restricting what already is changes nothing and keeps the version.
 *
 * Authorization (Manage on the node) belongs to AccessOperations.
 */
#[Internal]
final readonly class SetNodeInheritanceAction
{
    public function __construct(
        private VaulterDatabase $database,
        private NodeLocator $locator,
        private NodeReadRepository $nodes,
        private NodeStoreRepository $store,
        private GrantReadRepository $grants,
        private GrantStoreRepository $writer,
        private EventRecorder $recorder,
        private AggregateVersion $versions,
        private NodeSnapshotMapper $nodeSnapshots,
        private AccessSnapshotMapper $accessSnapshots,
    ) {}

    /** @param int|null $expectedAccessVersion the node's access_version the caller read (If-Match); null skips the check */
    public function execute(DriveContext $context, Node $node, bool $inherit, InheritanceRestriction $mode = InheritanceRestriction::Empty, ?int $expectedAccessVersion = null): Node
    {
        $node = $this->locator->find(context: $context, key: $node);

        return $this->database->transaction(function () use ($context, $node, $inherit, $mode, $expectedAccessVersion): Node {
            $locked = $this->store->lockForUpdate([$node->id])->first() ?? throw NodeNotFoundException::forId($node->id);
            $this->versions->assertExpected($locked, 'access_version', $expectedAccessVersion, AggregateVersion::NODE_ACCESS);
            if ((bool) $locked->getAttribute('inherit_grants') === $inherit) {
                return $locked;
            }
            $copies = !$inherit && $mode === InheritanceRestriction::CopyCurrent
                ? $this->copyInherited(context: $context, node: $locked)
                : [];
            $updated = $this->store->update($locked, ['inherit_grants' => $inherit]);
            $this->versions->bump($updated, 'access_version', AggregateVersion::NODE_ACCESS);
            $this->recorder->record(new NodeInheritanceChanged(nodeSnapshots: $this->nodeSnapshots, node: $updated, inherits: $inherit, actor: $context->actor->ref(), correlationId: $context->correlationId));
            // Recorded after every row of the change is written and locked.
            foreach ($copies as $copy) {
                $this->recorder->record(new NodeGrantCreated(accessSnapshots: $this->accessSnapshots, grant: $copy, actor: $context->actor->ref(), correlationId: $context->correlationId));
            }
            $this->recorder->record(EffectivePermissionsChanged::forNode(node: $updated, reason: DriveEventType::InheritanceChanged->value, actor: $context->actor->ref(), correlationId: $context->correlationId));

            return $updated;
        });
    }

    /** @return list<NodeGrant> the grants written on the node */
    private function copyInherited(DriveContext $context, Node $node): array
    {
        if ($node->parent_id === null) {
            return [];
        }
        $chain = $this->nodes->ancestorChains([$node->parent_id])[Identity::stringify($node->parent_id)] ?? [];
        $ids = [];
        foreach ($chain as $row) {
            if (Identity::stringify($row->drive_id) === Identity::stringify($node->drive_id) && (is_int($row->id) || is_string($row->id))) {
                $ids[] = $row->id;
            }
        }
        $now = Carbon::now();
        $bySubject = [];
        $copies = [];
        foreach ($this->grants->subtreeGrantsOn($ids, $now) as $grant) {
            $bySubject[$grant->subject()->signature()][] = $grant;
        }
        foreach ($bySubject as $inherited) {
            [$role, $expiresAt] = $this->covering($inherited);
            $subject = $inherited[0]->subject();
            $direct = $this->grants->forSubjectsOnNodes([$node->id], [$subject], $now)
                ->first(static fn (NodeGrant $grant): bool => $grant->scope === GrantScope::Subtree);
            if ($direct instanceof NodeGrant && $this->keepsDirect($direct, $role, $expiresAt)) {
                continue;
            }
            $copies[] = $this->writer->put(node: $node, subject: $subject, scope: GrantScope::Subtree, role: $role, expiresAt: $expiresAt, grantedBy: $context->actor->ref()->id);
        }

        return $copies;
    }

    /**
     * The role covering one subject's inherited grants and how long it lasts.
     *
     * @param  list<NodeGrant>            $grants
     * @return array{0: Role, 1: ?Carbon}
     */
    private function covering(array $grants): array
    {
        $roles = array_map(static fn (NodeGrant $grant): Role => $grant->role(), $grants);
        $role = (new RoleRegistry)->covering($roles)
            ?? Role::covering($roles)
            ?? throw new LogicException('[Vaulter] Inherited roles do not nest.');
        $expiresAt = null;
        foreach ($grants as $grant) {
            if (!$grant->role()->covers($role)) {
                continue;
            }
            if ($grant->expires_at === null) {
                return [$role, null];
            }
            if ($expiresAt === null || $grant->expires_at->greaterThan($expiresAt)) {
                $expiresAt = $grant->expires_at;
            }
        }

        return [$role, $expiresAt];
    }

    /**
     * A direct grant at least as broad stays (widening its lifetime would extend
     * its extra abilities); a narrower one that strictly outlives the inherited role
     * stays too (replacing it would cut its own lifetime). Otherwise the covering
     * role replaces it, which keeps exactly the union over time.
     */
    private function keepsDirect(NodeGrant $direct, Role $role, ?Carbon $expiresAt): bool
    {
        if ($direct->role()->covers($role)) {
            return true;
        }

        return $expiresAt !== null && ($direct->expires_at === null || $direct->expires_at->greaterThan($expiresAt));
    }
}
