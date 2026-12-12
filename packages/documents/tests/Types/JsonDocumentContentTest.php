<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Vaulter\Documents\Tests\Fixtures\Types\OpaqueNoteType;
use Vaulter\Documents\Tests\Http\DocumentsV1 as Docs;
use Vaulter\Drive\Models\Drive;
use Vaulter\Drive\Testing\Drive\DriveTestHelpers;

beforeEach(function (): void {
    $drive = DriveTestHelpers::drive();
    $this->actingAs(DriveTestHelpers::actor($drive, 1));
    $this->createUrl = Docs::url('drives/'.Drive::query()->sole()->getKey().'/documents');
    $this->payload = [
        'name' => '  Budget  ',
        'type' => OpaqueNoteType::KEY,
        'content' => [
            'cells' => [['v' => ''], ['v' => null], ['v' => " \t "], ['v' => "  North\u{a0}"], ['v' => "\f5\v"], ['v' => '0']],
            'resources' => [['data' => '']],
        ],
    ];
});

it('round trips empty, null and padded strings in JSON at creation and on replacement', function (): void {
    $id = $this->postJson($this->createUrl, $this->payload)->assertCreated()->assertJsonPath('data.name', 'Budget')->json('data.id');
    $url = Docs::url('documents/'.$id.'/content');
    $read = $this->getJson($url)->assertOk();
    expect($read->json('data.content.cells'))->toBe($this->payload['content']['cells'])
        ->and($read->json('data.content.resources'))->toBe([['data' => '']]);

    $updated = ['cells' => array_reverse($this->payload['content']['cells'])];
    $this->putJson($url, ['content' => $updated], Docs::ifMatch($id))->assertOk();
    $this->getJson($url)->assertOk()->assertJsonPath('data.content', $updated);
});

it('fingerprints the content given to the codec before replaying a creation', function (): void {
    $headers = ['Idempotency-Key' => 'budget-create'];
    $created = $this->postJson($this->createUrl, $this->payload, $headers)->assertCreated();
    $this->postJson($this->createUrl, $this->payload, $headers)
        ->assertCreated()->assertHeader('Idempotent-Replayed', 'true')->assertJsonPath('data.id', $created->json('data.id'));

    $changed = $this->payload;
    $changed['content']['cells'][0]['v'] = null;
    $this->postJson($this->createUrl, $changed, $headers)
        ->assertStatus(422)->assertJsonPath('code', 'idempotency_key_reused')->assertHeaderMissing('Idempotent-Replayed');
});

it('honours a host rewrite of the input instead of replacing it from the JSON body', function (): void {
    $this->app->instance('host.replace.cells', new class
    {
        public function handle(Request $request, Closure $next): Response
        {
            $request->merge(['content' => ['cells' => [['v' => 'filtered']]]]);

            return $next($request);
        }
    });
    foreach (['store', 'content.update'] as $name) {
        $route = $this->app['router']->getRoutes()->getByName('vaulter.v1.documents.'.$name);
        $action = $route->getAction();
        $action['middleware'] = ['host.replace.cells', ...$route->middleware()];
        $route->setAction($action);
    }

    $id = $this->postJson($this->createUrl, $this->payload)->assertCreated()->json('data.id');
    $url = Docs::url('documents/'.$id.'/content');
    $this->getJson($url)->assertOk()->assertJsonPath('data.content', ['cells' => [['v' => 'filtered']]]);
    $this->putJson($url, ['content' => $this->payload['content']], Docs::ifMatch($id))
        ->assertOk()->assertJsonPath('data.content', ['cells' => [['v' => 'filtered']]]);
});
