<?php

declare(strict_types=1);

use Vaulter\Documents\Facades\Documents;
use Vaulter\Documents\Tests\Document\DocumentTestHelpers;
use Vaulter\Drive\Data\CopyOptions;
use Vaulter\Drive\Enums\NodeKind;
use Vaulter\Drive\Enums\OnNameConflict;
use Vaulter\Drive\Facades\Vaulter;
use Vaulter\Drive\Testing\Drive\DriveTestHelpers;

it('provisions nested workspace folders and branches a historical document revision cleanly', function (): void {
    $host = DriveTestHelpers::host();
    $user = DriveTestHelpers::actor(Vaulter::drive($host)->asSystem('workspace recipe'), 1);
    $drive = Vaulter::drive($host)->actingAs($user);
    $docs = Documents::in($drive);

    $contractsDir = $drive->folders()->ensurePath(['Clients', '2026', 'Contracts']);
    $branchesDir = $drive->folders()->ensurePath('/Clients/2026/Branches');

    expect($drive->folders()->ensurePath('Clients/2026/Contracts')->id)->toBe($contractsDir->id)
        ->and($contractsDir->kind)->toBe(NodeKind::Folder);

    $msa = $docs->create('MSA', content: DocumentTestHelpers::content('Signed v1 terms')->toArray(), parent: $contractsDir->id);
    $v1 = $docs->snapshot($msa->id, 'Executed v1', keepForever: true);

    $docs->update($msa->id, DocumentTestHelpers::content('Draft v2 edits')->toArray());

    $amendment = $docs->copyFromRevision(
        document: $msa->id,
        revision: $v1->id,
        destination: $branchesDir->id,
        options: new CopyOptions(name: 'MSA Amendment', onConflict: OnNameConflict::Rename),
    );

    expect($amendment->parentId)->toBe($branchesDir->id)
        ->and($amendment->name)->toBe('MSA Amendment')
        ->and(data_get($docs->content($amendment->id)->content->toArray(), 'content.0.content.0.text'))->toBe('Signed v1 terms')
        ->and(data_get($docs->content($msa->id)->content->toArray(), 'content.0.content.0.text'))->toBe('Draft v2 edits');
});
