<?php

declare(strict_types=1);

namespace Vaulter\Drive\Repositories\Uploads;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Packman\Attributes\Internal;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Drive\Configuration\DriveOptions;
use Vaulter\Drive\Enums\Uploads\UploadStatus;
use Vaulter\Drive\Models\Uploads\UploadSession;
use Vaulter\Drive\Tenancy\TenancyBoundary;
use Vaulter\Support\Identity;

/**
 * Read-side lookups over v_upload_sessions. The resumable endpoints
 * address a session by its client upload_id handle; the sweeper scans the stale
 * candidates. No transactions, no mutations.
 */
#[Internal]
final class UploadSessionReadRepository
{
    public function __construct(
        private readonly DriveOptions $driveConfig,
        private readonly VaulterDatabase $database,
    ) {}

    public function find(int|string $id): ?UploadSession
    {
        $query = $this->query();

        return Identity::fitsKey($query->getModel(), $id) ? $query->find($id) : null;
    }

    /**
     * Resolve a session by its client UNIQUE upload_id handle — the key every
     * tus HEAD/PATCH/DELETE and S3 part/complete endpoint addresses it by. Null when
     * absent (a gone/never-existed session 404s at the controller).
     */
    public function findByUploadId(string $uploadId): ?UploadSession
    {
        // upload_id is a uuid column: any other string names no session (and PostgreSQL would fail the cast).
        return Str::isUuid($uploadId) ? $this->query()->where('upload_id', $uploadId)->first() : null;
    }

    /**
     * The sweeper candidates: OPEN sessions (initiated|uploading) PLUS stuck
     * Assembled sessions, whose expires_at is at or before $threshold.
     * Returns a Builder so the command chunks it. Backed by the (status, expires_at)
     * index.
     *
     * @return Builder<UploadSession>
     */
    public function sweepable(Carbon $threshold): Builder
    {
        return $this->query()
            ->sweepable($threshold)
            ->orderBy('expires_at');
    }

    /**
     * The number of OPEN (initiated|uploading) sessions an actor currently holds
     * — the count `UploadSessionManager::initiate()` checks
     * against the configured cap BEFORE opening a new session. A null actor id
     * (unattributed/system-minted session) counts as 0 — there is no per-actor
     * bucket to bound.
     */
    public function countActiveForActor(int|string|null $actorId, ?string $actorType): int
    {
        if ($actorId === null) {
            return 0;
        }

        return $this->openSessions()
            ->where('created_by', $actorId)
            ->where('metadata->actor_type', $actorType)
            ->count();
    }

    /** Deferred uploads contribute their acknowledged offset until they declare a total. */
    public function openBytesForDrive(int|string $driveId): int
    {
        $query = $this->openSessions();
        // A consistent read can predate the drive lock under InnoDB REPEATABLE READ.
        if (in_array($this->database->driver(), ['mysql', 'mariadb'], true)) {
            $query->sharedLock();
        }

        return (int) $query
            ->where('drive_id', $driveId)
            ->sum(new Expression('coalesce(total_size_bytes, received_bytes)'));
    }

    /** @return Builder<UploadSession> */
    private function openSessions(): Builder
    {
        return $this->query()->whereIn('status', [UploadStatus::Initiated->value, UploadStatus::Uploading->value]);
    }

    /**
     * @return Builder<UploadSession>
     */
    private function query(): Builder
    {
        $model = $this->driveConfig->model('upload_session');

        return app(TenancyBoundary::class)->constrain($model::query());
    }
}
