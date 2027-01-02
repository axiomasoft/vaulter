<?php

declare(strict_types=1);

namespace Vaulter\Documents\Tests\Unit;

use Closure;
use LogicException;
use Vaulter\Documents\Content\OpaqueContent;
use Vaulter\Documents\Contracts\AtomicDocumentMutation;
use Vaulter\Documents\Contracts\LockedDocumentMutation;
use Vaulter\Documents\Data\Documents\DocumentMutationState;
use Vaulter\Documents\Merge\CommitSnapshotMerge;
use Vaulter\Documents\Tests\TestCase;
use Vaulter\Drive\Models\Drive;
use Vaulter\Drive\Operations\DriveContext;

final class CommitSnapshotMergeTest extends TestCase
{
    private const array BASE = ['blocks' => [['id' => 'a', 'text' => 'A'], ['id' => 'b', 'text' => 'B']]];

    private const array LOCAL = ['blocks' => [['id' => 'a', 'text' => 'A!'], ['id' => 'b', 'text' => 'B']]];

    private const array HEAD = ['blocks' => [['id' => 'a', 'text' => 'A'], ['id' => 'b', 'text' => 'B!']]];

    public function test_locked_merge_uses_authorized_snapshot_and_rechecks_after_rollback(): void
    {
        $locked = $this->createMock(LockedDocumentMutation::class);
        $locked->expects(self::exactly(2))->method('snapshot')->willReturn($this->snapshot());
        $atomic = $this->createStub(AtomicDocumentMutation::class);
        $atomic->method('run')->willReturnCallback(static function (DriveContext $context, int|string $nodeId, Closure $operation) use ($locked): array {
            $operation($locked); // Simulate a transaction retry.

            return $operation($locked);
        });

        $calls = 0;
        $result = new CommitSnapshotMerge(atomicMutation: $atomic)->commitLocked(
            $this->context(), '12', self::BASE, self::LOCAL, self::BASE,
            ['expectedStateVersion' => 7, 'canEdit' => false, 'operationId' => 'retry', 'expectedRemoteRevision' => 1, 'currentRemoteRevision' => 2],
            static function (array $candidate, LockedDocumentMutation $handle) use ($locked, &$calls): array {
                self::assertSame($locked, $handle);
                self::assertSame(['A!', 'B!'], array_column($candidate['blocks'], 'text'));

                return ['attempt' => ++$calls];
            },
        );

        self::assertSame(['attempt' => 2], $result['receipt']);
    }

    public function test_locked_merge_requires_exact_version_before_replay_or_write(): void
    {
        $locked = $this->createStub(LockedDocumentMutation::class);
        $locked->method('snapshot')->willReturn($this->snapshot());
        $atomic = $this->createStub(AtomicDocumentMutation::class);
        $atomic->method('run')->willReturnCallback(static fn (DriveContext $context, int|string $nodeId, Closure $operation) => $operation($locked));
        $merge = new CommitSnapshotMerge(atomicMutation: $atomic);
        foreach ([[], ['expectedStateVersion' => 6], ['expectedStateVersion' => '7']] as $options) {
            $result = $merge->commitLocked($this->context(), '12', self::BASE, self::LOCAL, self::BASE, $options + [
                'operationId' => 'stale',
                'expectedRemoteRevision' => 6,
                'currentRemoteRevision' => 6,
                'receiptLookup' => static fn (): never => self::fail('Unexpected replay'),
            ], static fn (): never => self::fail('Unexpected write'));

            self::assertSame('conflict', $result['decision']);
            self::assertSame('stale_remote_revision', $result['reason']);
        }
    }

    public function test_locked_merge_never_falls_back_to_unlocked_commit(): void
    {
        $this->expectException(LogicException::class);
        (new CommitSnapshotMerge)->commitLocked($this->context(), '12', self::BASE, self::LOCAL, self::HEAD,
            ['canEdit' => true, 'expectedStateVersion' => 7], static fn (): never => self::fail('Unexpected write'));
    }

    public function test_unlocked_merge_requires_explicit_permission_even_for_replay(): void
    {
        $merge = new CommitSnapshotMerge;
        $options = ['operationId' => 'same', 'nodeId' => 12];
        $merge->commit(self::BASE, self::LOCAL, self::HEAD, $options + ['canEdit' => true], static fn (): array => ['id' => 12]);

        foreach ([[], ['canEdit' => false], ['canEdit' => 1], ['canEdit' => null, 'receiptLookup' => static fn (): never => self::fail('Unexpected lookup')]] as $permission) {
            $result = $merge->commit(self::BASE, self::LOCAL, self::HEAD, $options + $permission, static fn (): never => self::fail('Unexpected write'));
            self::assertSame('permission_denied', $result['reason']);
            self::assertArrayNotHasKey('receipt', $result);
        }

        $other = $merge->commit(self::BASE, self::LOCAL, self::HEAD, ['nodeId' => 13, 'canEdit' => true] + $options, static fn (): array => ['id' => 13]);
        self::assertSame(['id' => 13], $other['receipt']);
    }

    private function context(): DriveContext
    {
        $drive = new Drive;
        $drive->setRawAttributes(['id' => 1, 'tenant_id' => null], true);
        $drive->exists = true;

        return DriveContext::system($drive, 'merge test');
    }

    private function snapshot(): DocumentMutationState
    {
        return new DocumentMutationState('12', '34', 'text', 1, 0, 7, 'snapshot', null, false, OpaqueContent::fromArray(self::HEAD));
    }
}
