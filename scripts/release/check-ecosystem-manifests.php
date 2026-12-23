#!/usr/bin/env php
<?php

declare(strict_types=1);

require_once __DIR__.'/manifest-lib.php';

/**
 * Validate release/packages.json across the entire 5-repo Vaulter office ecosystem:
 * per-repo manifest schema, on-disk package paths, global package name uniqueness,
 * cross-repo release_line/tag_prefix non-collision, and internal tested_ranges consistency.
 */
$options = getopt('', ['root:', 'repos:', 'json', 'office', 'executor:']);
$workspaceRoot = is_string($options['root'] ?? null) ? rtrim($options['root'], '/') : dirname(__DIR__, 3);
$defaultRepos = [
    'vaulter',
    'vaulter-collaboration',
    'vaulter-sheets',
    'vaulter-editor-pro',
    'vaulter-ai',
];
$repos = is_string($options['repos'] ?? null)
    ? array_values(array_filter(array_map('trim', explode(',', $options['repos'])), static fn (string $name): bool => $name !== ''))
    : $defaultRepos;
$jsonMode = array_key_exists('json', $options);

$errors = [];
$globalPackages = [];
$globalLines = [];
$globalPrefixes = [];
$pendingRanges = [];
$summary = [];
$catalog = [];
// getopt drops an empty required value. Never treat a bad executor choice as catalog mode.
$emptyExecutor = in_array('--executor=', $argv, true) || (in_array('--executor', $argv, true) && !isset($options['executor']));
$checkOffice = isset($options['office']) || isset($options['executor']) || $emptyExecutor;

foreach ($repos as $repo) {
    $repoDir = $workspaceRoot.'/'.$repo;
    $manifestPath = $repoDir.'/release/packages.json';
    if (!is_file($manifestPath)) {
        $errors[] = "{$repo}: missing manifest at {$manifestPath}";

        continue;
    }

    try {
        /** @var array<string, mixed> $manifest */
        $manifest = json_decode((string) file_get_contents($manifestPath), true, flags: JSON_THROW_ON_ERROR);
    } catch (Throwable $e) {
        $errors[] = "{$repo}: invalid JSON ({$e->getMessage()})";

        continue;
    }

    $requirePublicPhp = $repo === 'vaulter';
    foreach (validateManifest($manifest, requirePublicPhp: $requirePublicPhp) as $err) {
        $errors[] = "{$repo}: {$err}";
    }

    $kinds = RELEASE_KINDS;
    foreach (OPTIONAL_RELEASE_KINDS as $opt) {
        if (is_array($manifest[$opt] ?? null)) {
            $kinds[] = $opt;
        }
    }

    $count = 0;
    foreach ($kinds as $kind) {
        foreach ($manifest[$kind] ?? [] as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $count += 1;
            $name = (string) ($entry['name'] ?? '');
            $path = (string) ($entry['path'] ?? '');
            $line = (string) ($entry['release_line'] ?? '');
            $prefix = (string) ($entry['tag_prefix'] ?? '');

            if ($path !== '' && !is_dir($repoDir.'/'.$path)) {
                $errors[] = "{$repo}: {$name} declares missing directory {$path}";
            }

            if (isset($globalPackages[$kind][$name])) {
                $errors[] = "duplicate {$kind} package {$name} across {$globalPackages[$kind][$name]} and {$repo}";
            }
            $globalPackages[$kind][$name] = $repo;
            if ($checkOffice) {
                if (isset($catalog[$name])) {
                    $errors[] = "{$manifestPath}: duplicate Office package {$name}";
                }
                $catalog[$name] = ['repo' => $repo, 'kind' => $kind] + $entry;
            }

            if (isset($globalLines[$line]) && $globalLines[$line] !== $repo) {
                $errors[] = "release line collision: {$line} used by {$globalLines[$line]} and {$repo}";
            }
            $globalLines[$line] = $repo;

            if (isset($globalPrefixes[$prefix]) && $globalPrefixes[$prefix] !== "{$repo}:{$line}") {
                $errors[] = "tag prefix collision: {$prefix} used by {$globalPrefixes[$prefix]} and {$repo}:{$line}";
            }
            $globalPrefixes[$prefix] = "{$repo}:{$line}";

            if (is_array($entry['tested_ranges'] ?? null)) {
                foreach ($entry['tested_ranges'] as $dep => $range) {
                    $pendingRanges[] = ['repo' => $repo, 'from' => $name, 'dep' => (string) $dep, 'range' => (string) $range];
                }
            }
        }
    }

    $summary[$repo] = ['packages' => $count, 'manifest' => $manifestPath];
}

// Prefix overlap check across repositories
foreach ($globalPrefixes as $prefixA => $ownerA) {
    foreach ($globalPrefixes as $prefixB => $ownerB) {
        if ($prefixA !== $prefixB && $prefixA !== 'v' && $ownerA !== $ownerB && str_starts_with($prefixB, $prefixA)) {
            $errors[] = "cross-repo tag prefix collision: {$prefixA} ({$ownerA}) is a prefix of {$prefixB} ({$ownerB})";
        }
    }
}

$allDeclared = [];
foreach ($globalPackages as $kind => $byName) {
    foreach ($byName as $pkgName => $ownerRepo) {
        $allDeclared[$pkgName] = true;
    }
}
foreach ($pendingRanges as $check) {
    if (manifestIsDevConstraint($check['range'])) {
        $errors[] = "{$check['repo']}: {$check['from']} tested_range for {$check['dep']} uses dev constraint {$check['range']}";
    }
    if ((str_starts_with($check['dep'], 'axiomasoft/vaulter') || str_starts_with($check['dep'], '@vaulter/')) && !isset($allDeclared[$check['dep']])) {
        $errors[] = "{$check['repo']}: {$check['from']} references unknown internal dependency {$check['dep']}";
    }
}

$office = [];
if ($checkOffice) {
    require_once __DIR__.'/office-profiles.php';
    $executor = $options['executor'] ?? null;
    if ($emptyExecutor || is_array($executor)) {
        $errors[] = 'Select only one --executor';
        $executor = null;
    }
    $office = officeProfiles($workspaceRoot, $catalog, $executor, $errors);

    $versionsPath = $workspaceRoot.'/vaulter/release/office-next/versions.json';
    if (is_file($versionsPath)) {
        $versions = officeReadJson($versionsPath, 'office-next versions', $errors);
        if (($versions['schema'] ?? null) !== 'vaulter.office-next.versions/v1') {
            $errors[] = "office-next: invalid schema in {$versionsPath}";
        }
        foreach ($defaultRepos as $provider) {
            if (!is_array($versions['providers'][$provider] ?? null)) {
                $errors[] = "office-next: missing provider {$provider} in {$versionsPath}";
            }
        }
        if (!is_array($versions['consumers']['flexcrm'] ?? null)) {
            $errors[] = "office-next: missing consumer flexcrm in {$versionsPath}";
        }
        foreach (['minimal', 'files-full', 'local'] as $profileId) {
            if (!is_array($versions['profiles'][$profileId] ?? null)) {
                $errors[] = "office-next: missing profile {$profileId} in {$versionsPath}";
            }
        }
        $office['office_next_versions'] = $versions['schema'] ?? null;
    }
}

if ($jsonMode) {
    echo json_encode([
        'ok' => $errors === [],
        'repos' => $summary,
        'errors' => $errors,
        ...$office,
    ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL;
} else {
    foreach ($summary as $repo => $info) {
        echo "  {$repo}: {$info['packages']} package(s) scanned\n";
    }
    foreach ($office['profiles'] ?? [] as $id => $profile) {
        echo "  {$id}: ".count($profile['packages']).' package(s) in catalog, '.count($profile['required'])." required\n";
    }
    if ($errors === []) {
        echo 'check-ecosystem-manifests: OK ('.count($summary)." repos verified)\n";
    } else {
        fwrite(STDERR, "check-ecosystem-manifests: FAILED\n");
        foreach ($errors as $error) {
            fwrite(STDERR, "  - {$error}\n");
        }
    }
}

exit($errors === [] ? 0 : 1);
