<?php

declare(strict_types=1);

use App\Office\OfficeCapabilities;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Documents\Exceptions\DocumentTypeUnavailableException;
use Vaulter\Documents\Facades\Documents;
use Vaulter\Documents\Models\Documents\Document;
use Vaulter\Documents\Tests\Document\DocumentTestHelpers;
use Vaulter\Documents\Tests\Http\DocumentsV1 as Docs;
use Vaulter\Documents\Tests\Operations\OperationsTestCase;
use Vaulter\Documents\Types\DocumentTypeRegistry;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Exceptions\Access\PermissionDeniedException;
use Vaulter\Drive\Testing\Access\AccessTestHelpers;
use Vaulter\Drive\Testing\Drive\DriveTestHelpers;
use Vaulter\Integration\Tests\Modules\Fixtures\Apps\AppSets;
use Vaulter\Kernel;
use Vaulter\Operations\OperationCatalog;
use Vaulter\Testing\Concerns\FreshApplication;

uses(OperationsTestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    require_once dirname(__DIR__, 3).'/docs/guides/examples/OfficeCapabilities.php';
});

/** @return array<string, string> */
function officeOperationOwners(Application $app): array
{
    $console = $app->make(ConsoleKernel::class);
    expect($console->call('vaulter:operations', ['--json' => true]))->toBe(0);
    $report = json_decode($console->output(), true, flags: JSON_THROW_ON_ERROR);

    return array_column($report['operations'], 'module', 'operation');
}

it('maps every Office capability and confirms the commands of the active base modules', function (): void {
    $source = file_get_contents(dirname(__DIR__, 3).'/release/office-profiles.json');
    $profiles = json_decode($source, true, flags: JSON_THROW_ON_ERROR)['profiles'];
    $all = array_merge(...array_values(array_column($profiles, 'capabilities')));
    $base = $profiles['core-documents']['capabilities'];
    $host = new OfficeCapabilities(app(Kernel::class), app(DocumentTypeRegistry::class),
        officeOperationOwners(app()), ['drive.share_links' => true, 'documents.comments' => true]);

    expect(array_keys(OfficeCapabilities::CHECKS))->toEqualCanonicalizing($all);
    foreach ($all as $key) {
        if (in_array($key, $base, true)) {
            expect($host->status($key))->toBe('ready', $key);
            $check = OfficeCapabilities::CHECKS[$key];
            expect(app(OperationCatalog::class)->module($check['command']))->toBe($check['module']);
        } else {
            expect($host->status($key))->not->toBe('ready', $key);
        }
    }
});

it('limits editing to the acting writer while preserving reading for older clients', function (): void {
    $drive = DriveTestHelpers::drive();
    $note = Documents::in($drive)->create('Memo');
    AccessTestHelpers::grant($note, RoleRegistry::READER, subjectId: 7);
    AccessTestHelpers::grant($note, RoleRegistry::WRITER, subjectId: 8);
    $reader = $drive->actingAs(AccessTestHelpers::user(7));
    $writer = $drive->actingAs(AccessTestHelpers::user(8));
    $host = new OfficeCapabilities(app(Kernel::class), app(DocumentTypeRegistry::class), officeOperationOwners(app()));
    $client = ['documents.rich_text', 'ai.comments', 'future.edit', 'sheets.workbooks'];

    foreach ([$reader, $writer] as $actor) {
        $snapshot = Documents::in($actor)->content($note);
        $metadata = Documents::in($actor)->metadata($note);
        $abilities = $actor->nodes()->abilities($note)->flags;
        $allows = static fn (string $key): bool => $key === 'documents.rich_text' && $abilities['edit'];
        expect($host->available($client, $allows, $snapshot, $metadata))
            ->toBe($actor === $writer ? ['documents.rich_text'] : [])
            ->and($host->available(['future.edit'], $allows, $snapshot, $metadata))->toBe([]);
    }

    $change = DocumentTestHelpers::content('Reviewed')->toArray();
    expect(fn () => Documents::in($reader)->update($note, $change, expectedStateVersion: 1))
        ->toThrow(PermissionDeniedException::class);
    $this->actingAs(AccessTestHelpers::user(8));
    $this->putJson('api/vaulter/v1/documents/'.$note->id.'/content', ['content' => $change], Docs::ifMatch($note->id))
        ->assertOk();
    $after = Documents::in($reader)->content($note);
    expect(data_get($after->content->toArray(), 'content.0.content.0.text'))->toBe('Reviewed')
        ->and($after->stateVersion)->toBe(2);
});

it('never offers snapshot autosave against a stale head or a journal writer', function (): void {
    $documents = Documents::in(DriveTestHelpers::drive());
    $note = $documents->create('Memo');
    $snapshot = $documents->content($note);
    $host = new OfficeCapabilities(app(Kernel::class), app(DocumentTypeRegistry::class), officeOperationOwners(app()));
    $client = ['documents.rich_text'];
    $allow = static fn (): bool => true;

    $documents->update($note, DocumentTestHelpers::content('New head')->toArray());
    expect($host->available($client, $allow, $snapshot, $documents->metadata($note)))->toBe([]);
    app(VaulterDatabase::class)->write(fn () => Document::query()->where('node_id', $note->id)->update(['write_mode' => 'journal']));
    expect($host->available($client, $allow, $documents->content($note), $documents->metadata($note)))->toBe([]);
});

it('leaves an existing workbook opaque and unchanged without the Sheets extension', function (): void {
    $documents = Documents::in(DriveTestHelpers::drive());
    $node = $documents->create('Budget');
    $stored = Document::query()->where('node_id', $node->id)->firstOrFail();
    $payload = ['native' => ['id' => 'book', 'sheets' => ['cost' => ['name' => 'Cost']]]];
    // Simulate working state left by a removed extension without loading its provider.
    app(VaulterDatabase::class)->write(function () use ($stored, $payload): void {
        $stored->forceFill(['type' => 'vaulter/spreadsheet', 'schema_version' => 2])->save();
        $stored->payload->forceFill(['content' => $payload])->save();
    });
    $before = $stored->fresh()->payload->getRawOriginal('content');
    $snapshot = $documents->content($node->id);
    $host = new OfficeCapabilities(app(Kernel::class), app(DocumentTypeRegistry::class), officeOperationOwners(app()));
    expect($snapshot->type)->toBe('vaulter/spreadsheet')
        ->and($snapshot->typeAvailable)->toBeFalse()
        ->and($snapshot->editable)->toBeFalse()
        ->and($snapshot->content->toArray())->toEqual($payload)
        ->and($host->available(array_keys(OfficeCapabilities::CHECKS), static fn (): bool => true, $snapshot, $documents->metadata($node)))->toBe([])
        ->and(fn () => $documents->update($node->id, [], expectedStateVersion: 1))
        ->toThrow(DocumentTypeUnavailableException::class)
        ->and($stored->fresh()->payload->getRawOriginal('content'))->toBe($before)
        ->and($documents->content($node->id)->stateVersion)->toBe(1);
});

it('recompiles capabilities when Documents is disabled even if its command remains in the reference', function (): void {
    $set = AppSets::get('+documents');
    $active = FreshApplication::boot(case: $set->testCase());
    $owners = officeOperationOwners($active);
    $on = new OfficeCapabilities($active->make(Kernel::class), $active->make(DocumentTypeRegistry::class), $owners);
    $disabled = FreshApplication::boot($set->off(), case: $set->testCase());
    $off = new OfficeCapabilities($disabled->make(Kernel::class), null, officeOperationOwners($disabled));
    $drive = FreshApplication::boot(case: AppSets::get('core+media+drive')->testCase());
    $absent = new OfficeCapabilities($drive->make(Kernel::class), null, officeOperationOwners($drive));
    $client = ['drive.files', 'documents.rich_text'];

    expect($active->make(Kernel::class)->fingerprint())->not->toBe($disabled->make(Kernel::class)->fingerprint())
        ->and(officeOperationOwners($disabled)['documents.documents.update_content'])->toBe('documents')
        ->and($on->status('documents.rich_text'))->toBe('ready')
        ->and($off->status('documents.rich_text'))->toBe('disabled')
        ->and($absent->status('documents.rich_text'))->toBe('missing_module')
        ->and($off->available($client, static fn (): bool => true))->toBe(['drive.files']);
});

it('requires a current owner, installed type and explicit adapter readiness', function (): void {
    $kernel = app(Kernel::class);
    $types = app(DocumentTypeRegistry::class);
    $owners = officeOperationOwners(app());
    $owners['documents.documents.update_content'] = 'drive';
    $wrongOwner = new OfficeCapabilities($kernel, $types, $owners);
    $disabled = new OfficeCapabilities($kernel, null, $owners, ['ai.mcp' => false]);
    $enabled = new OfficeCapabilities($kernel, $types, $owners, ['ai.mcp' => true]);
    expect($wrongOwner->status('documents.rich_text'))->toBe('missing_command')
        ->and($disabled->status('documents.rich_text'))->toBe('missing_type')
        ->and($wrongOwner->status('ai.mcp'))->toBe('missing_adapter')
        ->and($disabled->status('ai.mcp'))->toBe('disabled')
        ->and($enabled->status('ai.mcp'))->toBe('ready')
        ->and($enabled->status('future.edit'))->toBe('unsupported');
});
