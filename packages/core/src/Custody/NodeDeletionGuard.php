<?php

declare(strict_types=1);

namespace Vaulter\Custody;

use DateTimeImmutable;
use DateTimeZone;
use Packman\Attributes\Internal;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Deterministic custody guard enforcing statutory 402-FZ / 125-FZ retention holds.
 *
 * Rejects DELETE/purge, overwriting sealed archive revisions with a new version,
 * superseding a held revision, and restoring an older revision with HTTP 423 Locked
 * (`ERR_LEGAL_HOLD` / `vaulter.custody.retention_locked`) whenever:
 * - `litigation_hold === true`,
 * - an open-ended event-driven profile is active (`retention_until === null` with no release event), or
 * - `retention_until > nowUtc`.
 *
 * Append-only archival signature restamping (`.sig.vN` stored as a separate CAS evidence node)
 * is explicitly permitted without mutating sealed archive bytes.
 */
#[Internal]
final readonly class NodeDeletionGuard
{
    public const int HTTP_STATUS_LOCKED = 423;

    public const string ERROR_CODE = 'ERR_LEGAL_HOLD';

    public const string PROBLEM_CODE = 'vaulter.custody.retention_locked';

    public const string OPERATION_DELETE = 'delete';

    public const string OPERATION_PURGE = 'purge';

    public const string OPERATION_COMMIT_NEW_VERSION = 'commit_new_version';

    public const string OPERATION_SUPERSEDE_REVISION = 'supersede_revision';

    public const string OPERATION_RESTORE_REVISION = 'restore_revision';

    /**
     * Evaluate whether a custody-controlled node/revision is currently locked.
     *
     * @param array{
     *     retention_profile?: ?string,
     *     retention_until?: DateTimeImmutable|string|null,
     *     litigation_hold?: bool,
     *     open_ended_until_event?: bool,
     *     event_released_at?: DateTimeImmutable|string|null,
     *     anchor_at?: DateTimeImmutable|string|null
     * } $custodyState
     * @return array{
     *     locked: bool,
     *     http_status: int,
     *     error_code: ?string,
     *     problem_code: ?string,
     *     reason: ?string,
     *     profile_code: ?string,
     *     retention_until: ?string
     * }
     */
    public function evaluate(array $custodyState, ?DateTimeImmutable $nowUtc = null): array
    {
        $utc = new DateTimeZone('UTC');
        $now = ($nowUtc ?? new DateTimeImmutable('now', $utc))->setTimezone($utc);

        $rawProfile = $custodyState['retention_profile'] ?? null;
        $profileCode = $rawProfile !== null && trim($rawProfile) !== ''
            ? trim($rawProfile)
            : null;
        $profile = $profileCode !== null ? RetentionProfileRegistry::get($profileCode) : null;

        $litigationHold = ($custodyState['litigation_hold'] ?? false) || ($profile !== null && $profile['litigation_hold']);
        $eventReleasedAt = self::parseUtc($custodyState['event_released_at'] ?? null);
        $retainUntil = self::parseUtc($custodyState['retention_until'] ?? null);
        $anchorAt = self::parseUtc($custodyState['anchor_at'] ?? null);

        if ($retainUntil === null && $profile !== null) {
            if ($profile['kind'] === 'calendar' && $anchorAt !== null) {
                $retainUntil = RetentionProfileRegistry::computeRetainUntil($profile['code'], $anchorAt);
            } elseif ($profile['kind'] === 'event_driven' && $eventReleasedAt !== null) {
                $retainUntil = RetentionProfileRegistry::computeRetainUntil($profile['code'], $anchorAt ?? $eventReleasedAt, $eventReleasedAt);
            }
        }

        $openEnded = ($custodyState['open_ended_until_event'] ?? false)
            || ($profile !== null && $profile['open_ended_until_event'] && $eventReleasedAt === null && $retainUntil === null);

        if ($litigationHold) {
            return $this->lockedDecision('litigation_hold_active', $profileCode, $retainUntil);
        }

        if ($openEnded && $retainUntil === null) {
            return $this->lockedDecision('open_ended_event_hold_active', $profileCode, null);
        }

        if ($retainUntil !== null && $retainUntil > $now) {
            return $this->lockedDecision('retention_horizon_active', $profileCode, $retainUntil);
        }

        return [
            'locked' => false,
            'http_status' => 200,
            'error_code' => null,
            'problem_code' => null,
            'reason' => null,
            'profile_code' => $profileCode,
            'retention_until' => $retainUntil?->format(DateTimeImmutable::ATOM),
        ];
    }

    /**
     * Assert that deleting or purging the node/revision is permitted.
     *
     * @param array{
     *     retention_profile?: ?string,
     *     retention_until?: DateTimeImmutable|string|null,
     *     litigation_hold?: bool,
     *     open_ended_until_event?: bool,
     *     event_released_at?: DateTimeImmutable|string|null,
     *     anchor_at?: DateTimeImmutable|string|null
     * } $custodyState
     *
     * @throws HttpException with HTTP 423 Locked when a legal hold or retention horizon is active.
     */
    public function assertDeletable(array $custodyState, ?DateTimeImmutable $nowUtc = null): void
    {
        $this->assertAllowed($custodyState, self::OPERATION_DELETE, $nowUtc);
    }

    /**
     * Assert that committing or superseding a file revision is permitted.
     *
     * Archival CAdES-A restamping MUST write `.sig.vN` as a separate append-only CAS evidence
     * node (`$appendOnlyEvidence = true` and `$artifactName` matching `.sig.vN`), never overwriting
     * sealed archival XML or signature bytes.
     *
     * @param array{
     *     retention_profile?: ?string,
     *     retention_until?: DateTimeImmutable|string|null,
     *     litigation_hold?: bool,
     *     open_ended_until_event?: bool,
     *     event_released_at?: DateTimeImmutable|string|null,
     *     anchor_at?: DateTimeImmutable|string|null
     * } $custodyState
     *
     * @throws HttpException with HTTP 423 Locked when mutation is blocked by an active hold.
     */
    public function assertRevisionCommitAllowed(
        array $custodyState,
        ?DateTimeImmutable $nowUtc = null,
        ?string $artifactName = null,
        bool $appendOnlyEvidence = false,
        string $operation = self::OPERATION_COMMIT_NEW_VERSION,
    ): void {
        if ($appendOnlyEvidence && self::isAppendOnlyEvidenceArtifact($artifactName)) {
            return;
        }

        $this->assertAllowed($custodyState, $operation, $nowUtc);
    }

    /**
     * Assert that restoring a previous file revision onto a node is permitted.
     *
     * @param array{
     *     retention_profile?: ?string,
     *     retention_until?: DateTimeImmutable|string|null,
     *     litigation_hold?: bool,
     *     open_ended_until_event?: bool,
     *     event_released_at?: DateTimeImmutable|string|null,
     *     anchor_at?: DateTimeImmutable|string|null
     * } $custodyState
     *
     * @throws HttpException with HTTP 423 Locked when restore is blocked by an active hold.
     */
    public function assertRevisionRestoreAllowed(array $custodyState, ?DateTimeImmutable $nowUtc = null): void
    {
        $this->assertAllowed($custodyState, self::OPERATION_RESTORE_REVISION, $nowUtc);
    }

    /**
     * Check whether an artifact filename represents a valid append-only CAdES-A restamped
     * cryptographic evidence file (`.sig.v1`, `.sig.v2`, ...).
     */
    public static function isAppendOnlyEvidenceArtifact(?string $artifactName): bool
    {
        if ($artifactName === null) {
            return false;
        }

        return preg_match('/\.sig\.v[1-9][0-9]*\z/i', trim($artifactName)) === 1;
    }

    /**
     * Extract normalized custody state from a node's `properties` array.
     *
     * @param  array<string, mixed>|null  $properties
     * @return array{
     *     retention_profile?: ?string,
     *     retention_until?: ?string,
     *     litigation_hold?: bool,
     *     open_ended_until_event?: bool,
     *     event_released_at?: ?string,
     *     anchor_at?: ?string
     * }
     */
    public static function extractFromProperties(?array $properties): array
    {
        if ($properties === null || ! isset($properties['custody']) || ! is_array($properties['custody'])) {
            return [];
        }

        /** @var array<string, mixed> $raw */
        $raw = $properties['custody'];
        $state = [];

        foreach (['retention_profile', 'retention_until', 'event_released_at', 'anchor_at'] as $key) {
            if (isset($raw[$key]) && is_string($raw[$key]) && trim($raw[$key]) !== '') {
                $state[$key] = trim($raw[$key]);
            }
        }
        if (array_key_exists('litigation_hold', $raw)) {
            $state['litigation_hold'] = filter_var($raw['litigation_hold'], FILTER_VALIDATE_BOOL);
        }
        if (array_key_exists('open_ended_until_event', $raw)) {
            $state['open_ended_until_event'] = filter_var($raw['open_ended_until_event'], FILTER_VALIDATE_BOOL);
        }

        return $state;
    }

    /**
     * @param array{
     *     retention_profile?: ?string,
     *     retention_until?: DateTimeImmutable|string|null,
     *     litigation_hold?: bool,
     *     open_ended_until_event?: bool,
     *     event_released_at?: DateTimeImmutable|string|null,
     *     anchor_at?: DateTimeImmutable|string|null
     * } $custodyState
     */
    private function assertAllowed(array $custodyState, string $operation, ?DateTimeImmutable $nowUtc): void
    {
        $decision = $this->evaluate($custodyState, $nowUtc);
        if (! $decision['locked']) {
            return;
        }

        $profile = $decision['profile_code'] ?? 'unspecified';
        $until = $decision['retention_until'] ?? 'open-ended';

        throw new HttpException(
            statusCode: self::HTTP_STATUS_LOCKED,
            message: sprintf(
                '%s (%s): operation [%s] blocked by active statutory retention hold [profile=%s, retain_until=%s, reason=%s].',
                self::ERROR_CODE,
                self::PROBLEM_CODE,
                $operation,
                $profile,
                $until,
                $decision['reason'] ?? 'locked',
            ),
            headers: [
                'X-Vaulter-Error-Code' => self::ERROR_CODE,
                'X-Vaulter-Problem-Code' => self::PROBLEM_CODE,
            ],
            code: self::HTTP_STATUS_LOCKED,
        );
    }

    /**
     * @return array{
     *     locked: true,
     *     http_status: 423,
     *     error_code: string,
     *     problem_code: string,
     *     reason: string,
     *     profile_code: ?string,
     *     retention_until: ?string
     * }
     */
    private function lockedDecision(string $reason, ?string $profileCode, ?DateTimeImmutable $retainUntil): array
    {
        return [
            'locked' => true,
            'http_status' => self::HTTP_STATUS_LOCKED,
            'error_code' => self::ERROR_CODE,
            'problem_code' => self::PROBLEM_CODE,
            'reason' => $reason,
            'profile_code' => $profileCode,
            'retention_until' => $retainUntil?->format(DateTimeImmutable::ATOM),
        ];
    }

    private static function parseUtc(DateTimeImmutable|string|null $value): ?DateTimeImmutable
    {
        if ($value === null) {
            return null;
        }
        $utc = new DateTimeZone('UTC');
        if ($value instanceof DateTimeImmutable) {
            return $value->setTimezone($utc);
        }

        $trimmed = trim($value);
        if ($trimmed === '') {
            return null;
        }

        return (new DateTimeImmutable($trimmed, $utc))->setTimezone($utc);
    }
}
