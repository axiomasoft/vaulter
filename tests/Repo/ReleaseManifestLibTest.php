<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2).'/scripts/release/manifest-lib.php';

function sampleSatelliteManifest(): array
{
    return [
        'schema' => 'vaulter.release/v2',
        'php' => [
            [
                'name' => 'acme/satellite-php',
                'path' => 'packages/php-pkg',
                'split' => 'acme/satellite-php',
                'channel' => 'private',
                'release_line' => 'php-sat',
                'tag_prefix' => 'sat-v',
                'access' => 'restricted',
                'tested_ranges' => ['axiomasoft/vaulter-core' => '^1.0'],
            ],
        ],
        'npm' => [
            [
                'name' => '@acme/sat-runtime',
                'path' => 'packages/runtime',
                'channel' => 'private',
                'release_line' => 'npm-sat-runtime',
                'tag_prefix' => '@acme/sat-runtime@',
                'registry' => 'https://registry.npmjs.org',
                'access' => 'restricted',
                'tested_ranges' => [],
            ],
        ],
        'images' => [
            [
                'name' => 'ghcr.io/acme/sat-runtime',
                'path' => 'packages/runtime',
                'channel' => 'private',
                'release_line' => 'image-sat-runtime',
                'tag_prefix' => 'sat-runtime-v',
                'registry' => 'ghcr.io',
                'access' => 'restricted',
            ],
        ],
        'python' => [
            [
                'name' => 'acme-office-client',
                'path' => 'clients/python',
                'channel' => 'private',
                'release_line' => 'python-client',
                'tag_prefix' => 'client-v',
                'access' => 'restricted',
                'version' => '1.0.0',
            ],
        ],
    ];
}

it('allows shared package path across npm and images and supports optional python entries', function (): void {
    $manifest = sampleSatelliteManifest();

    expect(validateManifest($manifest, requirePublicPhp: false))->toBe([])
        ->and(validateManifest($manifest, requirePublicPhp: true))->toBe(['public PHP set is empty']);

    $manifest['npm'][] = $manifest['npm'][0];
    expect(implode("\n", validateManifest($manifest, requirePublicPhp: false)))
        ->toContain('duplicate path packages/runtime for kind npm');
});

it('routes python tags and checks python artifact qualification', function (): void {
    $manifest = sampleSatelliteManifest();
    $route = routeTag($manifest, 'client-v1.2.3');

    expect($route['kind'])->toBe('python')
        ->and($route['line'])->toBe('python-client')
        ->and($route['version'])->toBe('1.2.3');

    $sha = str_repeat('a', 40);
    $evidence = [
        'schema' => 'vaulter.release-qualification/v1',
        'source_sha' => $sha,
        'ci_gate' => ['sha' => $sha, 'conclusion' => 'success'],
        'release_line' => 'python-client',
        'channel' => 'private',
        'artifacts' => [
            'acme-office-client' => ['version' => '1.2.3'],
        ],
    ];

    expect(qualificationErrors($route, $evidence, $sha, ['acme-office-client' => 'private']))->toBe([]);
});
