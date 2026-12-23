<?php

declare(strict_types=1);

use Vaulter\Documents\Merge\CommitSnapshotMerge;

it('rejects stale remote revision or revoked permission before invoking commit callback', function (): void {
    $committer = new CommitSnapshotMerge;
    $called = 0;
    $base = ['blocks' => [['id' => 'a', 'text' => 'А'], ['id' => 'b', 'text' => 'Б']]];
    $local = ['blocks' => [['id' => 'a', 'text' => 'А!'], ['id' => 'b', 'text' => 'Б']]];
    $remote = ['blocks' => [['id' => 'a', 'text' => 'А'], ['id' => 'b', 'text' => 'Б!']]];

    $stale = $committer->commit($base, $local, $remote, [
        'operationId' => 'op-stale',
        'canEdit' => true,
        'expectedRemoteRevision' => 'rev-1',
        'currentRemoteRevision' => 'rev-2',
    ], static function (array $candidate) use (&$called): array {
        $called++;

        return ['id' => 'op-stale'];
    });

    expect($stale['decision'])->toBe('conflict');
    expect($stale['reason'])->toBe('stale_remote_revision');
    expect($called)->toBe(0);

    $denied = $committer->commit($base, $local, $remote, [
        'operationId' => 'op-denied',
        'canEdit' => false,
        'expectedRemoteRevision' => 'rev-2',
        'currentRemoteRevision' => 'rev-2',
    ], static function (array $candidate) use (&$called): array {
        $called++;

        return ['id' => 'op-denied'];
    });

    expect($denied['decision'])->toBe('blocked');
    expect($denied['reason'])->toBe('permission_denied');
    expect($called)->toBe(0);
});

it('replays the stored receipt idempotently for duplicate operationId without re-running commit', function (): void {
    $committer = new CommitSnapshotMerge;
    $called = 0;
    $base = ['blocks' => [['id' => 'a', 'text' => 'А'], ['id' => 'b', 'text' => 'Б']]];
    $local = ['blocks' => [['id' => 'a', 'text' => 'А!'], ['id' => 'b', 'text' => 'Б']]];
    $remote = ['blocks' => [['id' => 'a', 'text' => 'А'], ['id' => 'b', 'text' => 'Б!']]];

    $first = $committer->commit($base, $local, $remote, [
        'operationId' => 'op-idem-1',
        'canEdit' => true,
        'expectedRemoteRevision' => 'rev-1',
        'currentRemoteRevision' => 'rev-1',
    ], static function (array $candidate) use (&$called): array {
        $called++;

        return ['id' => 'op-idem-1', 'revision' => 'rev-2'];
    });

    $retry = $committer->commit($base, $local, $remote, [
        'operationId' => 'op-idem-1',
        'canEdit' => true,
        'expectedRemoteRevision' => 'rev-1',
        'currentRemoteRevision' => 'rev-2', // even if head advanced after our own commit
    ], static function (array $candidate) use (&$called): array {
        $called++;

        return ['id' => 'op-idem-1', 'revision' => 'rev-3'];
    });

    expect($called)->toBe(1);
    expect($first['replayed'])->toBeFalse();
    expect($retry['replayed'])->toBeTrue();
    expect($retry['receipt'])->toBe($first['receipt']);
});
