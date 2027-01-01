<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Vaulter\Configuration\DatabaseOptions;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Testing\Fixtures\TestUser;
use Vaulter\Webhooks\Models\WebhookEndpoint;
use Vaulter\Webhooks\Testing\WebhookTestHelpers;

beforeEach(function (): void {
    config()->set('vaulter.ids.strategy', 'ulid');
    $this->artisan('migrate:fresh', ['--force' => true])->assertSuccessful();
    config()->set('vaulter-webhooks.manage_ability');
    $this->actingAs((new TestUser)->forceFill(['id' => 1]));
});

it('widens legacy endpoint URLs once and preserves endpoints and deliveries on replay and rollback', function (): void {
    $db = app(VaulterDatabase::class)->connection();
    $schema = $db->getSchemaBuilder();
    $table = app(DatabaseOptions::class)->table('webhook_endpoints');
    $migration = require __DIR__.'/../../database/migrations/0001_01_01_000406_add_long_url_support_to_v_webhook_endpoints_table.php';

    // The create migration already uses the new width. Reproduce the previous column on enforcing engines.
    if ($db->getDriverName() !== 'sqlite') {
        $schema->table($table, static fn (Blueprint $blueprint) => $blueprint->string('url', 255)->change());
    }
    $legacy = WebhookTestHelpers::endpoint();
    $delivery = WebhookTestHelpers::delivery($legacy);
    $migration->up();

    $url = str_pad('https://hooks.test/', 2048, 'a');
    $long = WebhookTestHelpers::endpoint(['url' => $url]);
    $db->enableQueryLog();
    $migration->up();
    $migration->down();
    $migration->up();
    $db->disableQueryLog();

    expect(implode("\n", array_column($db->getQueryLog(), 'query')))->not->toMatch('/\b(?:alter|drop|create) table\b/i')
        ->and($legacy->fresh()->url)->toBe($legacy->url)
        ->and($delivery->fresh()->endpoint_id)->toBe($legacy->id)
        ->and($long->fresh()->url)->toBe($url);
});

it('persists long URLs intact on registration and update', function (int $length): void {
    $path = 'api/vaulter/v1/webhook-endpoints';
    $url = str_pad('https://hooks.test/', $length, 'a');
    $updated = str_pad('https://hooks.test/', $length, 'b');

    $id = $this->postJson($path, ['url' => $url, 'events' => ['folder.created']])
        ->assertCreated()->assertJsonPath('data.url', $url)->json('data.id');
    $endpoint = WebhookEndpoint::query()->findOrFail($id);
    expect($endpoint->url)->toBe($url);

    $this->patchJson($path.'/'.$id, ['url' => $updated], ['If-Match' => webhookTag($id)])
        ->assertOk()->assertJsonPath('data.url', $updated);
    expect($endpoint->refresh()->url)->toBe($updated);
})->with([256, 2048]);

it('rejects a 2049-character URL on registration and update without writing it', function (): void {
    $path = 'api/vaulter/v1/webhook-endpoints';
    $url = str_pad('https://hooks.test/', 2049, 'a');
    $this->postJson($path, ['url' => $url, 'events' => ['folder.created']])
        ->assertUnprocessable()->assertJsonValidationErrors('url');
    expect(WebhookEndpoint::query()->count())->toBe(0);

    $endpoint = WebhookTestHelpers::endpoint();
    $this->patchJson($path.'/'.$endpoint->id, ['url' => $url], ['If-Match' => webhookTag($endpoint->id)])
        ->assertUnprocessable()->assertJsonValidationErrors('url');
    expect($endpoint->refresh()->url)->toBe('https://hooks.test/receive')
        ->and($endpoint->version)->toBe(0);
});
