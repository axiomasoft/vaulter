<?php

declare(strict_types=1);

use Fruitcake\Cors\CorsService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Vaulter\Configuration\RoutesOptions;
use Vaulter\Exceptions\Http\PreconditionRequiredException;
use Vaulter\Http\Middleware\AddApiVersionHeader;
use Vaulter\Http\Middleware\ExposeVaulterCorsHeaders;
use Vaulter\Http\Problems\ProblemRenderer;
use Vaulter\Http\Support\VaulterVersionedRoute;

it('matches core and satellite v1 route names and paths while rejecting non-v1 and host routes', function (): void {
    foreach ([
        'vaulter.v1.nodes.show',
        'vaulter.sheets.v1.show',
        'vaulter.slides.v1.presentations.show',
        'vaulter.board.v1.boards.update',
        'vaulter.mail.v1.messages.index',
        'vaulter.html.v1.documents.show',
        'vaulter.pdf.v1.layers.store',
        'vaulter.cloud.v1.devices.store',
        'vaulter.ai.v1.proposals.show',
        'vaulter.editor-pro.v1.jobs.show',
    ] as $name) {
        expect(VaulterVersionedRoute::matchesRouteName($name))->toBeTrue($name);
    }

    foreach ([
        null,
        '',
        'host.ping',
        'host.vaulter.v1.nodes.show',
        'vaulter.v1',
        'vaulter.v10.nodes.show',
        'vaulter.slides.v2.presentations.show',
        'vaulter.a.b.v1.show',
        'vaulter..v1.show',
        'vaulter.unversioned',
    ] as $name) {
        expect(VaulterVersionedRoute::matchesRouteName($name))->toBeFalse((string) $name);
    }

    foreach ([
        '/api/vaulter/v1',
        '/api/vaulter/v1/nodes/1',
        '/api/vaulter-sheets/v1/workbooks/1',
        '/api/vaulter-slides/v1/decks/1',
        '/api/vaulter-board/v1',
        '/api/vaulter-mail/v1/messages',
        '/api/vaulter-html/v1/documents/1',
        '/api/vaulter-pdf/v1/documents/1',
        '/api/vaulter-cloud/v1/workspaces',
        '/api/vaulter-ai/v1/proposals/1',
    ] as $uri) {
        expect(VaulterVersionedRoute::matches(Request::create($uri, 'GET')))->toBeTrue($uri);
    }

    foreach ([
        '/host/ping',
        '/api/host/v1/items',
        '/api/vaulter/__unversioned',
        '/api/vaulter/v10/nodes/1',
        '/api/vaulter-slides/v10/decks/1',
        '/api/vaulter-slides/unversioned',
        '/api/vaulter-/v1/broken',
    ] as $uri) {
        expect(VaulterVersionedRoute::matches(Request::create($uri, 'GET')))->toBeFalse($uri);
    }
});

it('applies API version, ETag mirroring, Vary, and Cache-Control headers on satellite module routes', function (string $module): void {
    $stack = app(RoutesOptions::class)->authenticatedMiddleware();

    Route::prefix("api/vaulter-{$module}/v1")
        ->name("vaulter.{$module}.v1.")
        ->middleware($stack)
        ->group(static function (): void {
            Route::get('items/{id}', static fn (): Response => response(['ok' => true], 200, ['ETag' => '"item.1.7"']))
                ->name('items.show');
            Route::post('items', static fn (): Response => response(['created' => true], 201))
                ->name('items.store');
            Route::get('public-shares/{token}', static fn (): Response => response(['shared' => true], 200, ['ETag' => '"share.1.1"']))
                ->name('public-shares.show');
        });

    $show = $this->getJson("/api/vaulter-{$module}/v1/items/1")
        ->assertOk()
        ->assertHeader(AddApiVersionHeader::HEADER, AddApiVersionHeader::VERSION)
        ->assertHeader('ETag', '"item.1.7"')
        ->assertHeader('X-Vaulter-ETag', '"item.1.7"')
        ->assertHeader('X-Request-Id');

    expect($show->headers->get('Cache-Control'))->toContain('private')->toContain('no-cache')->toContain('no-transform')
        ->and($show->getVary())->toContain('Authorization', 'Accept', 'Cookie');

    $store = $this->postJson("/api/vaulter-{$module}/v1/items", [])
        ->assertCreated()
        ->assertHeader(AddApiVersionHeader::HEADER, AddApiVersionHeader::VERSION);

    expect($store->headers->get('Cache-Control'))->toContain('no-store');

    $share = $this->getJson("/api/vaulter-{$module}/v1/public-shares/tok")
        ->assertOk()
        ->assertHeader(AddApiVersionHeader::HEADER, AddApiVersionHeader::VERSION)
        ->assertHeader('X-Vaulter-ETag', '"share.1.1"')
        ->assertHeader('Referrer-Policy', 'no-referrer');

    expect($share->headers->get('Cache-Control'))->toContain('private')->toContain('no-store')->toContain('no-transform');
})->with(['slides', 'sheets', 'board', 'mail', 'html', 'pdf', 'cloud', 'ai']);

it('renders RFC 9457 application/problem+json for satellite routes and unmatched satellite v1 paths', function (): void {
    $stack = app(RoutesOptions::class)->authenticatedMiddleware();

    Route::prefix('api/vaulter-slides/v1')
        ->name('vaulter.slides.v1.')
        ->middleware($stack)
        ->get('decks/{node}', static function (): never {
            throw PreconditionRequiredException::missing('If-Match');
        })
        ->name('decks.show');

    $problem = $this->getJson('/api/vaulter-slides/v1/decks/1')
        ->assertStatus(428)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertHeader(AddApiVersionHeader::HEADER, AddApiVersionHeader::VERSION)
        ->assertJsonPath('code', 'precondition_required')
        ->assertJsonPath('status', 428)
        ->assertJsonPath('meta.header', 'If-Match');

    expect($problem->headers->get('Cache-Control'))->toContain('private')->toContain('no-store');

    // Unmatched 404 under a satellite v1 prefix
    $missing = $this->getJson('/api/vaulter-sheets/v1/workbooks/unknown/path')
        ->assertNotFound()
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertHeader(AddApiVersionHeader::HEADER, AddApiVersionHeader::VERSION)
        ->assertJsonPath('code', 'route_not_found');

    expect($missing->headers->get('Cache-Control'))->toContain('private')->toContain('no-store');

    // Wrong HTTP method (405) on a satellite v1 route
    $this->deleteJson('/api/vaulter-slides/v1/decks/1')
        ->assertStatus(405)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertHeader(AddApiVersionHeader::HEADER, AddApiVersionHeader::VERSION)
        ->assertJsonPath('code', 'method_not_allowed')
        ->assertHeader('Allow');
});

it('exposes Vaulter CORS allow/expose headers on satellite routes and leaves host routes untouched', function (): void {
    $cors = app(CorsService::class);
    expect($cors)->toBeInstanceOf(ExposeVaulterCorsHeaders::class);

    $baseOptions = [
        'allowedOrigins' => ['https://app.example.test'],
        'allowedMethods' => ['GET', 'POST', 'PATCH', 'OPTIONS'],
        'allowedHeaders' => ['X-Custom-Header'],
        'exposedHeaders' => ['X-Custom-Expose'],
    ];

    // Preflight OPTIONS on satellite module route (no route matched yet)
    $preflightRequest = Request::create('/api/vaulter-slides/v1/decks/1', 'OPTIONS', server: [
        'HTTP_ORIGIN' => 'https://app.example.test',
        'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'PATCH',
        'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'If-Match, X-Vaulter-If-Match, Idempotency-Key',
    ]);
    app()->instance('request', $preflightRequest);
    $cors->setOptions($baseOptions);
    $preflight = $cors->handlePreflightRequest($preflightRequest);
    $allowedHeaders = strtolower((string) $preflight->headers->get('Access-Control-Allow-Headers'));

    expect($allowedHeaders)
        ->toContain('if-match')
        ->toContain('x-vaulter-if-match')
        ->toContain('idempotency-key')
        ->toContain('authorization')
        ->toContain('content-type')
        ->toContain('x-custom-header');

    // Actual request on satellite module route
    $actualRequest = Request::create('/api/vaulter-sheets/v1/workbooks/1', 'GET', server: [
        'HTTP_ORIGIN' => 'https://app.example.test',
    ]);
    app()->instance('request', $actualRequest);
    $cors->setOptions($baseOptions);
    $actual = $cors->addActualRequestHeaders(new SymfonyResponse('ok', 200), $actualRequest);
    $exposedHeaders = strtolower((string) $actual->headers->get('Access-Control-Expose-Headers'));

    expect($exposedHeaders)
        ->toContain('etag')
        ->toContain('x-vaulter-etag')
        ->toContain('retry-after')
        ->toContain('idempotent-replayed')
        ->toContain('x-vaulter-api-version')
        ->toContain('x-custom-expose');

    // Host route remains completely untouched by Vaulter CORS merging
    $hostRequest = Request::create('/api/host/orders', 'GET', server: [
        'HTTP_ORIGIN' => 'https://app.example.test',
    ]);
    app()->instance('request', $hostRequest);
    $cors->setOptions($baseOptions);
    $hostResponse = $cors->addActualRequestHeaders(new SymfonyResponse('ok', 200), $hostRequest);
    $hostExposed = strtolower((string) $hostResponse->headers->get('Access-Control-Expose-Headers'));

    expect($hostExposed)
        ->toContain('x-custom-expose')
        ->not->toContain('x-vaulter-etag')
        ->not->toContain('x-vaulter-api-version');
});

it('leaves non-Vaulter host routes and unversioned satellite paths untouched', function (): void {
    $stack = app(RoutesOptions::class)->authenticatedMiddleware();

    Route::middleware($stack)->get('/host/status', static fn (): array => ['ok' => true])->name('host.status');
    Route::get('/api/vaulter-slides/v10/decks/1', static function (): never {
        throw PreconditionRequiredException::missing('If-Match');
    });

    $ok = $this->getJson('/host/status')->assertOk();
    expect($ok->headers->has(AddApiVersionHeader::HEADER))->toBeFalse()
        ->and($ok->headers->get('Cache-Control'))->not->toContain('no-store');

    $nonV1 = $this->getJson('/api/vaulter-slides/v10/decks/1')->assertStatus(500);
    expect($nonV1->headers->get('Content-Type'))->not->toContain('problem+json')
        ->and($nonV1->headers->has(AddApiVersionHeader::HEADER))->toBeFalse();

    $renderer = app(ProblemRenderer::class);
    expect($renderer->handles(Request::create('/host/missing', 'GET')))->toBeFalse()
        ->and($renderer->handles(Request::create('/api/vaulter-slides/v10/decks/1', 'GET')))->toBeFalse();
});
