<?php

declare(strict_types=1);

use App\Office\OfficeVisibleCards;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Vaulter\Contracts\Tenancy\TenantResolver;
use Vaulter\Drive\Access\AccessInvalidation;
use Vaulter\Drive\Access\Drivers\DatabasePermissionDriver;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Access\ValueObjects\Subject;
use Vaulter\Drive\Data\Access\GrantInput;
use Vaulter\Drive\Data\DriveRef;
use Vaulter\Drive\Enums\Access\GrantScope;
use Vaulter\Drive\Testing\Http\V1;
use Vaulter\Integration\Tests\TestCase;
use Vaulter\Testing\Tenancy\MutableTenantResolver;

uses(TestCase::class, DatabaseMigrations::class);

beforeEach(function (): void {
    config()->set([
        'vaulter.tenancy.enabled' => true,
        'vaulter.tenancy.resolver' => MutableTenantResolver::class,
        'vaulter-drive.features.changes' => true,
    ]);
    $this->tenants = new MutableTenantResolver;
    app()->instance(TenantResolver::class, $this->tenants);
    $this->reader = V1::user(2);
    $this->subject = Subject::ofModel($this->reader);
    $this->actingAs($this->reader);
});

afterEach(fn () => MutableTenantResolver::clearFixtureStamps());

it('withdraws access between pages without affecting an identically named project', function (bool $viaTeam): void {
    $driver = new class extends DatabasePermissionDriver
    {
        /** @var list<string> */
        public array $members = ['2', '3'];

        public function subjectsFor(Authorizable $actor): array
        {
            $subjects = parent::subjectsFor($actor);
            if (isset($subjects[0]) && in_array((string) $subjects[0]->id, $this->members, true)) {
                $subjects[] = new Subject(type: 'team', id: 9);
            }

            return $subjects;
        }
    };
    if ($viaTeam) {
        app()->instance(DatabasePermissionDriver::class, $driver);
    }
    $makeProject = function (string $tenant) use ($viaTeam): array {
        $this->tenants->tenant = $tenant;
        $drive = V1::drive();
        $project = V1::folder($drive, 'Quarter');
        $drive->access()->grant($project, new GrantInput($this->subject, RoleRegistry::READER, GrantScope::Item));
        $files = $grants = [];
        foreach (['01-open', '02-forecast', '03-open'] as $name) {
            $file = V1::file($drive, $name.'.txt', 'Internal notes for '.$name, parent: $project->id);
            $files[] = $file->id;
            $subject = $viaTeam && $tenant === 'A' && $name === '02-forecast'
                ? new Subject(type: 'team', id: 9)
                : $this->subject;
            $grants[] = $drive->access()->grant($file, new GrantInput($subject, RoleRegistry::READER));
        }

        return [$drive, $project, $files, $grants];
    };
    [$other, $otherProject, $otherFiles] = $makeProject('B');
    [$drive, $project, $files, $grants] = $makeProject('A');
    $base = V1::url('drives/'.$drive->snapshot()->id);
    $url = $base.'/nodes?parent='.$project->id.'&per_page=1';
    $this->getJson(V1::url('nodes/'.$files[1]))->assertOk()->assertJsonPath('data.name', '02-forecast.txt');
    $this->getJson($base.'/search?q=forecast')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $files[1]);
    $this->getJson(V1::url('shared'))->assertOk()->assertJsonFragment(['id' => $files[1]]);
    $first = $this->getJson($url)->assertOk()->assertJsonPath('data.0.id', $files[0]);
    $cursor = $first->json('meta.next_cursor');
    expect($cursor)->toBeString();

    if ($viaTeam) {
        $feed = $this->getJson($base.'/changes/start')->assertOk()->json('data.cursor');
        $driver->members = ['3'];
        app(AccessInvalidation::class)->changed(DriveRef::of($drive), 'host-role');
        $this->getJson($base.'/changes?cursor='.urlencode($feed))->assertGone()->assertDontSee('forecast');
    } else {
        $drive->access()->revoke($files[1], $grants[1]->id);
    }
    $this->getJson($url.'&cursor='.urlencode($cursor))->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $files[2])->assertJsonMissingPath('meta.total')->assertDontSee('forecast');
    $this->getJson($base.'/search?q=forecast')->assertOk()->assertJsonPath('data', [])->assertJsonMissingPath('meta.total');
    $this->getJson(V1::url('shared'))->assertOk()->assertJsonMissingPath('meta.total')->assertDontSee('forecast')
        ->assertJsonFragment(['id' => $files[0]])->assertJsonFragment(['id' => $files[2]]);
    foreach (['nodes/'.$files[1], 'files/'.$files[1].'/download', 'nodes/'.$otherFiles[1]] as $path) {
        $this->getJson(V1::url($path))->assertNotFound()->assertDontSee('forecast');
    }

    if ($viaTeam) {
        $this->actingAs(V1::user(3));
        $this->getJson(V1::url('nodes/'.$files[1]))->assertOk()->assertJsonPath('data.name', '02-forecast.txt');
        $this->actingAs($this->reader);
    }
    $this->tenants->tenant = 'B';
    $this->getJson(V1::url('drives/'.$other->snapshot()->id.'/nodes?parent='.$otherProject->id))
        ->assertOk()->assertJsonCount(3, 'data')->assertJsonPath('data.1.id', $otherFiles[1]);
    $this->getJson(V1::url('nodes/'.$otherFiles[1]))->assertOk()->assertJsonPath('data.name', '02-forecast.txt');
})->with(['individual grant' => false, 'host team membership' => true]);

it('censors host cards, links and counts when any linked material becomes unavailable', function (): void {
    require_once dirname(__DIR__, 3).'/docs/guides/examples/OfficeVisibleCards.php';
    $drive = V1::drive();
    $note = V1::folder($drive, 'Report');
    $source = V1::file($drive, 'Estimate.txt');
    $drive->access()->grant($note, new GrantInput($this->subject, RoleRegistry::READER));
    $access = $drive->access()->grant($source, new GrantInput($this->subject, RoleRegistry::READER));

    $cards = [
        'note' => [$note->id],
        'task' => [$note->id, $source->id],
        'source' => [$source->id],
        'attachment' => [$source->id],
        'unresolved' => [],
        'missing' => ['90000000'],
    ];
    $rendered = [];
    $render = function (string $id) use (&$rendered): string {
        $rendered[] = $id;

        return '/cards/'.$id;
    };
    $before = OfficeVisibleCards::page($drive, $this->reader, $cards, $render);
    expect($before['count'])->toBe(4)->and($rendered)->toBe(['note', 'task', 'source', 'attachment']);
    $drive->access()->revoke($source, $access->id);
    $rendered = [];
    expect(OfficeVisibleCards::page($drive, $this->reader, $cards, $render))->toBe(['items' => ['/cards/note'], 'count' => 1])
        ->and($rendered)->toBe(['note']);
});

it('rebuilds the reader tree with a shared descendant after a move and an expired feed cursor', function (bool $rootGrant): void {
    config()->set('vaulter-drive.changes.cursor_max_age_seconds', 60);
    $this->freezeTime();
    $drive = V1::drive();
    $published = V1::folder($drive, 'Published');
    $private = V1::folder($drive, 'Archive');
    $moved = V1::folder($drive, 'Budget', $published->id);
    $retained = V1::folder($drive, 'Shared appendix', $moved->id);
    $revoked = V1::file($drive, 'Before.txt', parent: $moved->id);
    $visible = V1::file($drive, 'After.txt', parent: $retained->id);
    if ($rootGrant) {
        $drive->access()->grant($drive->root(), new GrantInput($this->subject, RoleRegistry::READER, GrantScope::Item));
    }
    foreach ([$published, $retained] as $entry) {
        $drive->access()->grant($entry, new GrantInput($this->subject, RoleRegistry::READER));
    }

    $base = V1::url('drives/'.$drive->snapshot()->id);
    $changes = $base.'/changes';
    $start = fn () => $this->getJson($changes.'/start')->assertOk()->json('data.cursor');
    $feed = fn (string $cursor) => $this->getJson($changes.'?cursor='.urlencode($cursor));
    $old = $start();
    $this->getJson(V1::url('nodes/'.$revoked->id))->assertOk();
    $drive->nodes()->move($moved, $private);
    $this->travel(61)->seconds();
    $feed($old)->assertGone()->assertJsonPath('code', 'cursor_expired');
    $this->getJson(V1::url('nodes/'.$revoked->id))->assertNotFound();

    // Capture the new cursor before listing. Direct grants below an invisible
    // parent must also be found via "shared with me".
    $fresh = $start();
    $rootPage = $this->getJson($base.'/nodes');
    if ($rootGrant) {
        $rootPage->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $published->id);
    } else {
        $rootPage->assertNotFound()->assertJsonPath('code', 'drive_not_found');
    }
    $shared = $this->getJson(V1::url('shared'))->assertOk()->json('data');
    $children = $this->getJson($base.'/nodes?parent='.$retained->id)->assertOk()->json('data');
    $this->getJson($base.'/nodes?parent='.$published->id)->assertOk()->assertJsonPath('data', []);
    expect(array_column($shared, 'id'))->toContain($retained->id, $published->id)
        ->and(array_column($children, 'id'))->toBe([$visible->id]);

    $drive->nodes()->rename($visible, 'Final.txt');
    $delta = $feed($fresh)->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.operation', 'upsert')
        ->assertJsonPath('data.0.node.id', $visible->id)
        ->assertJsonPath('data.0.node.name', 'Final.txt');
    $feed($delta->json('meta.next_cursor'))->assertOk()->assertJsonPath('data', []);
})->with(['root and shared' => [true], 'shared roots only' => [false]]);
