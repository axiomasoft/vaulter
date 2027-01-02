<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Livewire\Mechanisms\DataStore;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Data\Sharing\ShareLinkInput;
use Vaulter\Drive\Facades\Vaulter;
use Vaulter\Drive\Models\Node;
use Vaulter\Filament\Resources\NodeResource\Pages\ListNodes;
use Vaulter\Filament\Support\PanelGrants;
use Vaulter\Filament\Support\PanelShares;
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

it('warns on a capped listing and searches past the cap without walking folders', function (): void {
    app(DataStore::class)->register();
    config()->set('vaulter-drive.features.share_links', true);
    $actor = DriveBuilder::user();
    $this->actingAs($actor);
    $drive = DriveBuilder::storage();
    DriveBuilder::grant($drive->rootNode()->firstOrFail(), $actor);
    $db = app(VaulterDatabase::class);
    $db->write(function () use ($drive): void {
        foreach (array_chunk(range(1, 2000), 100) as $chunk) {
            Node::query()->insert(array_map(static fn (int $i): array => [
                'drive_id' => $drive->id,
                'parent_id' => $drive->root_node_id,
                'name' => 'folder-'.$i,
                'name_key' => 'folder-'.$i,
                'kind' => 'folder',
                'created_at' => now(),
                'updated_at' => now(),
            ], $chunk));
        }
    });
    $last = DriveBuilder::folder($drive, 'Zulu');
    $grant = DriveBuilder::grant($last, DriveBuilder::user(2), RoleRegistry::READER);
    $link = Vaulter::drive($drive)->actingAs($actor)->shares()->create($last->id, new ShareLinkInput);

    $db->connection()->enableQueryLog();
    expect(array_column(PanelGrants::rows(), 'id'))->toContain((string) $grant->id)
        ->and(array_column(PanelShares::rows(), 'id'))->toBe([$link->link->id]);
    $queries = $db->connection()->getQueryLog();
    $db->connection()->disableQueryLog();
    expect(count($queries))->toBeLessThan(150);

    Livewire::test(ListNodes::class)
        ->assertSee('Results are limited')
        ->searchTable('zulu')
        ->assertDontSee('Results are limited')
        ->assertCanSeeTableRecords([(string) $last->id]);
});
