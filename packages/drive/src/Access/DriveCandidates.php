<?php

declare(strict_types=1);

namespace Vaulter\Drive\Access;

use Generator;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Packman\Attributes\Internal;
use Vaulter\Drive\Access\Drivers\SpatiePermissionDriver;
use Vaulter\Drive\Access\ValueObjects\AccessScope;
use Vaulter\Drive\Configuration\DriveOptions;
use Vaulter\Drive\Contracts\Access\EnumeratesCandidateDrives;
use Vaulter\Drive\Contracts\Access\GrantAuthoritativeDriver;
use Vaulter\Drive\Contracts\Access\PermissionDriver;
use Vaulter\Drive\Models\Access\NodeGrant;
use Vaulter\Drive\Models\Drive;
use Vaulter\Drive\Profiles\ProfilePolicy;
use Vaulter\Drive\Profiles\ProfileRegistry;
use Vaulter\Drive\Repositories\Access\GrantReadRepository;
use Vaulter\Drive\Repositories\EscapedKeySet;
use Vaulter\Drive\Tenancy\TenancyBoundary;

/** Candidate discovery only. Every returned drive or node still needs an exact check. */
#[Internal]
final readonly class DriveCandidates
{
    public function __construct(
        private DriveOptions $options,
        private ProfileRegistry $profiles,
        private ProfilePolicy $policy,
        private PermissionDriverManager $drivers,
        private GrantReadRepository $grants,
        private TenancyBoundary $boundary,
    ) {}

    public function filtersNodes(): bool
    {
        foreach ($this->groups() as [$driver, , $enabled]) {
            if ($driver instanceof EnumeratesCandidateDrives || ($enabled && $this->grantOnly($driver))) {
                return true;
            }
        }

        return false;
    }

    private function grantOnly(PermissionDriver $driver): bool
    {
        return $driver instanceof GrantAuthoritativeDriver && $driver->isGrantAuthoritative();
    }

    /** @return Builder<Drive> */
    public function query(Authorizable $actor): Builder
    {
        return $this->matching($actor, $this->groups());
    }

    /** @return Builder<Drive>|null */
    public function roleDrives(Authorizable $actor): ?Builder
    {
        $groups = [];
        foreach ($this->groups() as $group) {
            [$driver] = $group;
            if (!$this->grantOnly($driver)) {
                $groups[] = $group;
            }
        }

        return $groups === [] ? null : $this->matching($actor, $groups);
    }

    /**
     * @param  list<array{PermissionDriver, list<string>, bool}> $groups
     * @return Builder<Drive>
     */
    private function matching(Authorizable $actor, array $groups): Builder
    {
        $model = $this->options->model('drive');
        $query = $this->boundary->constrain($model::query());
        $now = Carbon::now();

        return $query->where(function (Builder $either) use ($actor, $groups, $now): void {
            foreach ($groups as [$driver, $profiles, $enabled]) {
                $either->orWhere(function (Builder $branch) use ($actor, $profiles, $driver, $enabled, $now): void {
                    $branch->whereIn('profile', $profiles);
                    $this->narrow($branch, $actor, $driver, $enabled, $now);
                });
            }
        });
    }

    /** @param Builder<Drive> $branch */
    private function narrow(Builder $branch, Authorizable $actor, PermissionDriver $driver, bool $enabled, Carbon $now): void
    {
        if ($this->grantOnly($driver)) {
            $node = $this->options->model('node');
            $subjects = $enabled ? $driver->subjectsFor($actor) : [];
            $grants = $this->grants->liveForSubjects($subjects, $now)->select('node_id');
            $ids = $node::query()->whereIn('id', $grants)->select('drive_id');
        } elseif ($driver instanceof EnumeratesCandidateDrives) {
            $ids = $driver->candidateDriveIds($actor);
        } else {
            // This driver can confer access anywhere in its profiles.
            return;
        }

        $branch->where(static function (Builder $match) use ($actor, $ids): void {
            if (is_array($ids)) {
                EscapedKeySet::whereKey($match, $ids);
            } else {
                $match->whereIn('id', $ids);
            }
            if ($actor instanceof Model && $actor->getKey() !== null) {
                $match->orWhere(['owner_type' => $actor->getMorphClass(), 'owner_id' => $actor->getKey()]);
            }
        });
    }

    /**
     * Read grants by subject, restricting each set to profiles using that driver.
     * Only Spatie needs a drive scope to determine the actor's team subjects.
     *
     * @return Generator<int, Builder<NodeGrant>>
     */
    public function anchors(Authorizable $actor, bool $authoritativeOnly): Generator
    {
        $now = Carbon::now();
        foreach ($this->groups() as [$driver, $profiles, $enabled]) {
            if (!$enabled || ($authoritativeOnly && !$this->grantOnly($driver))) {
                continue;
            }

            if (!$driver instanceof SpatiePermissionDriver || !$driver->teamsEnabled()) {
                $subjects = $driver->subjectsFor($actor);
                if ($subjects !== []) {
                    yield $this->grants->liveForSubjects($subjects, $now)
                        ->whereHas('node.storage', static fn (Builder $drive) => $drive->whereIn('profile', $profiles));
                }

                continue;
            }

            $model = $this->options->model('drive');
            $sets = [];
            foreach ($this->boundary->constrain($model::query())->whereIn('profile', $profiles)->cursor() as $drive) {
                // Spatie scopes both role membership and team subjects by owner ID.
                $key = (string) $drive->owner_id;
                $sets[$key]['subjects'] ??= $driver->subjectsForIn($actor, AccessScope::forDrive($drive));
                $sets[$key]['ids'][] = $drive->id;
            }
            foreach ($sets as $set) {
                yield $this->grants->liveForSubjects($set['subjects'], $now)
                    ->whereHas('node', static fn (Builder $node): Builder => EscapedKeySet::whereIn($node, 'drive_id', $set['ids']));
            }
        }
    }

    /** @return list<array{PermissionDriver, list<string>, bool}> */
    private function groups(): array
    {
        $groups = [];
        foreach ($this->profiles->all() as $profile) {
            $driver = $this->drivers->forProfile($profile->getKey());
            $enabled = $this->policy->featureEnabled($profile, 'grants');
            $key = spl_object_id($driver).':'.(int) $enabled;
            $groups[$key] ??= [$driver, [], $enabled];
            $groups[$key][1][] = $profile->getKey();
        }

        return array_values($groups);
    }
}
