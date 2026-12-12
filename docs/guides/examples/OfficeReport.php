<?php

declare(strict_types=1);

namespace App\Office;

use DateTimeImmutable;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Support\Facades\Gate;
use LogicException;
use Vaulter\Collaboration\Review\ReviewCheckpoint;
use Vaulter\Collaboration\Review\ReviewCheckpoints;
use Vaulter\Collaboration\Review\ReviewTarget;
use Vaulter\Documents\Data\Snapshots\DocumentRevisionSnapshot;
use Vaulter\Drive\Contracts\DriveHandle;
use Vaulter\Drive\Enums\Access\Ability;
use Vaulter\EditorPro\Exchange\Data\CreateReleaseInput;
use Vaulter\EditorPro\Exchange\Data\DocumentReleaseData;
use Vaulter\EditorPro\Exchange\ExchangeManager;
use Vaulter\EditorPro\Review\Data\ApprovalSourceInput;
use Vaulter\EditorPro\Review\Data\BindRevisionApprovalInput;
use Vaulter\EditorPro\Review\Data\RevisionApprovalData;
use Vaulter\EditorPro\Review\Enums\ApprovalState;
use Vaulter\EditorPro\Review\ReviewManager;
use Vaulter\Exceptions\VaulterException;
use Vaulter\Sheets\Data\WorkbookProblem;
use Vaulter\Sheets\Operations\DriveWorkbookReviewSource;

/** One signed-off memo with one pinned workbook range. All business decisions belong to the host. */
final readonly class OfficeReport
{
    public const string SYSTEM = 'office-reports';

    public function __construct(
        private ReviewCheckpoints $checkpoints,
        private ReviewManager $review,
        private ExchangeManager $exchange,
        private OfficeReportDesk $desk,
    ) {}

    /** @param array{sheet_id: string, table_id: string, row_ids: list<string>, column_ids: list<string>} $selector */
    public function select(DriveHandle $drive, string $workbook, string $revision, array $selector): ApprovalSourceInput
    {
        $source = $drive->extension(DriveWorkbookReviewSource::class)->freeze(
            $workbook, $revision, $selector['sheet_id'], $selector['table_id'], $selector['row_ids'], $selector['column_ids'],
        );
        foreach ($source['resolvedValue']['cells'] as $cell) {
            if ($cell['calc_error'] !== null) {
                throw new LogicException('Resolve calculation errors before review.');
            }
        }

        return new ApprovalSourceInput(...$source);
    }

    /** Pass the server-stored request and the two selections the user actually previewed. */
    public function assign(
        DriveHandle $author,
        ReviewTarget $ack,
        string $revision,
        int $through,
        ApprovalSourceInput $selection,
        string $request,
        string $reviewer,
        DateTimeImmutable $retainUntil,
    ): ReviewCheckpoint {
        $actor = $author->actor()->authorizable() ?? throw new LogicException('An author is required.');
        Gate::forUser($actor)->authorize('assign-office-report', [
            $author->snapshot()->id, $ack, $revision, $through, $selection, $request, $reviewer, $retainUntil,
        ]);
        if ($retainUntil->getTimestamp() <= now()->getTimestamp()) {
            throw new LogicException('The retention period has ended.');
        }
        // Resolve the expensive calculation before locking. Review locks and checks the immutable source again.
        $source = $this->recheck($author, $selection);
        $input = new BindRevisionApprovalInput(
            self::SYSTEM, $request, $reviewer, sources: [$source], retainUntil: $retainUntil,
        );

        return $this->checkpoints->accept(
            $author->actor(), $ack, $revision, $through,
            function (ReviewCheckpoint $checkpoint, DocumentRevisionSnapshot $memo) use ($author, $input): void {
                $node = $checkpoint->target->nodeId;
                if ($memo->nodeId !== $node || $author->nodes()->find($node)->id !== $node) {
                    throw new LogicException('The memo is outside this drive.');
                }
                $binding = $this->review->approvals($author)->bind($node, $memo, $input);
                $this->desk->register($author->snapshot()->id, $checkpoint, $binding, $input->retainUntil->getTimestamp());
            },
        );
    }

    /** The caller projects the actual signed host decision through Review before requesting a release. */
    public function issue(DriveHandle $publisher, string $node, string $request, string $decisionDigest): DocumentReleaseData
    {
        $approval = $this->approved($publisher, $node, $request, $decisionDigest);
        $actor = $publisher->actor()->authorizable() ?? throw new LogicException('A publisher is required.');
        $gate = Gate::forUser($actor);
        $arguments = [$publisher->snapshot()->id, $node, $approval];
        $gate->authorize('issue-office-report', $arguments);

        return $this->desk->issueOnce($publisher, $approval, function (?string $existing) use (
            $publisher, $node, $approval, $gate, $arguments,
        ): DocumentReleaseData {
            $gate->authorize('issue-office-report', $arguments);
            if ($existing === null) {
                $key = hash('sha256', json_encode([self::SYSTEM, $approval->id, $approval->snapshotDigest], JSON_THROW_ON_ERROR));
                $release = $this->exchange->releases($publisher->withIdempotencyKey($key))->create(
                    $node, $approval->revisionId, new CreateReleaseInput(approvalId: $approval->id),
                );
            } else {
                $release = $this->exchange->releases($publisher)->find($node, $existing);
            }
            $this->matchRelease($approval, $release);
            $gate->authorize('issue-office-report', $arguments);

            return $release;
        });
    }

    public function approved(DriveHandle $drive, string $node, string $request, string $decisionDigest): RevisionApprovalData
    {
        $approval = $this->review->approvals($drive)->findByExternal($node, self::SYSTEM, $request);
        if ($approval === null || $approval->state !== ApprovalState::Approved
            || !hash_equals($approval->snapshotDigest, $decisionDigest) || count($approval->sources) !== 1) {
            throw new LogicException('The selected report is not approved.');
        }
        $this->desk->confirmed($drive, $node, $approval);
        $this->verifySource($drive, $approval);

        return $approval;
    }

    public function verifySource(DriveHandle $drive, RevisionApprovalData $approval): ApprovalSourceInput
    {
        $source = $approval->sources[0] ?? throw new LogicException('Missing selection.');

        return $this->recheck($drive, new ApprovalSourceInput(
            $source->sourceKind, $source->sourceNodeId, $source->sourceRevisionId,
            $source->sourceSelector, $source->resolvedValue, $source->valueSha256,
        ));
    }

    /** Additional edition gate. Readers need the workbook grant but never the private working memo. */
    public function allowsEdition(
        DriveHandle $publisher,
        Authorizable $viewer,
        string $memo,
        string $revision,
        string $releaseId,
    ): bool {
        try {
            if ($publisher->actor()->isSystem()) {
                return false;
            }
            $release = $this->exchange->releases($publisher)->find($memo, $releaseId);
            if ($release->revisionId !== $revision || $release->approvalId === null
                || $release->revokedAt !== null || ($release->expiresAt !== null && $release->expiresAt <= now())
                || count($release->sources) !== 1) {
                return false;
            }
            $row = $this->desk->forRelease($publisher->snapshot()->id, $memo, $release);
            $approval = $this->approved($publisher, $memo, $row->request_id, $row->digest);
            $this->matchRelease($approval, $release);
            $source = $release->sources[0];
            $reader = $publisher->actingAs($viewer);
            $node = $reader->nodes()->find($source->sourceNodeId);
            if ($node->trashedAt !== null || !($reader->nodes()->abilities($node)->flags[Ability::Download->value] ?? false)) {
                return false;
            }
            $this->recheck($reader, new ApprovalSourceInput(
                $source->sourceKind, $source->sourceNodeId, $source->sourceRevisionId,
                $source->sourceSelector, $source->resolvedPayload, $source->valueSha256,
            ));

            return true;
        } catch (VaulterException|WorkbookProblem|LogicException) {
            return false;
        }
    }

    /**
     * Internal reader for OfficePublications::report, after both audience checks.
     *
     * @return array{stream: resource, size: int, sha256: string}
     */
    public function openIssued(DriveHandle $publisher, string $node, string $revision, string $releaseId): array
    {
        $releases = $this->exchange->releases($publisher);
        $release = $releases->find($node, $releaseId);
        $row = $this->desk->forRelease($publisher->snapshot()->id, $node, $release);
        if ($release->revisionId !== $revision || $release->artifactBytes < 1 || $release->artifactBytes > 67_108_864) {
            throw new LogicException('Invalid report attachment.');
        }
        $this->matchRelease($this->approved($publisher, $node, $row->request_id, $row->digest), $release);
        $download = $releases->download($node, $releaseId);
        if ($download->sha256 !== $row->artifact_sha256) {
            fclose($download->stream);
            throw new LogicException('Report digest changed.');
        }

        return ['stream' => $download->stream, 'size' => $release->artifactBytes, 'sha256' => $row->artifact_sha256];
    }

    public function matchRelease(RevisionApprovalData $approval, DocumentReleaseData $release): void
    {
        $expected = $approval->sources[0] ?? null;
        $actual = $release->sources[0] ?? null;
        if ($release->recipientSubject !== null || $release->format->value !== 'docx' || $release->revokedAt !== null || ($release->expiresAt !== null && $release->expiresAt <= now())
            || $approval->state !== ApprovalState::Approved || $release->approvalId !== $approval->id
            || $release->documentId !== $approval->documentId || $release->revisionId !== $approval->revisionId
            || count($approval->sources) !== 1 || count($release->sources) !== 1 || $actual === null || $expected === null
            || $actual->sourceKind !== $expected->sourceKind || $actual->sourceRevisionId !== $expected->sourceRevisionId
            || $actual->sourceNodeId !== $expected->sourceNodeId || !hash_equals($expected->valueSha256, $actual->valueSha256)
            || !$this->sameSelector($actual->sourceSelector, $expected->sourceSelector)
            || ($actual->resolvedPayload['calculated_position'] ?? null) !== ($expected->resolvedValue['calculated_position'] ?? null)) {
            throw new LogicException('The release does not match the reviewed material.');
        }
    }

    /** @param array<string, mixed> $left
     * @param array<string, mixed> $right
     */
    private function sameSelector(array $left, array $right): bool
    {
        ksort($left);
        ksort($right);

        return $left === $right;
    }

    private function recheck(DriveHandle $drive, ApprovalSourceInput $selected): ApprovalSourceInput
    {
        if ($selected->sourceKind !== 'sheets.workbook_revision' || $selected->sourceRevisionId === null) {
            throw new LogicException('A pinned workbook revision is required.');
        }
        $fresh = $this->select($drive, $selected->sourceNodeId, $selected->sourceRevisionId, $selected->sourceSelector);
        if (!hash_equals($selected->valueSha256, $fresh->valueSha256)
            || ($selected->resolvedValue['calculated_position'] ?? null) !== $fresh->resolvedValue['calculated_position']) {
            throw new LogicException('Reopen the workbook selection.');
        }

        return $fresh;
    }
}
