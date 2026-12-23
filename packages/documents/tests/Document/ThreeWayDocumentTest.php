<?php

declare(strict_types=1);

use Vaulter\Documents\Merge\ThreeWayDocument;

it('reproduces all 40 MG03 contract cases', function (): void {
    $candidates = [
        getenv('MG03_CONTRACT_PATH') ?: null,
        dirname(__DIR__, 4).'/plan/office-next/examples/contracts/MG03.json',
        '/home/vostrikov/projects/packages/vaulter/plan/office-next/examples/contracts/MG03.json',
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
