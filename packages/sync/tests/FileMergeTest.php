<?php

declare(strict_types=1);

use Vaulter\Sync\Merge\FileMergeOwner;

it('matches all MG08.json contract cases deterministically without mutating inputs', function (): void {
    $path = __DIR__.'/../../../plan/office-next/examples/contracts/MG08.json';
    $raw = file_get_contents($path);
    expect($raw)->not->toBeFalse();

    /** @var list<array{id: string, base: array<string, mixed>, local: array<string, mixed>, remote: array<string, mixed>, expected: array<string, mixed>}> $cases */
    $cases = json_decode((string) $raw, true, 512, JSON_THROW_ON_ERROR);
    expect($cases)->toHaveCount(20);

    $owner = new FileMergeOwner();

    foreach ($cases as $case) {
        $baseBefore = $case['base'];
        $localBefore = $case['local'];
        $remoteBefore = $case['remote'];

        $actual = $owner->compare($case['base'], $case['local'], $case['remote']);
        $repeated = $owner->compare($case['base'], $case['local'], $case['remote']);

        expect($case['base'])->toBe($baseBefore);
        expect($case['local'])->toBe($localBefore);
        expect($case['remote'])->toBe($remoteBefore);
        expect($actual)->toBe($repeated);
        expect($actual)->toBe($case['expected'], "Failed case {$case['id']}");
    }
});
