<?php

declare(strict_types=1);

use Vaulter\Database\VaulterDatabase;
use Vaulter\Documents\Actions\Documents\CreateDocumentAction;
use Vaulter\Documents\Actions\Documents\UpdateDocumentContentAction;
use Vaulter\Documents\Actions\Revisions\CreateNamedRevisionAction;
use Vaulter\Documents\Actions\Revisions\RestoreDocumentRevisionAction;
use Vaulter\Documents\Data\Documents\CreateDocumentInput;
use Vaulter\Documents\Data\Documents\UpdateDocumentContentInput;
use Vaulter\Documents\Data\Revisions\CreateNamedRevisionInput;
use Vaulter\Documents\Data\Revisions\RestoreDocumentRevisionInput;
use Vaulter\Documents\Tests\Document\DocumentTestHelpers;
use Vaulter\Drive\Data\CopyOptions;
use Vaulter\Drive\Exceptions\QuotaExceededException;
use Vaulter\Drive\Quota\QuotaCalculator;

beforeEach(function (): void {
    config()->set('vaulter-documents.revisions.checkpoint_interval_seconds', 3600);
    $this->handle = DocumentTestHelpers::drive();
    $this->drive = $this->handle->model();
    $this->context = DocumentTestHelpers::context($this->drive);
    $this->node = app(CreateDocumentAction::class)->execute($this->context, new CreateDocumentInput(
        $this->drive, 'Quota', DocumentTestHelpers::content('original'),
    ));
    $this->size = $this->node->size_bytes;
    $this->quota = app(QuotaCalculator::class);
});

it('charges working JSON and retained checkpoints through edits, trash and purge', function (): void {
    expect($this->drive->refresh()->used_bytes)->toBe(2 * $this->size);
    $sequence = $this->node->sequence;
    foreach (['Привет 🌎, longer content', 'x', 'x'] as $text) {
        $content = DocumentTestHelpers::content($text);
        app(UpdateDocumentContentAction::class)->execute($this->context, new UpdateDocumentContentInput($this->node, $content));
        $size = DocumentTestHelpers::document($this->node)->payload->content_size;
        expect($this->node->refresh()->size_bytes)->toBe($size)
            ->and($this->node->sequence)->toBe($sequence)
            ->and($this->drive->refresh()->used_bytes)->toBe($this->size + $size)
            ->and($this->quota->usedBytes($this->drive->id))->toBe($this->drive->used_bytes);
    }

    app(CreateNamedRevisionAction::class)->execute($this->context, new CreateNamedRevisionInput($this->node, 'named'));
    $used = $this->size + 2 * $size;
    $this->handle->nodes()->trash($this->node->id);
    expect($this->drive->refresh()->used_bytes)->toBe($used)
        ->and($this->quota->trashedBytes($this->drive->id))->toBe($used);
    $this->handle->trash()->purge($this->node->id);
    expect($this->drive->refresh()->used_bytes)->toBe(0)
        ->and($this->quota->usedBytes($this->drive->id))->toBe(0);
});

it('rolls back growth, named checkpoints and copies when the drive is full', function (): void {
    app(VaulterDatabase::class)->write(fn () => $this->drive->forceFill(['quota_bytes' => 2 * $this->size])->save());
    expect(fn () => app(UpdateDocumentContentAction::class)->execute($this->context, new UpdateDocumentContentInput(
        $this->node, DocumentTestHelpers::content(str_repeat('x', 500)),
    )))->toThrow(QuotaExceededException::class)
        ->and(fn () => app(CreateNamedRevisionAction::class)->execute($this->context, new CreateNamedRevisionInput($this->node)))->toThrow(QuotaExceededException::class)
        ->and(fn () => $this->handle->nodes()->copy($this->node->id, options: new CopyOptions(name: 'Copy')))->toThrow(QuotaExceededException::class);
    expect($this->node->refresh()->size_bytes)->toBe($this->size)
        ->and(DocumentTestHelpers::document($this->node)->state_version)->toBe(1)
        ->and(DocumentTestHelpers::revisions($this->node))->toHaveCount(1)
        ->and($this->drive->refresh()->used_bytes)->toBe(2 * $this->size)
        ->and($this->quota->usedBytes($this->drive->id))->toBe(2 * $this->size);
});

it('charges both the dirty checkpoint and the restored head', function (): void {
    $source = DocumentTestHelpers::head($this->node);
    app(UpdateDocumentContentAction::class)->execute($this->context, new UpdateDocumentContentInput(
        $this->node, DocumentTestHelpers::content('edited before restore'),
    ));
    $dirty = $this->node->refresh()->size_bytes;
    app(RestoreDocumentRevisionAction::class)->execute($this->context, new RestoreDocumentRevisionInput($this->node, $source));

    expect($this->node->refresh()->size_bytes)->toBe($this->size)
        ->and(DocumentTestHelpers::revisions($this->node))->toHaveCount(3)
        ->and($this->drive->refresh()->used_bytes)->toBe(3 * $this->size + $dirty)
        ->and($this->quota->usedBytes($this->drive->id))->toBe($this->drive->used_bytes);
});

it('credits pruned checkpoints before enforcing the quota', function (): void {
    config()->set('vaulter-documents.revisions.limit', 1);
    app(VaulterDatabase::class)->write(fn () => $this->drive->forceFill(['quota_bytes' => 3 * $this->size])->save());
    foreach (['first', 'second'] as $label) {
        app(CreateNamedRevisionAction::class)->execute($this->context, new CreateNamedRevisionInput($this->node, $label));
    }
    expect(DocumentTestHelpers::revisions($this->node))->toHaveCount(2)
        ->and($this->drive->refresh()->used_bytes)->toBe(3 * $this->size)
        ->and($this->quota->usedBytes($this->drive->id))->toBe(3 * $this->size);
});

it('repairs old node sizes and usage idempotently even above quota', function (): void {
    app(VaulterDatabase::class)->write(function (): void {
        $this->drive->forceFill(['used_bytes' => 0, 'quota_bytes' => 1])->save();
        $this->node->forceFill(['size_bytes' => 1])->save();
    });
    $migration = require __DIR__.'/../../database/migrations/0001_01_01_000310_backfill_document_sizes_and_quota.php';
    $migration->up();
    $migration->up();
    expect($this->node->refresh()->size_bytes)->toBe($this->size)
        ->and($this->drive->refresh()->used_bytes)->toBe(2 * $this->size);
});
