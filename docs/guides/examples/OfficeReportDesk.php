<?php

declare(strict_types=1);

namespace App\Office;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Gate;
use LogicException;
use Vaulter\Collaboration\Review\ReviewCheckpoint;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Documents\Facades\Documents;
use Vaulter\Drive\Contracts\DriveHandle;
use Vaulter\EditorPro\Exchange\Data\DocumentReleaseData;
use Vaulter\EditorPro\Review\Data\RecordApprovalOutcomeInput;
use Vaulter\EditorPro\Review\Data\RevisionApprovalData;
use Vaulter\EditorPro\Review\Enums\ApprovalState;
use Vaulter\EditorPro\Review\ReviewManager;

/** Host authority for the single-tenant pilot. All writes share the Vaulter connection. */
final readonly class OfficeReportDesk
{
    public function __construct(private VaulterDatabase $database, private ReviewManager $review) {}

    /** Only call from the accepted checkpoint callback, inside the original transaction. */
    public function register(string $drive, ReviewCheckpoint $checkpoint, RevisionApprovalData $approval, int $until): void
    {
        $ack = $checkpoint->target;
        if ($checkpoint->status !== 'accepted' || $checkpoint->revisionId !== $approval->revisionId
            || $checkpoint->coveredThrough < $ack->sequence || $approval->state !== ApprovalState::Pending
            || $this->database->connection()->transactionLevel() < 1) {
            throw new LogicException('No confirmed assignment.');
        }
        $row = [
            'approval' => $approval->id, 'drive' => $drive, 'request_id' => $approval->externalAssignmentId,
            'memo' => $ack->nodeId, 'revision' => $approval->revisionId, 'state_version' => $checkpoint->stateVersion,
            'generation' => $ack->generation, 'ack_seq' => $ack->sequence, 'update_id' => strtolower($ack->updateId),
            'update_hash' => strtolower($ack->sha256), 'covered_through' => $checkpoint->coveredThrough,
            'digest' => $approval->snapshotDigest, 'retain_until' => $until, 'reviewer' => $approval->assigneeSubject,
            'version' => $approval->sourceVersion, 'state' => $approval->state->value, 'event_hash' => $approval->eventHash,
        ];
        $this->requests()->insertOrIgnore($row);
        if ($this->requests()->where($row)->lockForUpdate()->first() === null) {
            throw new LogicException('This request already has a different checkpoint.');
        }
    }

    /** @return array{memo: array<string, mixed>, source: array<string, mixed>, revision: string, version: int, proof: string} */
    public function preview(DriveHandle $viewer, string $memo, string $request): array
    {
        $current = $this->requests()->where([
            'drive' => $viewer->snapshot()->id, 'memo' => $memo, 'request_id' => $request,
        ])->first();
        if (!$current || $current->reviewer !== self::subject($viewer) || $current->state !== ApprovalState::Pending->value
            || (int) $current->retain_until <= now()->getTimestamp()) {
            throw new LogicException('Assignment unavailable.');
        }
        Gate::forUser($viewer->actor()->authorizable())->authorize('review-office-report', [$current]);
        $approval = $this->review->approvals($viewer)->findByExternal($memo, OfficeReport::SYSTEM, $request);
        if ($approval === null || !$this->matches($current, $approval) || count($approval->sources) !== 1) {
            throw new LogicException('Refresh the assignment.');
        }
        $snapshot = Documents::in($viewer)->content($memo, $current->revision);
        if ($snapshot->revision?->id !== $current->revision || $snapshot->revision->stateVersion !== (int) $current->state_version
            || $snapshot->contentHash !== $snapshot->content->contentHash()) {
            throw new LogicException('The confirmed text is unavailable.');
        }
        $source = app(OfficeReport::class)->verifySource($viewer, $approval);
        $proof = hash_hmac('sha256', json_encode([
            $current->drive, $current->approval, $current->reviewer, $current->version, $current->digest,
            $current->event_hash, $snapshot->contentHash, $source->valueSha256, $current->covered_through,
        ], JSON_THROW_ON_ERROR), config('app.key'));

        return [
            'memo' => $snapshot->content->toArray(), 'source' => $source->resolvedValue, 'revision' => $current->revision,
            'version' => (int) $current->version, 'proof' => $proof,
        ];
    }

    public function vote(
        DriveHandle $projector,
        DriveHandle $viewer,
        string $memo,
        string $request,
        string $proof,
        ApprovalState $decision,
    ): void {
        if (!in_array($decision, [ApprovalState::Approved, ApprovalState::Rejected], true)
            || $projector->snapshot()->id !== $viewer->snapshot()->id) {
            throw new LogicException('Invalid decision.');
        }
        $this->transition($projector, $memo, $request, null, $decision, self::subject($viewer), $viewer, $proof);
    }

    public function reassign(DriveHandle $author, string $memo, string $request, int $version, string $next): void
    {
        if (trim($next) === '') {
            throw new LogicException('Select a reviewer.');
        }
        $this->transition($author, $memo, $request, $version, ApprovalState::Pending, $next);
    }

    public function confirmed(DriveHandle $drive, string $memo, RevisionApprovalData $approval): object
    {
        $row = $this->requests()->where(['approval' => $approval->id, 'drive' => $drive->snapshot()->id, 'memo' => $memo])->first();
        if (!$row || $row->state !== ApprovalState::Approved->value || $row->voter !== $row->reviewer
            || !$this->matches($row, $approval)) {
            throw new LogicException('Missing host decision.');
        }

        return $row;
    }

    public function forRelease(string $drive, string $memo, DocumentReleaseData $release): object
    {
        return $this->requests()->where([
            'drive' => $drive, 'memo' => $memo, 'approval' => $release->approvalId,
            'release_id' => $release->id, 'artifact_sha256' => $release->artifactSha256,
        ])->first() ?? throw new LogicException('Missing release decision.');
    }

    /** Commit a single publisher claim before conversion. An unknown outcome requires reconciliation. */
    public function reserve(DriveHandle $publisher, RevisionApprovalData $approval): void
    {
        $subject = self::subject($publisher);
        if (strlen($subject) > 255 || $this->database->connection()->transactionLevel() !== 0
            || $this->requests()->where([
                'drive' => $publisher->snapshot()->id, 'approval' => $approval->id,
                'state' => ApprovalState::Approved->value, 'digest' => $approval->snapshotDigest,
                'version' => $approval->sourceVersion, 'event_hash' => $approval->eventHash,
            ])->whereNull('publisher')->whereNull('release_id')->where('retain_until', '>', now()->getTimestamp())
                ->update(['publisher' => $subject]) !== 1) {
            throw new LogicException('Check the existing issue request before publishing.');
        }
    }

    public function issued(DocumentReleaseData $release): void
    {
        if ($release->recipientSubject !== null || $release->format->value !== 'docx' || $release->approvalId === null
            || $release->revokedAt !== null || ($release->expiresAt !== null && $release->expiresAt <= now())) {
            throw new LogicException('Expected an active approved report.');
        }
        $rows = $this->requests()->where([
            'approval' => $release->approvalId, 'state' => ApprovalState::Approved->value,
            'publisher' => $release->createdBySubject, 'revision' => $release->revisionId,
        ]);
        $result = ['release_id' => $release->id, 'artifact_sha256' => $release->artifactSha256];
        (clone $rows)->whereNull('release_id')->update($result);
        if (!$rows->where($result)->exists()) {
            throw new LogicException('Reconcile the existing release before publishing.');
        }
    }

    private function transition(
        DriveHandle $writer,
        string $memo,
        string $request,
        ?int $version,
        ApprovalState $state,
        string $reviewer,
        ?DriveHandle $viewer = null,
        ?string $proof = null,
    ): void {
        $this->database->transaction(function (Connection $db) use ($writer, $memo, $request, $version, $state, $reviewer, $viewer, $proof): void {
            $rows = $db->table('office_report_requests')->where([
                'drive' => $writer->snapshot()->id, 'memo' => $memo, 'request_id' => $request,
            ]);
            $row = (clone $rows)->lockForUpdate()->first();
            if ($state->isTerminal()) {
                if ($viewer === null || $proof === null) {
                    throw new LogicException('Missing reviewer.');
                }
                $preview = $this->preview($viewer, $memo, $request);
                if (!hash_equals($preview['proof'], $proof)) {
                    throw new LogicException('Refresh the assignment.');
                }
                $version = $preview['version'];
            }
            if (!$row || $row->state !== ApprovalState::Pending->value || (int) $row->version !== $version
                || (int) $row->retain_until <= now()->getTimestamp() || ($state->isTerminal() && $row->reviewer !== $reviewer)) {
                throw new LogicException('The assignment changed.');
            }
            $actor = $writer->actor()->authorizable() ?? throw new LogicException('An authenticated projector is required.');
            Gate::forUser($actor)->authorize($state->isTerminal() ? 'project-office-vote' : 'reassign-office-report', [$row, $reviewer]);
            $port = $this->review->approvals($writer);
            $previous = $port->findByExternal($memo, OfficeReport::SYSTEM, $request);
            if (!$previous || !$this->matches($row, $previous)) {
                throw new LogicException('Review no longer matches the host.');
            }
            $hash = hash('sha256', json_encode([$row->approval, $row->digest, $row->event_hash, $version + 1, $reviewer, $state->value], JSON_THROW_ON_ERROR));
            $saved = $port->recordOutcome($memo, $row->approval, new RecordApprovalOutcomeInput($state, $version + 1, $hash, $reviewer));
            if ($saved->state !== $state || $saved->eventHash !== $hash || $saved->sourceVersion !== $version + 1) {
                throw new LogicException('Conflicting Review result.');
            }
            $rows->update([
                'reviewer' => $reviewer, 'version' => $version + 1, 'state' => $state->value,
                'event_hash' => $hash, 'voter' => $state->isTerminal() ? $reviewer : null,
            ]);
        });
    }

    private function matches(object $row, RevisionApprovalData $approval): bool
    {
        return $approval->id === $row->approval && $approval->revisionId === $row->revision
            && $approval->snapshotDigest === $row->digest && $approval->eventHash === $row->event_hash
            && $approval->assigneeSubject === $row->reviewer && $approval->sourceVersion === (int) $row->version
            && $approval->state->value === $row->state;
    }

    private function requests(): Builder
    {
        return $this->database->connection()->table('office_report_requests')->useWritePdo();
    }

    private static function subject(DriveHandle $drive): string
    {
        $actor = $drive->actor()->ref();
        if ($actor->type === null || $actor->id === null) {
            throw new LogicException('The reviewer must be a named user.');
        }

        return $actor->type.':'.$actor->id;
    }
}
