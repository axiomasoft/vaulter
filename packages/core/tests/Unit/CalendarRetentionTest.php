<?php

declare(strict_types=1);

use Vaulter\Custody\NodeDeletionGuard;

it('locks existing calendar profiles without a retention horizon', function (string $profile): void {
    $decision = (new NodeDeletionGuard)->evaluate(['retention_profile' => $profile]);

    expect($decision)->toMatchArray([
        'locked' => true,
        'http_status' => 423,
        'problem_code' => 'retention_locked',
        'reason' => 'retention_anchor_missing',
        'profile_code' => $profile,
        'retention_until' => null,
    ]);
})->with(['STD_5Y', 'HR_50Y']);

it('requires either date when writing calendar profiles', function (): void {
    $state = ['retention_profile' => 'STD_5Y'];

    expect(fn () => NodeDeletionGuard::validateRawCustodyNamespace($state))
        ->toThrow(InvalidArgumentException::class, 'anchor_at or retention_until');

    foreach (['anchor_at', 'retention_until'] as $date) {
        NodeDeletionGuard::validateRawCustodyNamespace($state + [$date => '2030-01-01T00:00:00Z']);
    }
});
