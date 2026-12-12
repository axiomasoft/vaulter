<?php

declare(strict_types=1);

use App\Office\OfficeRestoreResult;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Response;
use Illuminate\Testing\TestResponse;
use Vaulter\Configuration\DatabaseOptions;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Documents\Enums\Documents\DocumentWriteMode;
use Vaulter\Documents\Models\Revisions\DocumentRevision;
use Vaulter\Documents\Tests\Fixtures\GrantedDocuments as Granted;
use Vaulter\Documents\Tests\Http\DocumentsV1 as Docs;
use Vaulter\Documents\Tests\Operations\OperationsTestCase;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Testing\Access\AccessTestHelpers;
use Vaulter\Events\Outbox\Models\OutboxEvent;

uses(OperationsTestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    require_once dirname(__DIR__, 3).'/docs/guides/examples/OfficeRestoreResult.php';
    Granted::configure();
    $this->node = Granted::document();
    $this->id = (string) $this->node->getKey();
    $this->base = Docs::url('documents/'.$this->id);
    $this->source = Granted::aggregate($this->node)->current_revision_id;
    $this->restore = $this->base.'/revisions/'.$this->source.'/restore';
    $this->actingAs(AccessTestHelpers::user(1));
});

function officeResponse(TestResponse $response): Response
{
    return new Response(new PsrResponse($response->status(), $response->headers->all(), $response->getContent()));
}

it('keeps the original confirmation separate from the current head after a lost response', function (): void {
    $headers = Docs::ifMatch($this->id) + ['Idempotency-Key' => 'restore-17'];
    $before = DocumentRevision::query()->count();
    $first = $this->postJson($this->restore, [], $headers)->assertOk()->assertHeaderMissing('Idempotent-Replayed');
    $revision = $first->json('data.revision_id');
    expect($revision)->not->toBeNull()->and((string) $revision)->not->toBe((string) $this->source);
    $original = officeResponse($first);
    $head = officeResponse($this->getJson($this->base.'/content')->assertOk());

    AccessTestHelpers::grant($this->node, RoleRegistry::WRITER, subjectId: 2);
    $this->actingAs(AccessTestHelpers::user(2));
    Docs::put($this->id, Docs::doc('Later edit'), Docs::etag($this->id))->assertOk();
    $this->actingAs(AccessTestHelpers::user(1));
    $events = OutboxEvent::query()->orderBy('outbox_seq')->pluck('event_id')->all();
    expect($events)->not->toBeEmpty();
    $again = $this->postJson($this->restore, [], $headers)
        ->assertOk()->assertHeader('Idempotent-Replayed', 'true')->assertJsonPath('data.revision_id', $revision);
    app()->forgetScopedInstances();
    $current = $this->getJson($this->base.'/content')->assertOk()->assertJsonPath('data.content.content.0.content.0.text', 'Later edit');
    expect($again->json('data'))->toBe($first->json('data'))
        ->and($current->json('data.state_version'))->toBe($first->json('data.state_version') + 1)
        ->and(DocumentRevision::query()->count())->toBe($before + 1)
        ->and(OutboxEvent::query()->orderBy('outbox_seq')->pluck('event_id')->all())->toBe($events);

    expect(OfficeRestoreResult::observe(null, $head))->toBe(['outcome' => 'unknown', 'revision' => null, 'current' => 'unchecked'])
        ->and(OfficeRestoreResult::observe($original, $head))->toBe(['outcome' => 'confirmed', 'revision' => $revision, 'current' => 'same'])
        ->and(OfficeRestoreResult::observe(officeResponse($again), officeResponse($current)))
        ->toBe(['outcome' => 'replayed', 'revision' => $revision, 'current' => 'changed']);

    $this->postJson($this->restore, [], Docs::ifMatch($this->id))->assertOk();
    $newGeneration = officeResponse($this->getJson($this->base.'/content')->assertOk());
    expect(OfficeRestoreResult::observe(officeResponse($again), $newGeneration)['current'])->toBe('generation_changed');
});

it('refuses another body under the original checkpoint key without writing twice', function (): void {
    $headers = ['Idempotency-Key' => 'checkpoint-11'];
    $url = $this->base.'/revisions';
    $first = $this->postJson($url, ['label' => 'Budget'], $headers)->assertCreated();
    $events = OutboxEvent::query()->count();
    $versions = DocumentRevision::query()->count();
    $this->postJson($url, ['label' => 'Replacement'], $headers)
        ->assertStatus(422)->assertJsonPath('code', 'idempotency_key_reused');
    $this->postJson($url, ['label' => 'Budget'], $headers)
        ->assertCreated()->assertHeader('Idempotent-Replayed', 'true')->assertJsonPath('data.id', $first->json('data.id'));
    expect(DocumentRevision::query()->count())->toBe($versions)->and(OutboxEvent::query()->count())->toBe($events);
});

it('distinguishes an expired receipt from a stale base or loss of access', function (): void {
    $grant = AccessTestHelpers::grant($this->node, RoleRegistry::WRITER, subjectId: 7);
    $this->actingAs(AccessTestHelpers::user(7));
    $headers = Docs::ifMatch($this->id) + ['Idempotency-Key' => 'restore-18'];
    $first = $this->postJson($this->restore, [], $headers)->assertOk();
    $reused = $this->postJson($this->restore, [], Docs::ifMatch($this->id) + ['Idempotency-Key' => 'restore-18'])
        ->assertStatus(422)->assertJsonPath('code', 'idempotency_key_reused');
    $table = app(DatabaseOptions::class)->table('idempotency_keys');
    app(VaulterDatabase::class)->connection()->table($table)->where('idempotency_key', base64_encode('restore-18'))
        ->update(['expires_at' => now()->subHour()]);
    $expired = $this->postJson($this->restore, [], $headers)->assertGone()->assertJsonPath('code', 'idempotency_key_expired');
    $conflict = $this->postJson($this->restore, [], ['If-Match' => $headers['If-Match']])
        ->assertStatus(412)->assertJsonPath('code', 'document_state_mismatch');
    app(VaulterDatabase::class)->write(static fn () => $grant->delete());
    app()->forgetScopedInstances();
    $hidden = $this->getJson($this->base.'/content')->assertNotFound();
    expect(Granted::aggregate($this->node)->state_version)->toBe($first->json('data.state_version'));

    expect(OfficeRestoreResult::observe(officeResponse($expired))['outcome'])->toBe('expired')
        ->and(OfficeRestoreResult::observe(officeResponse($conflict))['outcome'])->toBe('conflict')
        ->and(OfficeRestoreResult::observe(officeResponse($reused))['outcome'])->toBe('conflict')
        ->and(OfficeRestoreResult::observe(officeResponse($first), officeResponse($hidden)))
        ->toBe(['outcome' => 'unavailable', 'revision' => null, 'current' => 'unchecked']);
});

it('never promotes an incomplete reply or unavailable head to a verified current write', function (): void {
    $incomplete = new Response(new PsrResponse(200, [], '{"data":{"revision_id":"1"}}'));
    $emptyTag = new Response(new PsrResponse(200, [], '{"data":{"collab_epoch":1,"etag":""}}'));
    $offline = new Response(new PsrResponse(503));
    $first = $this->postJson($this->restore, [], Docs::ifMatch($this->id) + ['Idempotency-Key' => 'restore-19'])->assertOk();
    $write = officeResponse($first);
    expect(OfficeRestoreResult::observe($incomplete)['outcome'])->toBe('unknown')
        ->and(OfficeRestoreResult::observe($offline)['outcome'])->toBe('unknown')
        ->and(OfficeRestoreResult::observe($write, $offline)['current'])->toBe('unchecked')
        ->and(OfficeRestoreResult::observe($write, $incomplete)['current'])->toBe('unchecked')
        ->and(OfficeRestoreResult::observe($write, $emptyTag))
        ->toBe(['outcome' => 'confirmed', 'revision' => $first->json('data.revision_id'), 'current' => 'unchecked'])
        ->and(OfficeRestoreResult::observe($write)['current'])->toBe('unchecked');
});

it('restores an unbound legacy checkpoint as snapshot and fences a pending edit', function (): void {
    // Model a checkpoint written before write_mode and before any protocol binding.
    app(VaulterDatabase::class)->write(function (): void {
        DocumentRevision::query()->whereKey($this->source)->update(['write_mode' => null]);
        DocumentRevision::query()->findOrFail($this->source)->syncState()->delete();
    });
    $legacy = DocumentRevision::query()->findOrFail($this->source);
    expect($legacy->syncState)->toBeNull()->and($legacy->write_mode)->toBeNull();
    Docs::put($this->id, Docs::doc('Before restore'), Docs::etag($this->id))->assertOk();
    // Restore must switch the newer journal back to snapshot mode for this unbound source.
    app(VaulterDatabase::class)->write(fn () => Granted::aggregate($this->node)->forceFill(['write_mode' => DocumentWriteMode::Journal])->save());
    $old = Docs::etag($this->id);
    $epoch = Granted::aggregate($this->node)->collab_epoch;
    $restored = $this->postJson($this->restore, [], ['If-Match' => $old])->assertOk()
        ->assertJsonPath('data.collab_epoch', $epoch + 1);
    Docs::put($this->id, Docs::doc('Late write'), $old)->assertStatus(412)->assertJsonPath('code', 'document_state_mismatch');
    expect($legacy->fresh()->write_mode)->toBeNull()
        ->and(Granted::aggregate($this->node)->write_mode)->toBe(DocumentWriteMode::Snapshot)
        ->and(DocumentRevision::query()->findOrFail($restored->json('data.revision_id'))->write_mode)->toBe(DocumentWriteMode::Snapshot);
    $this->getJson($this->base.'/content')->assertOk()->assertJsonPath('data.content.content.0.content.0.text', 'Draft');
    Docs::put($this->id, Docs::doc('New edit'), $restored->headers->get('ETag'))->assertOk();
});
