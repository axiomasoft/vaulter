<?php

declare(strict_types=1);

// Office v1 is a cumulative catalog. Each layer owns the additions from one release manifest.
const OFFICE_LAYERS = [
    'core-documents' => ['repo' => 'vaulter', 'size' => 5],
    'realtime-office' => ['repo' => 'vaulter-collaboration', 'size' => 8],
    'spreadsheet-office' => ['repo' => 'vaulter-sheets', 'size' => 15],
    'regulated-review-office' => ['repo' => 'vaulter-editor-pro', 'size' => 19],
    'full-ai-office' => ['repo' => 'vaulter-ai', 'size' => 28],
];
const OFFICE_EXECUTORS = ['axiomasoft/vaulter-ai-laravel-ai', 'axiomasoft/vaulter-ai-agentools'];
const OFFICE_EXTRAS = [
    'axiomasoft/vaulter' => 'metapackage',
    'axiomasoft/vaulter-webhooks' => 'opt-in',
    'axiomasoft/vaulter-filament' => 'opt-in',
    'axiomasoft/vaulter-azguard' => 'tag-gated',
];

/** @param list<string> $errors */
function officeReadJson(string $path, string $owner, array &$errors): array
{
    if (!is_readable($path) || !is_file($path)) {
        $errors[] = "{$owner}: unavailable {$path}";

        return [];
    }
    try {
        $data = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        if (is_array($data)) {
            return $data;
        }
        $errors[] = "{$owner}: expected an object in {$path}";
    } catch (JsonException $exception) {
        $errors[] = "{$owner}: {$path} ({$exception->getMessage()})";
    }

    return [];
}

/**
 * Read only runtime links between Office packages. Dev dependencies in source checkouts
 * commonly use local paths. Never execute package code or invoke a package manager here.
 *
 * @param  list<string>          $errors
 * @return array<string, string>
 */
function officeSourceRanges(string $root, string $name, array $entry, array &$errors): array
{
    $file = match ($entry['kind']) {
        'php' => 'composer.json',
        'npm' => 'package.json',
        default => null,
    };
    if ($file === null) {
        return [];
    }

    $path = "{$root}/{$entry['repo']}/{$entry['path']}/{$file}";
    $source = officeReadJson($path, $name, $errors);
    if (($source['name'] ?? null) !== $name) {
        $errors[] = "{$name}: package identity mismatch in {$path}";
    }
    if ($name === 'axiomasoft/vaulter' && ($source['type'] ?? null) !== 'metapackage') {
        $errors[] = "{$name}: expected metapackage in {$path}";
    }
    $ranges = [];
    foreach ($entry['kind'] === 'php' ? ['require'] : ['dependencies', 'peerDependencies'] as $field) {
        if (!is_array($source[$field] ?? [])) {
            $errors[] = "{$name}: malformed {$field} in {$path}";

            continue;
        }
        foreach ($source[$field] ?? [] as $dependency => $range) {
            if (!str_starts_with((string) $dependency, 'axiomasoft/vaulter') && !str_starts_with((string) $dependency, '@vaulter/')) {
                continue;
            }
            if (!is_string($range) || (isset($ranges[$dependency]) && $ranges[$dependency] !== $range)) {
                $errors[] = "{$name}: invalid or conflicting {$dependency} constraint in {$path}";

                continue;
            }
            $ranges[$dependency] = $range;
        }
    }

    return $ranges;
}

/**
 * @param  list<string>                           $errors
 * @return array{catalog: array, profiles: array}
 */
function officeProfiles(string $root, array $catalog, ?string $executor, array &$errors): array
{
    $file = 'vaulter/release/office-profiles.json';
    $office = officeReadJson($root.'/'.$file, 'Office', $errors);
    if (($office['schema'] ?? null) !== 'vaulter.office-profiles/v1' || !is_array($office['profiles'] ?? null)) {
        $errors[] = "Invalid Office v1 catalog in {$file}";

        return ['catalog' => [], 'profiles' => []];
    }
    if ($executor !== null && !in_array($executor, OFFICE_EXECUTORS, true)) {
        $errors[] = "full-ai-office: unknown executor {$executor}";
    }

    // Validate the direct declarations before following any inheritance edge.
    $profiles = $office['profiles'];
    $local = officeDeclarations($profiles, $catalog, $file, $errors);
    $resolved = officeResolveProfiles($profiles, $local, $catalog, $executor, $file, $errors);

    foreach (OFFICE_EXTRAS as $name => $role) {
        $entry = $catalog[$name] ?? [];
        if (($entry['repo'] ?? null) !== 'vaulter' || ($entry['kind'] ?? null) !== 'php' || ($entry['channel'] ?? null) !== 'public'
            || ($role === 'metapackage' && ($entry['metapackage'] ?? false) !== true)
            || ($role === 'tag-gated' && (($entry['excluded_unless_tagged'] ?? false) !== true || ($entry['requires_tag'] ?? null) !== 'axiomasoft/azguard'))) {
            $errors[] = "core-documents: invalid {$role} {$name} in vaulter/release/packages.json";
        }
    }

    $owners = array_combine(array_column(OFFICE_LAYERS, 'repo'), array_keys(OFFICE_LAYERS));
    foreach ($catalog as $name => $entry) {
        $owner = $owners[$entry['repo']] ?? 'unknown';
        if (!isset(OFFICE_EXTRAS[$name]) && !in_array($name, $local[$owner] ?? [], true)) {
            $errors[] = "{$owner}: unaccounted package {$name} in {$file}";
        }
        $catalog[$name]['role'] = OFFICE_EXTRAS[$name] ?? (in_array($name, OFFICE_EXECUTORS, true) ? 'executor' : 'required');
        $source = officeSourceRanges($root, $name, $entry, $errors);
        if ($name === 'axiomasoft/vaulter') {
            $expected = array_filter($local['core-documents'] ?? [], static fn (string $pkg): bool => ($catalog[$pkg]['kind'] ?? null) === 'php');
            if (array_diff($expected, array_keys($source)) !== [] || array_diff(array_keys($source), $expected) !== []) {
                $errors[] = "{$name}: metapackage must require all and only core-documents PHP packages in vaulter/{$entry['path']}/composer.json";
            }
        }
        $tested = is_array($entry['tested_ranges'] ?? null) ? $entry['tested_ranges'] : [];
        $catalog[$name]['source_ranges'] = (object) $source;
        $catalog[$name]['tested_ranges'] = (object) $tested;
        if (isset($resolved[$owner])) {
            officeCheckRanges($entry, $catalog, $resolved[$owner], $source, $tested, $errors);
        }
    }

    return ['catalog' => $catalog, 'profiles' => $resolved];
}

/** @param list<string> $errors */
function officeDeclarations(array $profiles, array $catalog, string $file, array &$errors): array
{
    $local = [];
    foreach ($profiles as $id => $profile) {
        if (!isset(OFFICE_LAYERS[$id]) || !is_array($profile['packages'] ?? null)) {
            $errors[] = "{$id}: unknown or malformed profile in {$file}";

            continue;
        }
        $repo = OFFICE_LAYERS[$id]['repo'];
        $channel = $id === 'core-documents' ? 'public' : 'private';
        if (($profile['channel'] ?? null) !== $channel) {
            $errors[] = "{$id}: expected {$channel} channel in {$file}";
        }
        $local[$id] = [];
        foreach ($profile['packages'] as $kind => $names) {
            if (!in_array($kind, [...RELEASE_KINDS, ...OPTIONAL_RELEASE_KINDS], true) || !is_array($names) || !array_is_list($names)) {
                $errors[] = "{$id}: invalid package kind or list {$kind} in {$file}";

                continue;
            }
            foreach ($names as $name) {
                if (!is_string($name) || $name === '') {
                    $errors[] = "{$id}: invalid {$kind} package name in {$file}";

                    continue;
                }
                if (in_array($name, $local[$id], true) || isset(OFFICE_EXTRAS[$name])) {
                    $errors[] = "{$id}: duplicate or non-profile package {$name} in {$file}";
                }
                $local[$id][] = $name;
                $entry = $catalog[$name] ?? [];
                if (($entry['repo'] ?? null) !== $repo || ($entry['kind'] ?? null) !== $kind || ($entry['channel'] ?? null) !== $channel) {
                    $errors[] = "{$id}: {$name} expected kind {$kind}, channel {$channel} in {$repo}/release/packages.json";
                }
            }
        }
    }

    foreach (array_diff(OFFICE_EXECUTORS, $local['full-ai-office'] ?? []) as $missing) {
        $errors[] = "full-ai-office: missing executor {$missing} in {$file}";
    }

    return $local;
}

/** @param list<string> $errors */
function officeResolveProfiles(array $profiles, array $local, array $catalog, ?string $executor, string $file, array &$errors): array
{
    $resolved = [];
    $previous = null;
    foreach (OFFICE_LAYERS as $id => $layer) {
        if (!isset($local[$id])) {
            $errors[] = "{$id}: missing profile in {$file}";

            continue;
        }
        if (($profiles[$id]['extends'] ?? null) !== $previous) {
            $errors[] = "{$id}: invalid extends in {$file}, expected ".($previous ?? 'no parent');
        }
        $previous = $id;
        $chain = [];
        $cursor = $id;
        while ($cursor !== null) {
            if (!is_string($cursor) || !isset($local[$cursor])) {
                $errors[] = "{$id}: unknown parent in {$file}";

                continue 2;
            }
            if (isset($chain[$cursor])) {
                $errors[] = "{$id}: extends cycle in {$file} (".implode(' -> ', [...array_keys($chain), $cursor]).')';

                continue 2;
            }
            $chain[$cursor] = $local[$cursor];
            $cursor = $profiles[$cursor]['extends'] ?? null;
        }
        $packages = array_merge(...array_values(array_reverse($chain)));
        if (count($packages) !== $layer['size']) {
            $errors[] = "{$id}: expected {$layer['size']} packages in {$file}, found ".count($packages);
        }
        $alternatives = array_values(array_intersect(OFFICE_EXECUTORS, $packages));
        $required = array_values(array_diff($packages, $alternatives));
        $optional = ['axiomasoft/vaulter'];
        if ($executor !== null && in_array($executor, $alternatives, true)) {
            $required[] = $executor;
        }
        $allowed = $executor === null ? $packages : $required;
        $forbidden = array_values(array_diff(array_keys($catalog), $allowed, $optional));
        $resolved[$id] = compact('packages', 'required', 'alternatives', 'optional', 'forbidden');
    }

    return $resolved;
}

/**
 * Office v1 qualifies the 1.x line. A tested peer can be present without a direct runtime
 * dependency. An exact dependency on another artifact of the same line is also allowed.
 *
 * @param list<string> $errors
 */
function officeCheckRanges(array $entry, array $catalog, array $profile, array $source, array $tested, array &$errors): void
{
    $manifest = $entry['repo'].'/release/packages.json';
    $path = $entry['repo'].'/'.$entry['path'].($entry['kind'] === 'php' ? '/composer.json' : '/package.json');
    foreach ($source + $tested as $dep => $range) {
        if (($catalog[$dep]['kind'] ?? null) !== $entry['kind'] || !in_array($dep, $profile['required'], true)
            || in_array($dep, OFFICE_EXECUTORS, true) || $dep === $entry['name']) {
            $errors[] = "{$entry['name']}: unavailable dependency {$dep} in ".(isset($source[$dep]) ? $path : $manifest);

            continue;
        }
        if (array_key_exists($dep, $tested) && !in_array($tested[$dep], ['^1.0', '^1.0.0'], true)) {
            $errors[] = "{$entry['name']}: unexpected tested_ranges for {$dep} ".json_encode($tested[$dep])." in {$manifest}";
        }
        if (!isset($source[$dep])) {
            continue;
        }
        $sameLine = $catalog[$dep]['release_line'] === $entry['release_line'];
        if (($range === 'self.version' && $sameLine && $entry['kind'] === 'php')
            || in_array($range, ['^1.0', '^1.0.0'], true)
            || ($entry['kind'] === 'npm' && $catalog[$dep]['repo'] === $entry['repo'] && preg_match('/^1\.\d+\.\d+$/D', $range) === 1)) {
            continue;
        }
        $errors[] = "{$entry['name']}: unqualified {$dep} range {$range} in {$path}";
    }
}
