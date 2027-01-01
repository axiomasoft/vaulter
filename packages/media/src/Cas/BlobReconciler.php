<?php

declare(strict_types=1);

namespace Vaulter\Media\Cas;

use InvalidArgumentException;
use Packman\Attributes\Internal;
use Throwable;
use Vaulter\Contracts\Observability\MetricsRecorder;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Media\Configuration\MediaOptions;
use Vaulter\Media\Contracts\Cas\ContentStore;
use Vaulter\Media\Contracts\Cas\ListableContentStore;
use Vaulter\Media\Enums\Cas\BlobStatus;
use Vaulter\Media\Models\Cas\Blob;
use Vaulter\Media\Repositories\Cas\BlobStoreRepository;
use Vaulter\Media\ValueObjects\Cas\BlobScope;
use Vaulter\Support\Identity;

/**
 * Blob reconciliation: ref_count is a CACHE, not the truth, so it drifts and
 * must be rebuilt from the pins (v_blob_references) — the real liveness
 * source; the recount runs under the same per-(scope,sha256) lock as a pin, so it
 * never caches a count a concurrent pin is changing. Reconciliation
 * also surfaces the two integrity hazards a CAS must watch, the inverse images of
 * each other:
 *
 *  - DANGLING ROW   — a committed blob row whose canonical object is missing on
 *    disk (a half-promoted commit, a botched manual delete). Found by reconcile()
 *    walking the ROW side.
 *  - ORPHAN OBJECT  — bytes on disk with NO blob row at all (a commit promoted its
 *    bytes then its transaction rolled the row back; or leaked bytes). Found by
 *    sweepOrphans() walking the DISK side.
 *
 * reconcile() never deletes — it rewrites the ref_count cache and reports.
 * sweepOrphans() requires a listable store and defaults to reporting only.
 * Pruning a canonical orphan requires the same per-(scope,sha256) lock as GC.
 * Unlike GC, this transaction has no row write to force a SQLite write lock.
 * Only PostgreSQL and MySQL serialize the ownership recheck against a commit.
 * Temporary siblings have single-use names and need only the grace check.
 */
#[Internal]
final readonly class BlobReconciler
{
    private const int BATCH_SIZE = 1000;

    /** Both historical two-shard keys and lossless single-shard keys. */
    private const string KEY_PATTERN = '#^(?<canonical>(?<scope>global|[ts](?:\d+|null|[0-9A-HJKMNP-TV-Z]{26})|g|[tdo]-~?[A-Za-z0-9_-]{1,128})/[0-9a-f]{2}/(?:[0-9a-f]{2}/)?(?<sha256>[0-9a-f]{64}))(?<temporary>\.(?:tmp|swap)-[0-9a-f]{16})?\z#';

    public function __construct(
        private ContentStore $content,
        private BlobStoreRepository $blobs,
        private BlobPinStore $pins,
        private BlobLock $lock,
        private MetricsRecorder $metrics,
        private VaulterDatabase $database,
        private MediaOptions $mediaConfig,
    ) {}

    /**
     * Rebuild ref_count for every blob from its pins and collect the dangling
     * rows. Returns a report tally.
     *
     * @return array{reconciled: int, changed: int, dangling: list<string>, unverified: list<string>}
     */
    public function reconcile(): array
    {
        $reconciled = 0;
        $changed = 0;
        $dangling = [];
        $unverified = [];

        $this->metrics->timing(
            name: 'vaulter_reconcile_duration_seconds',
            operation: function () use (&$reconciled, &$changed, &$dangling, &$unverified): void {
                foreach ($this->batches() as $ids) {
                    foreach ($this->recount($ids) as $blob) {
                        $reconciled++;
                        $changed += (int) $blob['changed'];

                        $row = $blob['blob'];
                        if ($row->status !== BlobStatus::Committed) {
                            continue;
                        }

                        try {
                            $exists = $this->content->exists($row->storage_key, $row->disk);
                        } catch (Throwable $error) {
                            BlobMaintenanceFailure::report($error, $this->database, $this->metrics, 'reconcile');
                            $unverified[] = Identity::stringify($row->getKey());

                            continue;
                        }

                        if (!$exists) {
                            $dangling[] = Identity::stringify($row->getKey());
                        }
                    }
                }
            },
        );

        if ($reconciled > 0) {
            $this->metrics->counter(name: 'vaulter_reconcile_objects_total', amount: $reconciled);
        }

        return [
            'reconciled' => $reconciled,
            'changed' => $changed,
            'dangling' => $dangling,
            'unverified' => $unverified,
        ];
    }

    /**
     * Recount one batch inside a transaction that first takes the lock of every blob
     * in it (PostgreSQL: the advisory locks in their global order; MySQL: the rows
     * FOR UPDATE in key order), so a pin of these blobs either waits or is already visible
     * to the count read after the lock. An unpin takes no lock; ref_count is a cache, so
     * an unpin racing this recount is counted by the next run.
     *
     * @param  list<int|string>                       $ids
     * @return list<array{blob: Blob, changed: bool}>
     */
    private function recount(array $ids): array
    {
        return $this->database->transaction(function () use ($ids): array {
            $model = $this->blobModel();

            if ($this->lock->isPostgres()) {
                $keys = $model::query()->whereKey($ids)->get(['scope_key', 'sha256'])
                    ->map(static fn (Blob $blob): string => 'cas:'.$blob->scope_key.':'.$blob->sha256)
                    ->all();
                $this->lock->acquireMany(array_values($keys));
            }

            $query = $model::query()->whereKey($ids)->orderBy((new $model)->getKeyName());
            if ($this->lock->usesRowLock()) {
                $query->lockForUpdate();
            }

            // Read the rows first: get() is what takes the FOR UPDATE, the pin counts follow it.
            $rows = $query->get();
            $counts = $this->pins->countsFor($ids);
            $result = [];
            foreach ($rows as $blob) {
                $count = $counts[Identity::stringify($blob->getKey())] ?? 0;
                $changed = $blob->ref_count !== $count;
                if ($changed) {
                    $this->blobs->setRefCount(blob: $blob, count: $count);
                }
                $result[] = ['blob' => $blob, 'changed' => $changed];
            }

            return $result;
        });
    }

    /**
     * Every blob key in bounded batches, by key (never by offset).
     *
     * @return iterable<list<int|string>>
     */
    private function batches(): iterable
    {
        $model = $this->blobModel();
        $key = (new $model)->getKeyName();
        $last = null;

        do {
            $page = $model::query()->reorder($key)->limit(self::BATCH_SIZE);
            if ($last !== null) {
                $page->where($key, '>', $last);
            }
            /** @var list<int|string> $ids */
            $ids = $page->pluck($key)->all();
            if ($ids === []) {
                return;
            }
            $last = $ids[array_key_last($ids)];

            yield $ids;
        } while (count($ids) === self::BATCH_SIZE);
    }

    /**
     * Report expired canonical orphans and single-use promotion/replace siblings.
     * A non-listable store cannot be swept. Unknown ages always fail the grace check.
     *
     * With $prune, temporary siblings can be deleted on every driver because their
     * random names are never reused. pruneSupported describes canonical deletion,
     * which requires a serializing lock and a second ownership and grace check.
     *
     * @return array{scanned: int, orphans: list<string>, pruned: int, skipped: int, listingSupported: bool, pruneSupported: bool}
     */
    public function sweepOrphans(?string $disk = null, int $graceHours = 0, bool $prune = false): array
    {
        // The disk-walk seam is an OPTIONAL capability, not the base ContentStore
        // contract: a non-listable store cannot be walked, so refuse cleanly.
        $content = $this->content;

        if (!$content instanceof ListableContentStore) {
            return $this->unsupportedListing();
        }

        $disk ??= $this->mediaConfig->disk();
        $grace = $this->mediaConfig->orphanGraceHours($graceHours);

        $pruneSupported = $this->lock->serializesCriticalSection();
        $pruneCanonical = $prune && $pruneSupported;

        $scanned = 0;
        $orphans = [];
        $pruned = 0;
        $skipped = 0;

        foreach ($content->listKeys($disk) as $path) {
            $scanned++;

            $parsed = $this->parseManagedKey($path);

            // Outside the managed layout (staging, resumable part, foreign file,
            // or a mis-sharded path that does not round-trip) — never touch it.
            if ($parsed === null) {
                $skipped++;

                continue;
            }

            // An object owned by a blob row (any status, ANY disk — storage_key is
            // globally unique) is not an orphan.
            if (!$parsed['temporary'] && $this->blobs->findByStorageKey(storageKey: $path) !== null) {
                $skipped++;

                continue;
            }

            // A row-less object younger than the grace may be a commit-in-progress
            // whose row is not yet durable — leave it for a later pass.
            if (!$this->isPastGrace(content: $content, path: $path, disk: $disk, graceHours: $grace)) {
                $skipped++;

                continue;
            }

            $orphans[] = $path;

            if ($parsed['temporary']) {
                if ($prune) {
                    $content->delete($path, $disk);
                    $pruned++;
                }

                continue;
            }

            if (!$pruneCanonical) {
                continue;
            }

            $this->pruneOrphan(content: $content, path: $path, disk: $disk, scope: $parsed['scope'], sha256: $parsed['sha256'], graceHours: $grace)
                ? $pruned++
                : $skipped++;
        }

        // The listing order is the storage backend's; a sorted list keeps the report stable across disks and runs.
        sort($orphans, SORT_STRING);

        return [
            'scanned' => $scanned,
            'orphans' => $orphans,
            'pruned' => $pruned,
            'skipped' => $skipped,
            'listingSupported' => true,
            'pruneSupported' => $pruneSupported,
        ];
    }

    /**
     * The walk-refused result for a store that cannot enumerate the disk: nothing
     * scanned, nothing pruned, both capabilities reported off.
     *
     * @return array{scanned: int, orphans: list<string>, pruned: int, skipped: int, listingSupported: bool, pruneSupported: bool}
     */
    private function unsupportedListing(): array
    {
        return [
            'scanned' => 0,
            'orphans' => [],
            'pruned' => 0,
            'skipped' => 0,
            'listingSupported' => false,
            'pruneSupported' => false,
        ];
    }

    /**
     * Delete one orphan under the per-(scope,sha256) advisory lock (mirrors
     * BlobGarbageCollector::lockedTransaction): take the lock as the first statement,
     * then RE-CHECK that no row appeared and the object is still past grace before
     * the idempotent physical delete. Returns whether the object was deleted (false
     * ⇒ a concurrent commit won the race / the bytes were re-touched / already gone).
     *
     * Only ever reached on a driver whose lock serialises this write-less section
     * (sweepOrphans gates on {@see BlobLock::serializesCriticalSection()}); the
     * row-absence recheck takes the MySQL row lock so a concurrent INSERT contends.
     *
     * @param ContentStore&ListableContentStore $content the active store, already
     *                                                   confirmed listable by the caller so its age probe is usable here
     */
    private function pruneOrphan(ContentStore&ListableContentStore $content, string $path, string $disk, string $scope, string $sha256, int $graceHours): bool
    {
        return $this->database->transaction(function () use ($content, $path, $disk, $scope, $sha256, $graceHours): bool {
            $this->lock->acquire(scope: $scope, sha256: $sha256);

            // A commit that won the lock between the cheap scan and here has now
            // created the row — the bytes are owned, never delete them. Disk-agnostic
            // (storage_key is globally unique); lock: true takes the MySQL row lock.
            if ($this->blobs->findByStorageKey(storageKey: $path, lock: true) !== null) {
                return false;
            }

            // The same commit may have re-promoted (re-touched) the bytes; re-apply
            // the grace under the lock so a fresh object is never swept.
            if (!$this->isPastGrace(content: $content, path: $path, disk: $disk, graceHours: $graceHours)) {
                return false;
            }

            // Idempotent: a missing object is fine.
            $content->delete($path, $disk);

            return true;
        });
    }

    /**
     * Whether the object is older than the orphan grace. A null mtime (absent or the
     * disk cannot report it) is treated as NOT past grace, so an object whose age we
     * cannot establish is skipped, never deleted.
     */
    private function isPastGrace(ContentStore&ListableContentStore $content, string $path, string $disk, int $graceHours): bool
    {
        $lastModified = $content->lastModified($path, $disk);

        if ($lastModified === null) {
            return false;
        }

        return $lastModified < now()->subHours($graceHours)->getTimestamp();
    }

    /**
     * Verify the canonical base of both committed keys and single-use siblings.
     *
     * @return array{scope: string, sha256: string, temporary: bool}|null
     */
    private function parseManagedKey(string $path): ?array
    {
        if (preg_match(self::KEY_PATTERN, $path, $matches) !== 1) {
            return null;
        }

        try {
            $scope = BlobScope::fromSegment($matches['scope']);
        } catch (InvalidArgumentException) {
            return null;
        }
        $sha256 = $matches['sha256'];

        // Re-derive the canonical key from the parsed parts; the shard bytes must be
        // the real shard of this sha256 for the path to round-trip.
        if ($this->content->keyFor(scope: $scope, sha256: $sha256) !== $matches['canonical']) {
            return null;
        }

        return ['scope' => $scope->key(), 'sha256' => $sha256, 'temporary' => isset($matches['temporary'])];
    }

    /**
     * @return class-string<Blob>
     */
    private function blobModel(): string
    {
        return $this->mediaConfig->blobModel();
    }
}
