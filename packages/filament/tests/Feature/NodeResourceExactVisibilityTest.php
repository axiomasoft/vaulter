<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Livewire\Mechanisms\DataStore;
use Vaulter\Filament\Resources\NodeResource\Pages\ListNodes;
use Vaulter\Filament\Tests\Fixtures\DriveBuilder;

uses(RefreshDatabase::class);

it('hides a denied node from the actual table and shows an allowed node', function (): void {
    app(DataStore::class)->register();
    $actor = DriveBuilder::user();
    $this->actingAs($actor);
    $storage = DriveBuilder::storage();
    $hidden = DriveBuilder::folder($storage, 'Denied');
    $visible = DriveBuilder::folder($storage, 'Visible');
    // Both are candidates through the root's subtree grant; the boundary on the
    // hidden folder cuts it off in the exact check.
    DriveBuilder::grant($storage->rootNode()->firstOrFail(), $actor);
    $hidden->forceFill(['inherit_grants' => false])->save();
    Livewire::test(ListNodes::class)->assertCanNotSeeTableRecords([(string) $hidden->getKey()])->assertCanSeeTableRecords([(string) $visible->getKey()]);
});

it('keeps paginating when the page size arrives as a string from the select', function (): void {
    app(DataStore::class)->register();
    $actor = DriveBuilder::user();
    $this->actingAs($actor);
    $storage = DriveBuilder::storage();
    DriveBuilder::grant($storage->rootNode()->firstOrFail(), $actor);
    foreach (range(1, 7) as $i) {
        DriveBuilder::folder($storage, 'Folder '.$i);
    }

    $table = Livewire::test(ListNodes::class)->set('tableRecordsPerPage', '5');

    expect($table->instance()->getTableRecords())->toHaveCount(5);
});

it('hides drive B nodes from admin A', function (): void {
    app(DataStore::class)->register();
    $adminA = DriveBuilder::user(1);
    $adminB = DriveBuilder::user(2);
    $driveA = DriveBuilder::storage();
    $driveB = DriveBuilder::storage();
    $nodeA = DriveBuilder::folder($driveA, 'Visible A');
    $nodeB = DriveBuilder::folder($driveB, 'Private B');

    DriveBuilder::grant($driveA->rootNode()->firstOrFail(), $adminA);
    DriveBuilder::grant($driveB->rootNode()->firstOrFail(), $adminB);

    $this->actingAs($adminA);
    Livewire::test(ListNodes::class)
        ->assertCanSeeTableRecords([(string) $nodeA->getKey()])
        ->assertCanNotSeeTableRecords([(string) $nodeB->getKey()]);
});
