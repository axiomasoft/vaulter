<?php

declare(strict_types=1);

use App\Office\OfficeCapabilities;
use Composer\Autoload\ClassLoader;
use Illuminate\Container\Container;
use Illuminate\Routing\Router;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Facade;
use Vaulter\Documents\Types\DocumentTypeRegistry;
use Vaulter\Integration\Tests\Modules\Fixtures\Apps\AppSets;
use Vaulter\Kernel;
use Vaulter\Operations\OperationCatalog;
use Vaulter\Testing\Concerns\FreshApplication;

// Explicit source-tree qualification. Run only with trusted neighbouring checkouts.
const EXTENSIONS = ['collaboration', 'sheets', 'review', 'exchange'];

/** @return array<array-key, string> */
function officeStrings(mixed $manifest, string $key): array
{
    $items = is_array($manifest) ? Arr::get($manifest, $key) : null;
    if (!is_array($items) || $items === []) {
        throw new RuntimeException("Expected a non-empty array at {$key}");
    }

    return array_map(static fn (mixed $item): string => is_string($item) && $item !== ''
        ? $item
        : throw new RuntimeException("Expected a string at {$key}"), $items);
}

/** @return list<class-string> */
function officeProviders(ClassLoader $loader, string $parent): array
{
    $providers = [];
    foreach (['vaulter-collaboration/packages/collaboration', 'vaulter-sheets/packages/sheets',
        'vaulter-editor-pro/packages/review', 'vaulter-editor-pro/packages/exchange'] as $package) {
        $path = $parent.'/'.$package;
        if (!is_file($path.'/composer.json')) {
            throw new RuntimeException("Missing Office checkout at {$path}/composer.json");
        }
        $manifest = json_decode((string) file_get_contents($path.'/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach (officeStrings($manifest, 'autoload.psr-4') as $prefix => $source) {
            if (!is_string($prefix)) {
                throw new RuntimeException("Invalid PSR-4 prefix in {$path}/composer.json");
            }
            $loader->addPsr4($prefix, $path.'/'.$source);
        }
        foreach (officeStrings($manifest, 'extra.laravel.providers') as $provider) {
            if (!class_exists($provider)) {
                throw new RuntimeException("Missing {$provider} from {$path}/composer.json");
            }
            $providers[] = $provider;
        }
    }

    return $providers;
}

/**
 * @param  list<class-string>                                                               $providers
 * @param  list<string>                                                                     $expectedTypes
 * @return array{enabled: bool, fingerprint: ?string, types: list<string>, operations: int}
 */
function officeBoot(array $providers, bool $enabled, array $expectedTypes): array
{
    $app = FreshApplication::boot(
        ['vaulter.modules' => array_fill_keys(EXTENSIONS, $enabled)],
        after: $providers,
        case: AppSets::get('+documents')->testCase(),
    );
    Container::setInstance($app);
    Facade::setFacadeApplication($app);
    $kernel = $app->make(Kernel::class);
    $kernel->assertValid();
    $types = $app->make(DocumentTypeRegistry::class);
    $actual = array_keys($types->all());
    sort($expectedTypes);
    if ($expectedTypes !== $actual) {
        throw new RuntimeException('Office document_types mismatch. Profile ['.implode(', ', $expectedTypes).'], registered ['.implode(', ', $actual).']');
    }

    $router = $app->make(Router::class);
    foreach (['commit', 'status', 'references', 'exchanges.register'] as $route) {
        if ($router->has('vaulter.sheets.v1.'.$route) !== $enabled) {
            throw new RuntimeException("Sheets activation mismatch for route {$route}");
        }
    }

    $catalog = $app->make(OperationCatalog::class);
    $owners = array_map(static fn (array $entry): string => $entry['module'], $catalog->all());
    foreach ($owners as $command => $module) {
        if (!$kernel->isActive($module)) {
            throw new RuntimeException("Inactive module {$module} provides {$command}");
        }
    }
    $host = new OfficeCapabilities($kernel, $types, $owners);
    foreach (OfficeCapabilities::CHECKS as $key => $check) {
        $disabled = !$enabled && in_array($check['module'] ?? null, EXTENSIONS, true);
        $expected = $disabled ? 'disabled' : (isset($check['adapter']) ? 'missing_adapter' : 'ready');
        $status = $host->status($key);
        if ($status !== $expected) {
            throw new RuntimeException("{$key} returned {$status}, expected {$expected}");
        }
        if (!isset($check['command'])) {
            continue;
        }
        $owner = $check['module'] ?? throw new LogicException("Missing module for {$key}");
        if ($catalog->module($check['command']) !== ($disabled ? null : $owner)) {
            throw new RuntimeException("Unexpected operation owner for {$key} ({$check['command']})");
        }
    }

    return ['enabled' => $enabled, 'fingerprint' => $kernel->fingerprint(), 'types' => $actual, 'operations' => count($owners)];
}

try {
    $root = dirname(__DIR__, 2);
    $loader = require $root.'/vendor/autoload.php';
    if (!$loader instanceof ClassLoader) {
        throw new RuntimeException('Run composer install in the Vaulter checkout first');
    }
    $path = $argv[1] ?? $root.'/release/office-profiles.json';
    $profiles = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    $base = array_values(officeStrings($profiles, 'profiles.core-documents.document_types'));
    $full = [...$base, ...array_values(officeStrings($profiles, 'profiles.spreadsheet-office.document_types'))];

    // No migrations or service requests. Keep Testbench's generated caches local to this process.
    $cache = sys_get_temp_dir().'/vaulter-office-'.bin2hex(random_bytes(10));
    if (!mkdir($cache, 0700)) {
        throw new RuntimeException("Unable to create {$cache}");
    }
    register_shutdown_function(static function () use ($cache): void {
        foreach (['packages.php', 'services.php'] as $file) {
            if (is_file($cache.'/'.$file)) {
                unlink($cache.'/'.$file);
            }
        }
        rmdir($cache);
    });
    foreach (['APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:',
        'APP_SERVICES_CACHE' => $cache.'/services.php', 'APP_PACKAGES_CACHE' => $cache.'/packages.php'] as $name => $value) {
        $_SERVER[$name] = $_ENV[$name] = $value;
        putenv($name.'='.$value);
    }

    require $root.'/docs/guides/examples/OfficeCapabilities.php';
    $providers = officeProviders($loader, dirname($root));
    $on = officeBoot($providers, true, $full);
    $off = officeBoot($providers, false, $base);
    $again = officeBoot($providers, true, $full);
    if ($on !== $again || $on['fingerprint'] === $off['fingerprint']) {
        throw new RuntimeException('Module fingerprint or registrations did not follow activation');
    }
    echo json_encode([$on, $off, $again], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES).PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage().PHP_EOL);
    exit(1);
}
