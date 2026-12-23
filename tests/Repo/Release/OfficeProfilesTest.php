<?php

declare(strict_types=1);

use Illuminate\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

// Only public files are available when CI checks out vaulter by itself.
function officeFixture(?Closure $mutate = null, array $args = ['--office'], ?Closure $mutateSource = null): array
{
    $root = dirname(__DIR__, 3);
    $office = json_decode(file_get_contents($root.'/release/office-profiles.json'), true, flags: JSON_THROW_ON_ERROR);
    $manifests = ['vaulter' => json_decode(file_get_contents($root.'/release/packages.json'), true, flags: JSON_THROW_ON_ERROR)];
    $repos = [
        'realtime-office' => 'vaulter-collaboration',
        'spreadsheet-office' => 'vaulter-sheets',
        'regulated-review-office' => 'vaulter-editor-pro',
        'full-ai-office' => 'vaulter-ai',
    ];
    foreach ($repos as $profile => $repo) {
        $manifest = ['schema' => 'vaulter.release/v2', 'php' => [], 'npm' => [], 'images' => []];
        foreach ($office['profiles'][$profile]['packages'] as $kind => $names) {
            foreach ($names as $name) {
                $id = hash('crc32b', $name);
                $manifest[$kind][] = [
                    'name' => $name, 'path' => "packages/{$id}", 'channel' => 'private',
                    'release_line' => "line-{$id}", 'tag_prefix' => "tag-{$id}-",
                    'access' => 'restricted', 'registry' => 'registry.example', 'split' => $name,
                    'tested_ranges' => $kind === 'php' ? ['axiomasoft/vaulter-core' => '^1.0'] : [],
                ];
            }
        }
        $manifests[$repo] = $manifest;
    }

    $files = new Filesystem;
    $workspace = sys_get_temp_dir().'/office-profiles-'.bin2hex(random_bytes(12));
    mkdir($workspace, 0700);
    try {
        $mutate?->__invoke($office, $manifests);
        foreach ($manifests as $repo => $manifest) {
            $dir = "{$workspace}/{$repo}";
            mkdir($dir.'/release', 0700, true);
            file_put_contents($dir.'/release/packages.json', json_encode($manifest, JSON_THROW_ON_ERROR));
            foreach (['php', 'npm', 'images', 'python'] as $kind) {
                foreach ($manifest[$kind] ?? [] as $entry) {
                    $path = $entry['path'];
                    mkdir($dir.'/'.$path, 0700, true);
                    if (in_array($kind, ['php', 'npm'], true)) {
                        $file = $path.($kind === 'php' ? '/composer.json' : '/package.json');
                        $bytes = $repo === 'vaulter' ? file_get_contents($root.'/'.$file) : json_encode(['name' => $entry['name']]);
                        if ($mutateSource !== null) {
                            $source = json_decode($bytes, true, flags: JSON_THROW_ON_ERROR);
                            $mutateSource($source);
                            $bytes = json_encode($source, JSON_THROW_ON_ERROR);
                        }
                        file_put_contents($dir.'/'.$file, $bytes);
                    }
                }
            }
        }
        file_put_contents($workspace.'/vaulter/release/office-profiles.json', json_encode($office, JSON_THROW_ON_ERROR));
        $process = new Process([PHP_BINARY, $root.'/scripts/release/check-ecosystem-manifests.php', '--json', "--root={$workspace}", ...$args]);
        $process->setTimeout(5);
        $exit = $process->run();
        expect($process->getErrorOutput())->toBe('');
        $result = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        expect($exit)->toBe($result['ok'] ? 0 : 1);

        return $result;
    } finally {
        $files->deleteDirectory($workspace);
    }
}

it('keeps the original manifest-only contract for callers checking a subset', function (): void {
    $result = officeFixture(args: ['--repos=vaulter']);
    expect(array_keys($result))->toBe(['ok', 'repos', 'errors'])
        ->and($result['ok'])->toBeTrue()
        ->and(array_keys($result['repos']))->toBe(['vaulter']);
});

it('V01.1 expands the catalog in inheritance order and separates minimal installs', function (): void {
    $result = officeFixture();
    expect($result['errors'])->toBe([])
        ->and($result)->toHaveKeys(['catalog', 'profiles'])
        ->and($result['catalog'])->toHaveCount(32);
    $previous = [];
    foreach (['core-documents' => 5, 'realtime-office' => 8, 'spreadsheet-office' => 15, 'regulated-review-office' => 19, 'full-ai-office' => 28] as $id => $size) {
        $profile = $result['profiles'][$id];
        expect($profile['packages'])->toHaveCount($size)
            ->and(array_slice($profile['packages'], 0, count($previous)))->toBe($previous)
            ->and($profile['optional'])->toBe(['axiomasoft/vaulter'])
            ->and($profile['forbidden'])->toContain('axiomasoft/vaulter-webhooks', 'axiomasoft/vaulter-filament', 'axiomasoft/vaulter-azguard');
        $previous = $profile['packages'];
    }
    expect($result['profiles']['core-documents']['forbidden'])->toContain('axiomasoft/vaulter-sheets')
        ->and($profile['alternatives'])->toBe(['axiomasoft/vaulter-ai-laravel-ai', 'axiomasoft/vaulter-ai-agentools'])
        ->and($profile['required'])->toHaveCount(26);
});

it('pins one executor and excludes the other from the installation', function (string $chosen, string $rejected): void {
    $result = officeFixture(args: ['--office', "--executor=axiomasoft/vaulter-ai-{$chosen}"]);
    expect($result['errors'])->toBe([])
        ->and($result['profiles']['full-ai-office']['required'])->toHaveCount(27)->toContain("axiomasoft/vaulter-ai-{$chosen}")
        ->and($result['profiles']['full-ai-office']['forbidden'])->toContain("axiomasoft/vaulter-ai-{$rejected}");
})->with([['agentools', 'laravel-ai'], ['laravel-ai', 'agentools']]);

it('rejects unknown executors', function (): void {
    $result = officeFixture(args: ['--office', '--executor=unknown']);
    expect($result['ok'])->toBeFalse()
        ->and(implode("\n", $result['errors']))->toContain('unknown');
});

it('V01.2 reports a missing Hub and an inheritance cycle independently', function (): void {
    $result = officeFixture(function (array &$office, array &$manifests): void {
        $office['profiles']['core-documents']['extends'] = 'realtime-office';
        $manifests['vaulter-collaboration']['images'] = [];
    });
    expect($result['ok'])->toBeFalse()
        ->and(implode("\n", $result['errors']))->toMatch('/realtime-office.*vaulter-collaboration-hub.*packages.json/')
        ->toMatch('/core-documents.*cycle.*realtime-office/');
});

it('names the profile and unaccounted Hub when a package disappears from the profile', function (): void {
    $result = officeFixture(function (array &$office): void {
        unset($office['profiles']['realtime-office']['packages']['images']);
    });
    expect($result['ok'])->toBeFalse()
        ->and(implode("\n", $result['errors']))->toMatch('/realtime-office.*vaulter-collaboration-hub.*office-profiles.json/');
});

it('checks package kind, channel, tested range and the AzGuard release condition', function (): void {
    $result = officeFixture(function (array &$office, array &$manifests): void {
        $office['profiles']['realtime-office']['packages']['php'][] = array_shift($office['profiles']['realtime-office']['packages']['npm']);
        $office['profiles']['spreadsheet-office']['channel'] = 'public';
        $manifests['vaulter-collaboration']['php'][0]['tested_ranges']['axiomasoft/vaulter-core'] = '^2.0';
        unset($manifests['vaulter']['php'][6]['excluded_unless_tagged']);
    });
    expect($result['ok'])->toBeFalse()
        ->and(implode("\n", $result['errors']))->toContain('@vaulter/vue-collaboration', 'channel', '^2.0', 'vaulter-azguard');
});

it('uses the document type registered by Sheets', function (): void {
    $office = json_decode(file_get_contents(dirname(__DIR__, 3).'/release/office-profiles.json'), true, flags: JSON_THROW_ON_ERROR);
    expect($office['profiles']['spreadsheet-office']['document_types'])->toBe(['vaulter/spreadsheet']);
});

it('requires the complete set of executor alternatives even if both files lost an entry', function (): void {
    $result = officeFixture(function (array &$office, array &$manifests): void {
        array_splice($office['profiles']['full-ai-office']['packages']['php'], 5, 1);
        array_splice($manifests['vaulter-ai']['php'], 5, 1);
    });
    expect($result['ok'])->toBeFalse()
        ->and(implode("\n", $result['errors']))->toContain('axiomasoft/vaulter-ai-agentools');
});

it('rejects an empty or repeated executor selection', function (array $args): void {
    $result = officeFixture(args: ['--office', ...$args]);
    expect($result['ok'])->toBeFalse()
        ->and(implode("\n", $result['errors']))->toContain('executor');
})->with([[['--executor=']], [['--executor']], [['--executor=axiomasoft/vaulter-ai-agentools', '--executor=axiomasoft/vaulter-ai-laravel-ai']]]);

it('rejects a range pointing at a dependency outside the selected layer', function (): void {
    $result = officeFixture(function (array &$office, array &$manifests): void {
        $manifests['vaulter-collaboration']['php'][0]['tested_ranges']['axiomasoft/vaulter-sheets'] = '^1.0';
    });
    expect($result['ok'])->toBeFalse()
        ->and(implode("\n", $result['errors']))->toContain('axiomasoft/vaulter-sheets', 'vaulter-collaboration/release/packages.json');
});

it('checks metapackage contents and rejects self.version across release lines', function (): void {
    $result = officeFixture(mutateSource: function (array &$source): void {
        if ($source['name'] === 'axiomasoft/vaulter') {
            unset($source['require']['axiomasoft/vaulter-documents']);
        }
        if ($source['name'] === 'axiomasoft/vaulter-sheets') {
            $source['require']['axiomasoft/vaulter-core'] = 'self.version';
        }
    });
    expect($result['ok'])->toBeFalse()
        ->and(implode("\n", $result['errors']))->toContain('packages/vaulter/composer.json', 'axiomasoft/vaulter-sheets', 'self.version');
});

it('retains the contracted layer sizes even if both files lost the Hub', function (): void {
    $result = officeFixture(function (array &$office, array &$manifests): void {
        $office['profiles']['realtime-office']['packages']['images'] = [];
        $manifests['vaulter-collaboration']['images'] = [];
    });
    expect($result['ok'])->toBeFalse()
        ->and(implode("\n", $result['errors']))->toMatch('/realtime-office.*8.*7/');
});

it('B01 validates release/office-next/versions.json structure and profiles', function (): void {
    $path = dirname(__DIR__, 3).'/release/office-next/versions.json';
    expect(is_file($path))->toBeTrue();
    $versions = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    expect($versions['schema'])->toBe('vaulter.office-next.versions/v1')
        ->and($versions['database_policy']['office_next'])->toBe('postgresql-only')
        ->and(array_keys($versions['providers']))->toBe([
            'vaulter',
            'vaulter-collaboration',
            'vaulter-sheets',
            'vaulter-editor-pro',
            'vaulter-ai',
        ])
        ->and($versions['consumers']['flexcrm']['pin_divergences'])->toHaveCount(2)
        ->and(array_keys($versions['profiles']))->toBe(['minimal', 'files-full', 'local']);
});
