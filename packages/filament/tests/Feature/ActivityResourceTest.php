<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Livewire\Livewire;
use Livewire\Mechanisms\DataStore;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Enums\Access\GrantScope;
use Vaulter\Drive\Enums\Events\DriveEventType;
use Vaulter\Drive\Facades\Vaulter;
use Vaulter\Drive\Models\Activity\Activity;
use Vaulter\Drive\Repositories\Activity\ActivityReadRepository;
use Vaulter\Events\EventCatalog;
use Vaulter\Exceptions\VaulterException;
use Vaulter\Filament\Resources\ActivityResource;
use Vaulter\Filament\Resources\ActivityResource\Pages\ListActivities;
use Vaulter\Filament\Support\PanelActivity;
use Vaulter\Filament\Support\PanelRecord;
use Vaulter\Filament\Tests\Fixtures\DriveBuilder;

uses(RefreshDatabase::class);

it('declares the panel record class, not the drive activity model', function (): void {
    expect(ActivityResource::getModel())->toBe(PanelRecord::class)
        ->and(ActivityResource::getModelLabel())->toBe('activity')
        ->and(ActivityResource::getPluralModelLabel())->toBe('activities');
});

it('is strictly read-only (no create / edit / delete)', function (): void {
    $activity = new PanelRecord;

    expect(ActivityResource::canCreate())->toBeFalse()
        ->and(ActivityResource::canEdit($activity))->toBeFalse()
        ->and(ActivityResource::canDelete($activity))->toBeFalse();
});

it('surfaces the append-only feed recorded by the core Drive Actions', function (): void {
    $user = DriveBuilder::user();
    $this->actingAs($user);

    $storage = DriveBuilder::storage();
    $folder = DriveBuilder::folder($storage, 'Logged');

    // Creating the folder recorded a folder.created activity row.
    $feed = app(ActivityReadRepository::class)->forStorage($storage)->get();

    expect($feed)->not->toBeEmpty()
        ->and($feed->contains(fn (Activity $a): bool => $a->verb === DriveEventType::FolderCreated))->toBeTrue();
});

it('lists every verb the audit filter offers', function (): void {
    $verbs = app(EventCatalog::class)->all();
    expect($verbs)->not->toBeEmpty()
        ->and($verbs)->toContain(DriveEventType::FolderCreated);

    foreach ($verbs as $verb) {
        expect($verb->label())->toBeString()->not->toBe('');
    }
});

it('reads the panel activity through current root and target visibility', function (): void {
    $actor = DriveBuilder::user();
    $this->actingAs($actor);
    $drive = DriveBuilder::storage();
    $root = $drive->rootNode()->firstOrFail();
    DriveBuilder::grant($root, $actor, RoleRegistry::READER, scope: GrantScope::Item);
    $node = DriveBuilder::folder($drive, 'hidden');
    // Each visit to the feed after an ACL change is a new request.
    $targets = static function (): array {
        app()->instance('request', Request::create('/activity'));

        return array_column(PanelActivity::rows(), 'target_id');
    };

    expect($targets())->not->toContain((string) $node->id);
    $grant = DriveBuilder::grant($node, $actor, RoleRegistry::READER);
    expect($targets())->toContain((string) $node->id);
    $grant->delete();
    expect($targets())->not->toContain((string) $node->id);
});

it('lists no activity when no admin is acting', function (): void {
    DriveBuilder::folder(DriveBuilder::storage(), 'Quiet');

    expect(PanelActivity::rows())->toBe([]);
});

it('carries the verb, its label and the projected fields on each row', function (): void {
    $actor = DriveBuilder::user();
    $this->actingAs($actor);
    $drive = DriveBuilder::storage();
    DriveBuilder::grant($drive->rootNode()->firstOrFail(), $actor);
    DriveBuilder::folder($drive, 'Loud');

    $row = collect(PanelActivity::rows())->first(static fn (array $row): bool => $row['verb'] === DriveEventType::FolderCreated->value);

    expect($row)->toBeArray()
        ->and($row['verb_label'])->toBe(DriveEventType::FolderCreated->label())
        ->and($row['drive_id'])->toBe((string) $drive->getKey())
        ->and($row['created_at'])->toBeInstanceOf(DateTimeInterface::class);
});

it('renders the activity table, filters by verb and opens the details modal', function (): void {
    app(DataStore::class)->register();
    $actor = DriveBuilder::user();
    $this->actingAs($actor);
    $drive = DriveBuilder::storage();
    DriveBuilder::grant($drive->rootNode()->firstOrFail(), $actor);
    DriveBuilder::folder($drive, 'Loud');
    $rows = PanelActivity::rows();
    $created = collect($rows)->first(static fn (array $row): bool => $row['verb'] === DriveEventType::FolderCreated->value);

    Livewire::test(ListActivities::class)
        ->assertCanSeeTableRecords([$created['id']])
        ->filterTable('verb', DriveEventType::FolderCreated->value)
        ->assertCanSeeTableRecords([$created['id']])
        ->filterTable('verb', 'no.such.verb')
        ->assertCanNotSeeTableRecords([$created['id']]);

    Livewire::test(ListActivities::class)
        ->mountTableAction('view', $created['id'])
        ->assertTableActionDataSet(['verb' => DriveEventType::FolderCreated->label(), 'drive_id' => (string) $drive->getKey()]);
});

it('hides drive B activity metadata from admin A', function (): void {
    $adminA = DriveBuilder::user(1);
    $adminB = DriveBuilder::user(2);

    $driveA = DriveBuilder::storage();
    $driveB = DriveBuilder::storage();
    DriveBuilder::grant($driveA->rootNode()->firstOrFail(), $adminA);
    DriveBuilder::grant($driveB->rootNode()->firstOrFail(), $adminB);

    DriveBuilder::folder($driveA, 'Space A Folder');
    DriveBuilder::folder($driveB, 'Space B Secret');

    $this->actingAs($adminA);
    $driveIdsForA = array_values(array_unique(array_column(PanelActivity::rows(), 'drive_id')));

    expect($driveIdsForA)->toContain((string) $driveA->getKey())
        ->and($driveIdsForA)->not->toContain((string) $driveB->getKey());
});

it('requires a visible drive when several are available, and warns about a stale selection', function (): void {
    app(DataStore::class)->register();
    $actor = DriveBuilder::user();
    $this->actingAs($actor);
    $first = DriveBuilder::storage();
    $second = DriveBuilder::storage();
    DriveBuilder::grant($first->rootNode()->firstOrFail(), $actor);
    $grant = DriveBuilder::grant($second->rootNode()->firstOrFail(), $actor);
    DriveBuilder::folder($first, 'First');
    DriveBuilder::folder($second, 'Second');

    $table = Livewire::test(ListActivities::class)
        ->assertSee('Select a drive to view records.');
    expect($table->instance()->getTableRecords())->toHaveCount(0);

    $table->filterTable('drive_id', (string) $second->id)
        ->assertDontSee('Select a drive to view records.');
    expect(collect($table->instance()->getTableRecords()->items())->pluck('drive_id')->unique()->values()->all())->toBe([(string) $second->id]);

    $grant->delete();
    $table->call('$refresh')->assertSee('Unable to load this drive.');
    expect($table->instance()->getTableRecords())->toHaveCount(0);
});

it('memoizes the selected feed for one request and one actor only', function (): void {
    $actor = DriveBuilder::user();
    $this->actingAs($actor);
    $drive = DriveBuilder::storage();
    DriveBuilder::grant($drive->rootNode()->firstOrFail(), $actor);
    DriveBuilder::folder($drive, 'Once');
    $handle = Vaulter::drive($drive)->actingAs($actor);
    $count = 0;
    $table = (new Activity)->getTable();
    app(VaulterDatabase::class)->connection()->listen(function ($event) use (&$count, $table): void {
        if (str_contains($event->sql, $table)) {
            $count++;
        }
    });
    $rows = PanelActivity::rows();
    $once = $count;
    expect($rows)->not->toBeEmpty()->and($once)->toBeGreaterThan(0);
    expect(PanelActivity::rows())->toBe($rows)->and(PanelActivity::rows($handle))->toBe($rows)->and($count)->toBe($once);
    expect(fn (): array => PanelActivity::rows($handle->actingAs(DriveBuilder::user(99))))->toThrow(VaulterException::class);

    app()->instance('request', Request::create('/another-request'));
    expect(PanelActivity::rows($handle))->toEqual($rows)->and($count)->toBeGreaterThan($once);
});
