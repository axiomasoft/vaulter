<?php

declare(strict_types=1);

use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Packman\Config\Exceptions\InvalidConfiguration;
use Vaulter\AzGuard\AzGuardPermissionDriver;
use Vaulter\AzGuard\Configuration\AzGuardOptions;
use Vaulter\AzGuard\Contracts\AzGuardGuard;
use Vaulter\AzGuard\Contracts\SubjectEnumerator;
use Vaulter\AzGuard\NullSubjectEnumerator;
use Vaulter\AzGuard\Providers\BindingsRegistrar;
use Vaulter\AzGuard\Testing\FakeAzGuardGuard;
use Vaulter\AzGuard\Tests\Stubs\HostGuard;
use Vaulter\Drive\Access\Drivers\DatabasePermissionDriver;
use Vaulter\Drive\Access\PermissionDriverCatalog;
use Vaulter\Drive\Access\PermissionDriverManager;
use Vaulter\Drive\Contracts\Access\PermissionDriver;
use Vaulter\Exceptions\Configuration\InvalidConfigurationException;
use Vaulter\Kernel;
use Vaulter\Modules\MissingExtensionException;
use Vaulter\Testing\Concerns\FreshApplication;

/**
 * The bridge binds no guard of its own: the seam is the optional capability the host names in
 * `vaulter-azguard.guard`, validated at boot; without it the driver builds an adapter per actor.
 */
it('provides no guard until the host names one', function (): void {
    $capabilities = app(Kernel::class)->capabilities();

    expect($capabilities->has(AzGuardGuard::class))->toBeFalse()
        ->and(fn () => $capabilities->require(AzGuardGuard::class))->toThrow(MissingExtensionException::class);
});

it('provides the configured guard class as the capability', function (): void {
    HostGuard::bind($guard = FakeAzGuardGuard::grantingWorkspace('project', 1, 'documents.view'));
    $capabilities = app(Kernel::class)->capabilities();

    expect($capabilities->has(AzGuardGuard::class))->toBeTrue()
        ->and($capabilities->require(AzGuardGuard::class))->toBe($guard);
});

it('refuses a guard class that does not implement the seam', function (): void {
    config()->set('vaulter-azguard.guard', stdClass::class);

    expect(fn () => app(AzGuardOptions::class)->guard())->toThrow(InvalidConfiguration::class, 'vaulter-azguard.guard')
        ->and(fn () => (new BindingsRegistrar)->boot(app()))->toThrow(InvalidConfiguration::class);

    config()->set('vaulter-azguard.guard', 'No\\Such\\Guard');

    expect(fn () => app(AzGuardOptions::class)->guard())->toThrow(InvalidConfiguration::class);
});

it('contributes its permission driver to the drive slot and lets the host map override the key', function (): void {
    $catalog = app(PermissionDriverCatalog::class);

    expect(app(Kernel::class)->extensions()->handlerClass(PermissionDriver::class, 'azguard'))->toBe(AzGuardPermissionDriver::class)
        ->and($catalog->class('azguard'))->toBe(AzGuardPermissionDriver::class);

    config()->set('vaulter-drive.access.permission_drivers.azguard', DatabasePermissionDriver::class);

    expect($catalog->class('azguard'))->toBe(AzGuardPermissionDriver::class);
    app()->forgetInstance(PermissionDriverCatalog::class);
    expect(app(PermissionDriverCatalog::class)->class('azguard'))->toBe(DatabasePermissionDriver::class);
});

it('keeps its actor-only driver non-enumerating through the core manager', function (): void {
    $manager = app(PermissionDriverManager::class);

    expect($manager->enumeratesRoleSubjects(app(AzGuardPermissionDriver::class)))->toBeFalse();
});

it('preserves host AzGuardGuard and SubjectEnumerator bindings across provider boot', function (): void {
    $hostGuard = FakeAzGuardGuard::grantingWorkspace('project', 1, 'documents.view');
    $hostEnumerator = new HostSubjectEnumerator;

    $hostProvider = new class(app()) extends ServiceProvider
    {
        public static ?AzGuardGuard $guard = null;

        public static ?SubjectEnumerator $enumerator = null;

        public function register(): void
        {
            $this->app->instance(AzGuardGuard::class, self::$guard);
            $this->app->instance(SubjectEnumerator::class, self::$enumerator);
        }
    };
    $hostProvider::$guard = $hostGuard;
    $hostProvider::$enumerator = $hostEnumerator;

    try {
        $app = FreshApplication::boot(
            config: ['vaulter-azguard.subject_enumerator' => NullSubjectEnumerator::class],
            before: [$hostProvider::class],
        );
    } finally {
        $hostProvider::$guard = null;
        $hostProvider::$enumerator = null;
    }

    expect($app->make(AzGuardGuard::class))->toBe($hostGuard)
        ->and($app->make(SubjectEnumerator::class))->toBe($hostEnumerator);
});

it('uses the same subject enumerator for options, capabilities and injection', function (array $config, ?string $configured): void {
    $app = FreshApplication::boot(config: $config);
    $capabilities = $app->make(Kernel::class)->capabilities();

    $expected = $configured ?? NullSubjectEnumerator::class;
    expect($app->make(AzGuardOptions::class)->subjectEnumerator())->toBe($configured)
        ->and($capabilities->all(SubjectEnumerator::class)[0])->toBeInstanceOf($expected)
        ->and($capabilities->require(SubjectEnumerator::class))->toBeInstanceOf($expected)
        ->and($app->make(SubjectEnumerator::class))->toBe($capabilities->require(SubjectEnumerator::class));
})->with([
    'unconfigured' => [[], null],
    'alias only' => [['vaulter-azguard.subject_enumerator' => HostSubjectEnumerator::class], HostSubjectEnumerator::class],
    'drive wins' => [[
        'vaulter-drive.access.subject_enumerator' => HostSubjectEnumerator::class,
        'vaulter-azguard.subject_enumerator' => NullSubjectEnumerator::class,
    ], HostSubjectEnumerator::class],
]);

it('rejects invalid subject enumerators during boot', function (string $key, string $class): void {
    expect(fn (): Application => FreshApplication::boot(config: [$key => $class]))
        ->toThrow(InvalidConfigurationException::class, $key);
})->with([
    ['vaulter-drive.access.subject_enumerator', stdClass::class],
    ['vaulter-drive.access.subject_enumerator', 'MissingEnumerator'],
    ['vaulter-azguard.subject_enumerator', stdClass::class],
]);

final class HostSubjectEnumerator implements SubjectEnumerator
{
    public function subjectsFor(Authorizable $actor): array
    {
        return [];
    }
}
