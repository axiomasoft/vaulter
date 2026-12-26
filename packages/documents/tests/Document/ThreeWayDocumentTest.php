<?php

declare(strict_types=1);

use Vaulter\Documents\Merge\ThreeWayDocument;

it('reproduces all 40 MG03 contract cases', function (): void {
    $bundled = dirname(__DIR__).'/Fixtures/MG03.json';
    $monorepo = dirname(__DIR__, 4).'/contracts/merge/MG03.json';

    if (is_file($monorepo) && is_file($bundled)) {
        expect(hash_file('sha256', $bundled))->toBe(
            hash_file('sha256', $monorepo),
            'Bundled documents MG03 fixture must stay byte-identical to contracts/merge/MG03.json',
        );
    }

    $candidates = [
        getenv('MG03_CONTRACT_PATH') ?: null,
        $bundled,
        $monorepo,
    ];
    $path = null;
    foreach ($candidates as $candidate) {
        if (is_string($candidate) && is_file($candidate)) {
            $path = $candidate;
            break;
        }
    }
    expect($path)->not->toBeNull();

    /** @var list<array<string, mixed>> $cases */
    $cases = json_decode((string) file_get_contents((string) $path), true, 512, JSON_THROW_ON_ERROR);
    expect($cases)->toHaveCount(40);

    $merger = new ThreeWayDocument;
    foreach ($cases as $case) {
        $actual = $merger->merge($case['base'], $case['local'], $case['remote']);
        $expected = $case['expected'];

        expect($actual['decision'])->toBe($expected['decision'], $case['id']);
        if (array_key_exists('reason', $expected)) {
            expect($actual['reason'] ?? null)->toBe($expected['reason'], $case['id']);
        }
        if (array_key_exists('artifact', $expected)) {
            expect($actual['artifact'] ?? null)->toBe($expected['artifact'], $case['id']);
        }
        if (array_key_exists('candidate', $expected)) {
            expect($actual['candidate'] ?? null)->toBe($expected['candidate'], $case['id']);
        } else {
            expect($actual)->not->toHaveKey('candidate', $case['id']);
        }
        if (array_key_exists('anchors', $expected)) {
            expect($actual['anchors'] ?? null)->toBe($expected['anchors'], $case['id']);
        }
        if (array_key_exists('detached', $expected)) {
            expect($actual['detached'] ?? null)->toBe($expected['detached'], $case['id']);
        }
        if (array_key_exists('suggestions', $expected)) {
            expect($actual['suggestions'] ?? null)->toBe($expected['suggestions'], $case['id']);
        }
        $actualConflictCodes = array_column($actual['conflicts'], 'code');
        $expectedConflictCodes = array_column($expected['conflicts'], 'code');
        expect($actualConflictCodes)->toBe($expectedConflictCodes, $case['id']);
        expect($actual['losses'])->toBe($expected['losses'], $case['id']);
    }
});

it('rejects invalid snapshot data before reporting a no-op or committing', function (): void {
    $merger = new ThreeWayDocument;
    $snapshot = ['blocks' => [['id' => 'a', 'text' => 'A']]];
    foreach ([
        ['blocks' => 'invalid'],
        ['blocks' => [['id' => 'a', 'marks' => [[1, '2', 'bold']]]]],
        ['anchors' => [['note', 'a', 2, 1]]],
        ['suggestions' => [['suggestion', 'a']]],
    ] as $invalid) {
        $result = $merger->merge($snapshot, $snapshot, $invalid + $snapshot);
        expect($result['decision'])->toBe('blocked')->and($result)->not->toHaveKey('candidate');
    }
});
