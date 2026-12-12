<?php

declare(strict_types=1);

use App\Office\OfficeProject;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Documents\Data\Comments\AddCommentInput;
use Vaulter\Documents\Facades\Documents;
use Vaulter\Documents\Models\Documents\Document;
use Vaulter\Documents\Tests\Fixtures\GrantedDocuments;
use Vaulter\Documents\Tests\Fixtures\Types\KeyedType;
use Vaulter\Documents\Tests\Operations\OperationsTestCase;
use Vaulter\Documents\Types\DocumentTypeRegistry;
use Vaulter\Documents\Types\RichTextDocumentType;
use Vaulter\Drive\Exceptions\Access\PermissionDeniedException;
use Vaulter\Drive\Exceptions\Nodes\NodeNotFoundException;
use Vaulter\Drive\Facades\Vaulter;
use Vaulter\Drive\Testing\Access\AccessTestHelpers;
use Vaulter\Drive\Testing\Drive\DriveTestHelpers;
use Vaulter\Testing\Concurrency\ForkRace;

uses(OperationsTestCase::class, DatabaseMigrations::class);

beforeEach(function (): void {
    $examples = dirname(__DIR__, 3).'/docs/guides/examples';
    require_once $examples.'/OfficeProject.php';
    (require $examples.'/OfficeProjectMigration.php')->up();
    $this->project = DriveTestHelpers::host();
    $this->owner = AccessTestHelpers::user(11);
    $this->reviewer = AccessTestHelpers::user(12);
    $this->office = app(OfficeProject::class);
    $this->office->register($this->project, $this->owner);
    $this->drive = Vaulter::drive($this->project)->actingAs($this->owner);
    $this->memo = GrantedDocuments::tiptap('Original text');
});

it('creates one memo without Sheets and gives the invited reviewer comment access only to that memo', function (): void {
    $opened = $this->office->open($this->project, $this->owner, 'v1', $this->memo,
        estimate: static fn () => throw new RuntimeException('Sheets is absent'), reviewer: $this->reviewer);
    expect($opened['memo']['status'])->toBe('ready')
        ->and($opened['memo']['template'])->toBe('v1')
        ->and($opened['estimate'])->toBe(['status' => 'optional']);

    $id = $opened['memo']['node'];
    $guest = $this->drive->actingAs($this->reviewer);
    expect(fn () => $guest->root())->toThrow(NodeNotFoundException::class);
    Documents::comments($guest)->add($id, new AddCommentInput('Please check the total'));
    expect(fn () => Documents::in($guest)->update($id, $this->memo, 1))->toThrow(PermissionDeniedException::class);

    $again = $this->office->open($this->project, $this->reviewer, 'v2', [], createMissing: false);
    expect($again['memo'])->toBe($opened['memo'])
        ->and(Document::query()->count())->toBe(1);

    $grant = $this->drive->access()->grants($id)[0];
    $this->drive->access()->revoke($id, $grant);
    app()->forgetScopedInstances();
    $this->office->open($this->project, $this->owner, 'v2', [], reviewer: $this->reviewer);
    $denied = $this->office->open($this->project, $this->reviewer, 'v2', [], createMissing: false);
    expect($denied['memo'])->toBe(['status' => 'unavailable'])
        ->and($this->drive->access()->grants($id))->toBeEmpty();
});

/** Stand in for the optional document codec. The Drive nodes, documents, revisions, grants and SQL are real. */
function officeProjectWithEstimate(): Closure
{
    $types = new DocumentTypeRegistry(app());
    $types->register(new RichTextDocumentType);
    $types->register(new KeyedType('acme/estimate'));
    $types->freeze();
    app()->instance(DocumentTypeRegistry::class, $types);

    return static fn (): array => ['total' => 41];
}

it('rolls back the estimate and its binding together and resumes only that template after a later edit', function (): void {
    $estimate = officeProjectWithEstimate();
    $this->office = new OfficeProject(app(VaulterDatabase::class), 'acme/estimate');
    $fail = true;
    app(VaulterDatabase::class)->connection()->listen(static function (QueryExecuted $query) use (&$fail): void {
        if ($fail && str_starts_with($query->sql, 'update ') && str_contains($query->sql, 'office_project_materials') && in_array('estimate', $query->bindings, true)) {
            $fail = false;
            throw new RuntimeException('Lost the connection after inserting the workbook');
        }
    });
    $first = $this->office->open($this->project, $this->owner, 'v1', $this->memo, $estimate);
    expect($fail)->toBeFalse()
        ->and($first['estimate'])->toBe(['status' => 'failed'])
        ->and(Document::query()->count())->toBe(1);

    $docs = Documents::in($this->drive);
    $id = $first['memo']['node'];
    $edited = $docs->update($id, GrantedDocuments::tiptap('Preserve this'), 1);
    $paused = $this->office->open($this->project, $this->owner, 'v2', [], $estimate, createMissing: false);
    expect($paused['memo'])->toBe($first['memo'])
        ->and($paused['estimate'])->toBe(['status' => 'pending'])
        ->and(Document::query()->count())->toBe(1);

    $resumed = $this->office->open($this->project, $this->owner, 'v2', GrantedDocuments::tiptap('Replacement'), $estimate);
    expect($resumed['memo'])->toBe($first['memo'])
        ->and($resumed['estimate']['template'])->toBe('v2')
        ->and($docs->content($resumed['estimate']['node'])->type)->toBe('acme/estimate')
        ->and($docs->content($id)->contentHash)->toBe($edited->contentHash)
        ->and($docs->content($id)->stateVersion)->toBe($edited->stateVersion)
        ->and(Document::query()->count())->toBe(2);

    $again = $this->office->open($this->project, $this->owner, 'v3', [], static fn () => throw new RuntimeException('Unexpected template read'));
    expect($again)->toBe($resumed);
});

it('does not regrant a revoked owner or create the missing workbook on retry', function (): void {
    officeProjectWithEstimate();
    $this->office = new OfficeProject(app(VaulterDatabase::class), 'acme/estimate');
    $first = $this->office->open($this->project, $this->owner, 'v1', $this->memo);
    $system = $this->drive->asSystem('Revoke access');
    $root = $system->root();
    $system->access()->revoke($root, $system->access()->grants($root)[0]);
    app()->forgetScopedInstances();

    $retry = $this->office->open($this->project, $this->owner, 'v2', $this->memo,
        static fn () => throw new RuntimeException('Revoked actor must not load the estimate template'));
    expect($first['memo']['status'])->toBe('ready')
        ->and($retry['memo'])->toBe(['status' => 'unavailable'])
        ->and($retry['estimate'])->toBe(['status' => 'unavailable'])
        ->and($system->access()->grants($root))->toBeEmpty()
        ->and(Document::query()->count())->toBe(1);
});

it('binds one memo and one estimate for competing templates, racing the requests on PostgreSQL', function (): void {
    $estimate = officeProjectWithEstimate();
    $project = $this->project;
    $owner = $this->owner;
    $reviewer = $this->reviewer;
    $memo = $this->memo;
    $tasks = array_map(static fn (string $version): Closure => static fn (): array => (new OfficeProject(app(VaulterDatabase::class), 'acme/estimate'))
        ->open($project, $owner, $version, $memo, $estimate, $reviewer), ['v1', 'v2']);
    if (app(VaulterDatabase::class)->driver() === 'pgsql') {
        ForkRace::skipUnlessSupported($this);
        $results = [];
        foreach (ForkRace::run($tasks) as $outcome) {
            expect($outcome->ok)->toBeTrue((string) $outcome->message);
            $results[] = $outcome->value;
        }
    } else {
        $results = [$tasks[0](), $tasks[1]()];
    }

    expect($results[0])->toBe($results[1])
        ->and($results[0]['memo']['status'])->toBe('ready')
        ->and($results[0]['estimate']['status'])->toBe('ready')
        ->and($this->drive->access()->grants($results[0]['memo']['node']))->toHaveCount(1)
        ->and(Document::query()->count())->toBe(2);
});

it('preserves a missing or damaged link for repair instead of creating a replacement', function (): void {
    $first = $this->office->open($this->project, $this->owner, 'v1', $this->memo);
    $id = $first['memo']['node'];
    $binding = app(VaulterDatabase::class)->connection()->table('office_project_materials')->where('purpose', 'memo');
    $this->drive->nodes()->rename($id, 'Renamed by author');
    $binding->update(['node_id' => null]);
    $damaged = $this->office->open($this->project, $this->owner, 'v2', $this->memo);
    expect($damaged['memo'])->toBe(['status' => 'failed'])
        ->and((clone $binding)->value('node_id'))->toBeNull();

    $binding->update(['node_id' => $id]);
    $this->drive->nodes()->trash($id);
    $trashed = $this->office->open($this->project, $this->owner, 'v2', $this->memo);
    expect($trashed['memo'])->toBe(['status' => 'unavailable'])
        ->and((clone $binding)->value('node_id'))->toBe($id)
        ->and(Document::query()->count())->toBe(1);
});
