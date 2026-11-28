<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Documents\Actions\Documents\CreateDocumentAction;
use Vaulter\Documents\Actions\Documents\UpdateDocumentContentAction;
use Vaulter\Documents\Actions\Revisions\CreateNamedRevisionAction;
use Vaulter\Documents\Actions\Revisions\RestoreDocumentRevisionAction;
use Vaulter\Documents\Content\OpaqueContent;
use Vaulter\Documents\Data\Documents\CreateDocumentInput;
use Vaulter\Documents\Data\Documents\UpdateDocumentContentInput;
use Vaulter\Documents\Data\Revisions\CreateNamedRevisionInput;
use Vaulter\Documents\Data\Revisions\RestoreDocumentRevisionInput;
use Vaulter\Documents\Events\Documents\DocumentContentUpdated;
use Vaulter\Documents\Events\Revisions\DocumentRevisionCreated;
use Vaulter\Documents\Exceptions\StaleDocumentStateException;
use Vaulter\Documents\Models\Documents\Document;
use Vaulter\Documents\Tests\Document\DocumentTestHelpers;
use Vaulter\Documents\Tests\Fixtures\StateWrites;
use Vaulter\Documents\Tests\Fixtures\Types\OpaqueNoteType;
use Vaulter\Documents\Tests\Types\TypesTestCase;
use Vaulter\Drive\Models\Node;
use Vaulter\Drive\Testing\Drive\DriveTestHelpers;
use Vaulter\Exceptions\Nodes\SequenceOverflowException;

/*
 * The content validator of a document: state_version moves by exactly one per
 * effective write of the working state, an identical write is a no-op, and a stale
 * expectation is refused (412 document_state_mismatch) before anything is written.
 * These scenarios replace the document cases of the node-sequence regression.
 */
function stateVersionDocument(): Node
{
    $drive = DocumentTestHelpers::drive();

    return app(CreateDocumentAction::class)->execute(DocumentTestHelpers::context($drive->model()), new CreateDocumentInput(
        storage: $drive->model(),
        name: 'State version '.bin2hex(random_bytes(3)),
        content: DocumentTestHelpers::content('initial'),
        parent: DriveTestHelpers::model($drive->root()),
    ));
}

it('starts at one and counts each changed write once; an identical write is a no-op', function (): void {
    // Collaborative JSON saves reseed even identical content. This case exercises
    // the noncollaborative no-op; CollaborationBindingTransitionTest pins the fence.
    TypesTestCase::installTypes([OpaqueNoteType::class]);
    $drive = DocumentTestHelpers::drive();
    $node = app(CreateDocumentAction::class)->execute(DocumentTestHelpers::context($drive), new CreateDocumentInput(
        storage: $drive->model(),
        name: 'Noncollaborative state version',
        content: OpaqueContent::fromArray(['cells' => ['initial']]),
        parent: DriveTestHelpers::model($drive->root()),
        type: OpaqueNoteType::KEY,
    ));
    $action = app(UpdateDocumentContentAction::class);
    expect(DocumentTestHelpers::document($node)->state_version)->toBe(1);

    $content = OpaqueContent::fromArray(['cells' => ['first']]);
    $first = $action->execute(DocumentTestHelpers::context($node), new UpdateDocumentContentInput(node: $node, content: $content, expectedStateVersion: 1));
    Event::fake([DocumentContentUpdated::class]);
    $same = $action->execute(DocumentTestHelpers::context($node), new UpdateDocumentContentInput(node: $node, content: $content, expectedStateVersion: 2));

    expect($first->changed)->toBeTrue()
        ->and($first->document->state_version)->toBe(2)
        ->and($same->changed)->toBeFalse()
        ->and($same->checkpoint)->toBeNull()
        ->and(DocumentTestHelpers::document($node)->state_version)->toBe(2);
    Event::assertNotDispatched(DocumentContentUpdated::class);
});

it('keeps the version and hash of a legacy opaque payload on an identical save', function (): void {
    TypesTestCase::installTypes([OpaqueNoteType::class]);
    $drive = DocumentTestHelpers::drive();
    $content = ['meta' => (object) ['b' => 2, 'aa' => 1], 'box' => (object) []];
    $node = app(CreateDocumentAction::class)->execute(DocumentTestHelpers::context($drive), new CreateDocumentInput(
        storage: $drive->model(), name: 'Legacy opaque object', type: OpaqueNoteType::KEY,
        content: OpaqueContent::fromArray($content), parent: DriveTestHelpers::model($drive->root()),
    ));
    // The previous hasher sorted the root keys but kept the insertion order inside stdClass.
    $legacyHash = hash('sha256', '{"box":{},"meta":{"b":2,"aa":1}}');
    DocumentTestHelpers::document($node)->payload()->update(['content_hash' => $legacyHash]);

    $action = app(UpdateDocumentContentAction::class);
    $save = fn (array $data) => $action->execute(DocumentTestHelpers::context($node), new UpdateDocumentContentInput(
        node: $node, content: OpaqueContent::fromArray($data), expectedStateVersion: 1,
    ));
    $content['meta'] = (object) ['aa' => 1, 'b' => 2];
    expect($save($content)->changed)->toBeFalse()
        ->and(DocumentTestHelpers::document($node)->payload?->content_hash)->toBe($legacyHash);

    $content['box'] = [];
    expect($save($content)->changed)->toBeTrue()
        ->and(DocumentTestHelpers::document($node)->state_version)->toBe(2);
});

it('checks a stale expectation before an identical write and leaves no side effects', function (): void {
    $node = stateVersionDocument();
    $action = app(UpdateDocumentContentAction::class);
    $content = DocumentTestHelpers::content('saved');
    $action->execute(DocumentTestHelpers::context($node), new UpdateDocumentContentInput(node: $node, content: $content, expectedStateVersion: 1));
    $before = DocumentTestHelpers::document($node);
    Event::fake([DocumentContentUpdated::class]);

    try {
        $action->execute(DocumentTestHelpers::context($node), new UpdateDocumentContentInput(node: $node, content: $content, expectedStateVersion: 1));
        $this->fail('A stale expectation must be refused.');
    } catch (StaleDocumentStateException $exception) {
        expect($exception->httpStatus())->toBe(412)
            ->and($exception->problemCode())->toBe('document_state_mismatch')
            ->and([$exception->expected, $exception->actual])->toBe([1, 2]);
    }

    $after = DocumentTestHelpers::document($node);
    expect($after->state_version)->toBe($before->state_version)
        ->and($after->payload?->content_hash)->toBe($before->payload?->content_hash)
        ->and(DocumentTestHelpers::revisions($node))->toHaveCount(1);
    Event::assertNotDispatched(DocumentContentUpdated::class);
});

it('compares the expectation with the locked row, not with a stale caller model', function (): void {
    $node = stateVersionDocument();
    $stale = $node->replicate();
    $stale->setRawAttributes($node->getAttributes(), sync: true);
    $stale->exists = true;
    $action = app(UpdateDocumentContentAction::class);
    $action->execute(DocumentTestHelpers::context($node), new UpdateDocumentContentInput(node: $node, content: DocumentTestHelpers::content('new state')));

    $updated = $action->execute(DocumentTestHelpers::context($stale), new UpdateDocumentContentInput(
        node: $stale,
        content: DocumentTestHelpers::content('latest edit'),
        expectedStateVersion: 2,
    ));

    expect($updated->document->state_version)->toBe(3)
        ->and($updated->document->tipTapContent()->toArray())->toBe(DocumentTestHelpers::content('latest edit')->toArray());
});

it('takes named checkpoints without moving the state; restore moves state and epoch and honours its expectation', function (): void {
    $node = stateVersionDocument();
    $first = DocumentTestHelpers::head($node);

    $named = app(CreateNamedRevisionAction::class)->execute(DocumentTestHelpers::context($node), new CreateNamedRevisionInput(node: $node, label: 'checkpoint'));
    expect(DocumentTestHelpers::document($node)->state_version)->toBe(1)
        ->and($named->state_version)->toBe(1);

    Event::fake([DocumentRevisionCreated::class]);
    expect(fn () => app(RestoreDocumentRevisionAction::class)->execute(DocumentTestHelpers::context($node), new RestoreDocumentRevisionInput(node: $node, revision: $first->id, expectedStateVersion: 0)))
        ->toThrow(StaleDocumentStateException::class);
    expect(DocumentTestHelpers::revisions($node))->toHaveCount(2);
    Event::assertNotDispatched(DocumentRevisionCreated::class);

    $restored = app(RestoreDocumentRevisionAction::class)->execute(DocumentTestHelpers::context($node), new RestoreDocumentRevisionInput(node: $node, revision: $first->id, expectedStateVersion: 1));
    $document = DocumentTestHelpers::document($node);
    expect($document->state_version)->toBe(2)
        ->and($document->collab_epoch)->toBe(1)
        ->and($restored->state_version)->toBe(2)
        ->and($document->current_revision_id)->toEqual($restored->id);
});

it('counts Yjs and projection changes while an identical Yjs state is a no-op', function (): void {
    $node = stateVersionDocument();
    StateWrites::yjs($node, "first\0state");
    StateWrites::yjs($node, "second\0state");
    expect(DocumentTestHelpers::document($node)->state_version)->toBe(3);

    $same = StateWrites::yjs($node, "second\0state");
    expect($same->changed)->toBeFalse()
        ->and(DocumentTestHelpers::document($node)->state_version)->toBe(3);

    StateWrites::yjs($node, "second\0state", DocumentTestHelpers::content('projection changed')->toArray());
    $document = DocumentTestHelpers::document($node);
    expect($document->state_version)->toBe(4)
        ->and($document->syncState?->collab_state)->toBe("second\0state")
        ->and($document->collab_epoch)->toBe(0);
});

it('replacing the JSON of a document with Yjs state drops that state and keeps its generation', function (): void {
    $node = stateVersionDocument();
    StateWrites::yjs($node, "room\0state");

    $result = app(UpdateDocumentContentAction::class)->execute(DocumentTestHelpers::context($node), new UpdateDocumentContentInput(
        node: $node,
        content: DocumentTestHelpers::content('replaced from REST'),
    ));

    expect($result->epochChanged)->toBeFalse()
        ->and($result->document->collab_epoch)->toBe(0)
        ->and($result->document->syncState?->collab_state)->toBeNull()
        ->and($result->document->syncState?->collab_state_size)->toBeNull();
});

it('refuses a negative expectation', function (): void {
    $node = stateVersionDocument();

    expect(fn () => app(UpdateDocumentContentAction::class)->execute(DocumentTestHelpers::context($node), new UpdateDocumentContentInput(
        node: $node,
        content: DocumentTestHelpers::content('x'),
        expectedStateVersion: -1,
    )))->toThrow(InvalidArgumentException::class);
});

it('rolls back content and checkpoint writes when the state version is exhausted', function (): void {
    config()->set('vaulter-documents.revisions.checkpoint_interval_seconds', 0);
    $node = stateVersionDocument();
    app(VaulterDatabase::class)->write(fn () => Document::query()->where('node_id', $node->id)->update(['state_version' => PHP_INT_MAX]));
    $before = DocumentTestHelpers::document($node);
    Event::fake([DocumentContentUpdated::class]);

    expect(fn () => app(UpdateDocumentContentAction::class)->execute(DocumentTestHelpers::context($node), new UpdateDocumentContentInput(
        node: $node,
        content: DocumentTestHelpers::content('uncommitted'),
        expectedStateVersion: PHP_INT_MAX,
    )))->toThrow(SequenceOverflowException::class);

    $after = DocumentTestHelpers::document($node);
    expect($after->state_version)->toBe(PHP_INT_MAX)
        ->and($after->payload?->content_hash)->toBe($before->payload?->content_hash)
        ->and($after->current_revision_id)->toEqual($before->current_revision_id)
        ->and(DocumentTestHelpers::revisions($node))->toHaveCount(1);
    Event::assertNotDispatched(DocumentContentUpdated::class);
});
