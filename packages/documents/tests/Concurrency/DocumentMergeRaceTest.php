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
        'canEdit' => true,
        'expectedRemoteRevision' => 'rev-1',
        'currentRemoteRevision' => 'rev-2',
    ], static function (array $candidate) use (&$called): array {
        $called++;

        return ['id' => 'op-1'];
    });

    expect($stale['decision'])->toBe('conflict');
    expect($stale['reason'])->toBe('stale_remote_revision');
    expect($called)->toBe(0);

    $denied = $committer->commit($base, $local, $remote, [
        'canEdit' => false,
        'expectedRemoteRevision' => 'rev-2',
        'currentRemoteRevision' => 'rev-2',
    ], static function (array $candidate) use (&$called): array {
        $called++;

        return ['id' => 'op-2'];
    });

    expect($denied['decision'])->toBe('blocked');
    expect($denied['reason'])->toBe('permission_denied');
    expect($called)->toBe(0);
});
