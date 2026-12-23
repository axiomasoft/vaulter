<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Route;
use Packman\Config\Exceptions\InvalidConfiguration;
use Packman\Context\Contracts\ContextResolverInterface;
use Packman\Context\Data\ScopeRef;
use Packman\Context\Exceptions\ScopeUnavailableException;
use Vaulter\Configuration\TenancyOptions;
use Vaulter\Contracts\Tenancy\TenantResolver;
use Vaulter\Tenancy\PackmanTenantResolver;
use Vaulter\Tenancy\RestoreTenantContext;
use Vaulter\Tests\TestCase;

uses(TestCase::class);

afterEach(function (): void {
    Context::forget(RestoreTenantContext::CONTEXT_KEY);
});

it('parses tenancy.rls option and rejects non-boolean values', function (): void {
    expect(TenancyOptions::fromArray([])->rls)->toBeFalse()
        ->and(TenancyOptions::fromArray(['enabled' => true, 'rls' => true])->rls)->toBeTrue()
        ->and(fn (): TenancyOptions => TenancyOptions::fromArray(['rls' => 'yes']))->toThrow(InvalidConfiguration::class);
});

it('prevents vaulter.tenant_id Context leak across consecutive Octane HTTP requests', function (): void {
    config()->set('vaulter.tenancy.enabled', true);
    $resolver = new class implements TenantResolver
    {
        public int|string|null $tenant = null;

        public function current(): int|string|null
        {
            return $this->tenant;
        }
    };
    $this->app->instance(TenantResolver::class, $resolver);

    Route::middleware('vaulter.tenant')->get('/_test/octane-tenant', fn (Request $request) => response()->json(['context' => RestoreTenantContext::current()]));

    $resolver->tenant = 'tenant-alpha';
    $this->getJson('/_test/octane-tenant')
        ->assertOk()
        ->assertJson(['context' => 'tenant-alpha']);
    expect(Context::get(RestoreTenantContext::CONTEXT_KEY))->toBeNull();

    // Second request in the same worker/application with no tenant must not inherit tenant-alpha.
    $resolver->tenant = null;
    $this->getJson('/_test/octane-tenant')
        ->assertOk()
        ->assertJson(['context' => null]);
    expect(Context::get(RestoreTenantContext::CONTEXT_KEY))->toBeNull();
});

it('propagates and cleans up vaulter.tenant_id across sequential queued jobs without leaking', function (): void {
    $middleware = new RestoreTenantContext;
    $baseResolver = new class implements TenantResolver
    {
        public function current(): int|string|null
        {
            return null;
        }
    };
    $this->app->instance(TenantResolver::class, $baseResolver);

    // Job 1 hydrated with Context from Tenant A.
    Context::add(RestoreTenantContext::CONTEXT_KEY, 'tenant-job-1');
    $job1 = new class {};
    $seen1 = $middleware->handle($job1, fn (): array => [
        'ctx' => RestoreTenantContext::current(),
        'resolved' => app(TenantResolver::class)->current(),
    ]);

    expect($seen1)->toBe(['ctx' => 'tenant-job-1', 'resolved' => 'tenant-job-1'])
        ->and(Context::get(RestoreTenantContext::CONTEXT_KEY))->toBeNull()
        ->and(app(TenantResolver::class)->current())->toBeNull();

    // Job 2 with no tenant must see null.
    $job2 = new class {};
    $seen2 = $middleware->handle($job2, fn (): array => [
        'ctx' => RestoreTenantContext::current(),
        'resolved' => app(TenantResolver::class)->current(),
    ]);

    expect($seen2)->toBe(['ctx' => null, 'resolved' => null]);

    // Mismatched job property vs hydrated Context fails closed.
    Context::add(RestoreTenantContext::CONTEXT_KEY, 'tenant-a');
    $mismatchJob = new class
    {
        public string $tenantId = 'tenant-b';
    };
    expect(fn () => $middleware->handle($mismatchJob, fn (): null => null))->toThrow(InvalidArgumentException::class)
        ->and(RestoreTenantContext::current())->toBeNull();
});

it('checks job keys against the live host scope without replacing its resolver', function (): void {
    $host = new class implements ContextResolverInterface
    {
        public ?ScopeRef $scope = null;

        public function current(): ?ScopeRef
        {
            return $this->scope;
        }
    };
    $this->app->instance(ContextResolverInterface::class, $host);
    $this->app->instance(TenancyOptions::class, new TenancyOptions(true, PackmanTenantResolver::class));
    $this->app->forgetInstance(TenantResolver::class);
    $middleware = new RestoreTenantContext;
    $job = (object) ['tenantId' => '007'];
    $host->scope = new ScopeRef('7');
    expect(fn () => $middleware->handle($job, fn () => null))->toThrow(InvalidArgumentException::class);

    $host->scope = new ScopeRef('007');
    $middleware->handle($job, function () use ($host): void {
        expect(RestoreTenantContext::current())->toBe('007');
        $host->scope = new ScopeRef('0');
        expect(app(TenantResolver::class)->current())->toBe('0');
    });
    expect(RestoreTenantContext::current())->toBeNull();
    $host->scope = new ScopeRef('global');
    expect(app(TenantResolver::class)->current())->toBeNull()
        ->and(fn () => $middleware->handle($job, fn () => null))->toThrow(InvalidArgumentException::class);

    $host->scope = null;
    Context::add(RestoreTenantContext::CONTEXT_KEY, '007');
    expect(fn () => $middleware->handle($job, fn () => null))->toThrow(ScopeUnavailableException::class)
        ->and(RestoreTenantContext::current())->toBeNull();
});

it('restores nested synchronous scopes on exceptions without consuming hydrated work', function (): void {
    $context = new RestoreTenantContext;
    $original = new class implements TenantResolver
    {
        public function current(): ?string
        {
            return null;
        }
    };
    $this->app->instance(TenantResolver::class, $original);
    expect(fn () => $context->run('', fn () => null))->toThrow(InvalidArgumentException::class);
    $context->run('0', function () use ($context): void {
        $outer = app(TenantResolver::class);
        expect($outer->current())->toBe('0')->and($context->matches('0'))->toBeTrue();
        expect(fn () => $context->run('00', fn () => null))->toThrow(InvalidArgumentException::class);
        expect(fn () => $context->run('0', fn () => throw new RuntimeException('nested')))->toThrow(RuntimeException::class, 'nested');
        expect(RestoreTenantContext::current())->toBe('0')->and(app(TenantResolver::class))->toBe($outer);
    });
    expect(app(TenantResolver::class))->toBe($original)->and(RestoreTenantContext::current())->toBeNull();
});

it('verifies delivery against a live host even outside hydrated middleware', function (): void {
    $host = new class implements ContextResolverInterface
    {
        public ?ScopeRef $scope = null;

        public function current(): ?ScopeRef
        {
            return $this->scope;
        }
    };
    $this->app->instance(TenancyOptions::class, new TenancyOptions(true, PackmanTenantResolver::class));
    $this->app->instance(TenantResolver::class, new PackmanTenantResolver($host));
    $context = new RestoreTenantContext;
    $host->scope = new ScopeRef('007');
    expect($context->matches('007'))->toBeTrue()->and($context->matches('7'))->toBeFalse()
        ->and(fn () => $context->run('7', fn () => null))->toThrow(InvalidArgumentException::class);
    $host->scope = new ScopeRef('global');
    expect($context->matches('0'))->toBeFalse()->and(RestoreTenantContext::current())->toBeNull();
    $host->scope = null;
    expect($context->matches('007'))->toBeFalse()->and(RestoreTenantContext::current())->toBeNull();
});

it('rejects explicit empty job tenantId before invoking the handler and cleans context', function (): void {
    $middleware = new RestoreTenantContext;
    $called = false;
    $emptyJob = new class
    {
        public string $tenantId = '';
    };

    expect(fn () => $middleware->handle($emptyJob, function () use (&$called): void {
        $called = true;
    }))->toThrow(InvalidArgumentException::class);

    expect($called)->toBeFalse()
        ->and(RestoreTenantContext::current())->toBeNull();
});
