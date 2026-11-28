<?php

declare(strict_types=1);

use AzGuard\AzGuard;
use AzGuard\Kernel\Identity\AssignmentScopeRef;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;
use Livewire\Mechanisms\DataStore;
use Vaulter\AzGuard\Tests\RealAzGuard\Stubs\AzGuardUser;
use Vaulter\AzGuard\Tests\RealAzGuard\Stubs\WorkspaceModel;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Access\ValueObjects\AccessScope;
use Vaulter\Drive\Access\ValueObjects\Subject;
use Vaulter\Drive\Contracts\Access\PermissionDriver;
use Vaulter\Drive\Data\Access\GrantInput;
use Vaulter\Drive\Enums\Access\GrantScope;
use Vaulter\Drive\Exceptions\Access\PermissionDeniedException;
use Vaulter\Drive\Exceptions\Nodes\NodeNotFoundException;
use Vaulter\Drive\Facades\Vaulter;
use Vaulter\Drive\Models\Access\NodeGrant;
use Vaulter\Drive\Models\Node;
use Vaulter\Filament\Resources\NodeGrantResource;
use Vaulter\Filament\Resources\NodeGrantResource\Pages\ListNodeGrants;
use Vaulter\Filament\Resources\NodeResource\Pages\ListNodes;
use Vaulter\Filament\Support\PanelDrives;
use Vaulter\Filament\Support\PanelGrants;
use Vaulter\Filament\Support\PanelNodes;
use Vaulter\ValueObjects\Access\OwnerRef;

it('scopes Filament listings to the AzGuard-granted workspace and blocks stale actions after revocation', function (): void {
    app(DataStore::class)->register();

    $workspaceA = WorkspaceModel::query()->create(['id' => 1, 'name' => 'Workspace A']);
    $workspaceB = WorkspaceModel::query()->create(['id' => 2, 'name' => 'Workspace B']);

    $driveA = Vaulter::drive($workspaceA)->model();
    $driveB = Vaulter::drive($workspaceB)->model();

    $folderA = Node::query()->findOrFail(
        Vaulter::drive($driveA)->asSystem('fixture')->folders()->create(name: 'Alpha Folder')->id,
    );
    $folderB = Node::query()->findOrFail(
        Vaulter::drive($driveB)->asSystem('fixture')->folders()->create(name: 'Beta Folder')->id,
    );

    $otherUser = AzGuardUser::query()->create(['id' => 2, 'name' => 'Bob']);
    $thirdUser = AzGuardUser::query()->create(['id' => 3, 'name' => 'Carol']);

    $grantAId = Vaulter::drive($driveA)->asSystem('fixture')->access()->grant(
        node: $folderA->getKey(),
        grant: new GrantInput(
            subject: Subject::ofModel($otherUser),
            role: RoleRegistry::WRITER,
            scope: GrantScope::Subtree,
        ),
    )->id;
    $grantBId = Vaulter::drive($driveB)->asSystem('fixture')->access()->grant(
        node: $folderB->getKey(),
        grant: new GrantInput(
            subject: Subject::ofModel($thirdUser),
            role: RoleRegistry::READER,
            scope: GrantScope::Subtree,
        ),
    )->id;

    $actor = AzGuardUser::query()->create(['id' => 1, 'name' => 'Ada']);
    $permissions = [
        'documents.view',
        'documents.download',
        'documents.comment',
        'documents.update',
        'documents.create',
        'documents.delete',
        'documents.manage',
    ];
    $this->actingAsWithPermissions($actor, $permissions, on: AssignmentScopeRef::of('project', 1));

    $driver = app(PermissionDriver::class);
    expect($driver->resolve(Subject::ofModel($actor), $actor, new AccessScope('default', new OwnerRef('project', 1), (string) $driveA->getKey()))?->role->key)
        ->toBe(RoleRegistry::OWNER)
        ->and($driver->resolve(Subject::ofModel($actor), $actor, new AccessScope('default', new OwnerRef('project', 2), (string) $driveB->getKey())))
        ->toBeNull();

    // Workspace A is visible in Filament listings; Workspace B is completely hidden.
    expect(PanelDrives::ids())->toBe([(string) $driveA->getKey()])
        ->and(array_column(PanelNodes::rows(), 'id'))->toContain((string) $folderA->getKey())
        ->not->toContain((string) $folderB->getKey())
        ->and(array_column(PanelGrants::rows(), 'id'))->toBe([$grantAId]);

    $openNodesTable = Livewire::test(ListNodes::class)
        ->assertCanSeeTableRecords([(string) $folderA->getKey()])
        ->assertCanNotSeeTableRecords([(string) $folderB->getKey()]);

    $openGrantsTable = Livewire::test(ListNodeGrants::class)
        ->assertCanSeeTableRecords([$grantAId])
        ->assertCanNotSeeTableRecords([$grantBId]);

    // Mount Filament actions while permissions are active (before revocation), simulating already-open modals/forms.
    $mountedNodeRenamePartialRevoke = Livewire::test(ListNodes::class)
        ->mountTableAction('rename', (string) $folderA->getKey())
        ->assertActionMounted(TestAction::make('rename')->table((string) $folderA->getKey()))
        ->setTableActionData(['name' => 'Mutated via open modal']);

    $mountedNodeRenameFullRevoke = Livewire::test(ListNodes::class)
        ->mountTableAction('rename', (string) $folderA->getKey())
        ->assertActionMounted(TestAction::make('rename')->table((string) $folderA->getKey()))
        ->setTableActionData(['name' => 'Mutated after full revoke']);

    $mountedGrantRevoke = Livewire::test(ListNodeGrants::class)
        ->mountTableAction('revoke', $grantAId)
        ->assertActionMounted(TestAction::make('revoke')->table($grantAId));

    $mountedGrantCreate = Livewire::test(ListNodeGrants::class)
        ->mountAction('create')
        ->assertActionMounted('create')
        ->setActionData([
            'node_id' => (string) $folderA->getKey(),
            'subject_type' => 'user',
            'subject_id' => (string) $thirdUser->getKey(),
            'role' => RoleRegistry::READER,
            'scope' => GrantScope::Subtree->value,
        ]);

    // While granted in Workspace A, the actor can write in Workspace A but never in Workspace B.
    Vaulter::drive($driveA)->actingAs($actor)->nodes()->rename(node: $folderA->getKey(), name: 'Alpha Renamed');
    expect($folderA->fresh()->name)->toBe('Alpha Renamed');
    expect(fn () => Vaulter::drive($driveB)->actingAs($actor)->nodes()->rename(node: $folderB->getKey(), name: 'Mutated B'))
        ->toThrow(NodeNotFoundException::class);

    // Step 1: Revoke write/manage AzGuard permissions while keeping view; both fresh and pre-mounted actions fail without mutating.
    $azguard = app(AzGuard::class);
    $azguard->actingAs('testing', static function () use ($azguard, $actor): void {
        foreach (['documents.manage', 'documents.update', 'documents.delete', 'documents.create'] as $permission) {
            $azguard->panel('app')->for($actor)->revokePermission($permission, on: AssignmentScopeRef::of('project', 1));
        }
    });

    $mountedGrantRevoke
        ->callMountedTableAction()
        ->assertNotNotified('Grant revoked');
    expect(NodeGrant::query()->find($grantAId))->not->toBeNull();

    $mountedGrantCreate
        ->callMountedAction()
        ->assertHasActionErrors(['node_id'])
        ->assertNotNotified('Grant saved');
    expect(NodeGrant::query()->where('node_id', $folderA->getKey())->where('subject_id', $thirdUser->getKey())->exists())->toBeFalse();

    $mountedNodeRenamePartialRevoke
        ->callMountedTableAction()
        ->assertNotNotified('Node renamed');
    expect($folderA->fresh()->name)->toBe('Alpha Renamed');

    $openGrantsTable->callTableAction('revoke', $grantAId);
    expect($openGrantsTable->instance()->mountedActions)->toBe([])
        ->and(NodeGrant::query()->find($grantAId))->not->toBeNull();

    expect(fn () => NodeGrantResource::revokeRecord([
        'id' => $grantAId,
        'node_id' => (string) $folderA->getKey(),
        'drive_id' => (string) $driveA->getKey(),
    ]))->toThrow(PermissionDeniedException::class);
    expect(NodeGrant::query()->find($grantAId))->not->toBeNull();

    expect(fn () => Vaulter::drive($driveA)->actingAs($actor)->nodes()->rename(node: $folderA->getKey(), name: 'Mutated A'))
        ->toThrow(PermissionDeniedException::class);
    expect($folderA->fresh()->name)->toBe('Alpha Renamed');

    // Step 2: Revoke remaining view/download/comment AzGuard permissions in Workspace A; both workspaces become invisible and pre-mounted/stale actions fail-closed.
    $azguard->actingAs('testing', static function () use ($azguard, $actor): void {
        foreach (['documents.view', 'documents.download', 'documents.comment'] as $permission) {
            $azguard->panel('app')->for($actor)->revokePermission($permission, on: AssignmentScopeRef::of('project', 1));
        }
    });

    $mountedNodeRenameFullRevoke
        ->callMountedTableAction()
        ->assertNotNotified('Node renamed');
    expect($folderA->fresh()->name)->toBe('Alpha Renamed');

    $openNodesTable->callTableAction('rename', (string) $folderA->getKey(), data: ['name' => 'Mutated via stale UI']);
    expect($openNodesTable->instance()->mountedActions)->toBe([])
        ->and($folderA->fresh()->name)->toBe('Alpha Renamed');

    expect(fn () => NodeGrantResource::revokeRecord([
        'id' => $grantAId,
        'node_id' => (string) $folderA->getKey(),
        'drive_id' => (string) $driveA->getKey(),
    ]))->toThrow(NodeNotFoundException::class);

    expect(fn () => Vaulter::drive($driveA)->actingAs($actor)->nodes()->rename(node: $folderA->getKey(), name: 'Mutated A'))
        ->toThrow(NodeNotFoundException::class);
    expect(fn () => Vaulter::drive($driveB)->actingAs($actor)->nodes()->rename(node: $folderB->getKey(), name: 'Mutated B'))
        ->toThrow(NodeNotFoundException::class);

    expect($folderA->fresh()->name)->toBe('Alpha Renamed')
        ->and($folderB->fresh()->name)->toBe('Beta Folder')
        ->and(NodeGrant::query()->find($grantAId))->not->toBeNull();

    // Fresh Filament listing queries after revocation return no rows from either workspace.
    expect(PanelDrives::ids())->toBe([])
        ->and(PanelNodes::rows())->toBe([])
        ->and(PanelGrants::rows())->toBe([]);

    Livewire::test(ListNodes::class)
        ->assertCanNotSeeTableRecords([(string) $folderA->getKey(), (string) $folderB->getKey()]);
    Livewire::test(ListNodeGrants::class)
        ->assertCanNotSeeTableRecords([$grantAId, $grantBId]);
});
