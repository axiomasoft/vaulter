<?php

declare(strict_types=1);

use App\Office\OfficePublicationModule;
use App\Office\OfficePublications;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Documents\Facades\Documents;
use Vaulter\Documents\Tests\Fixtures\GrantedDocuments;
use Vaulter\Documents\Tests\Operations\OperationsTestCase;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Access\ValueObjects\Subject;
use Vaulter\Drive\Data\Access\GrantInput;
use Vaulter\Drive\Exceptions\Nodes\NodeNotFoundException;
use Vaulter\Drive\Testing\Http\V1;
use Vaulter\Modules\OffersModules;

final class OfficePublicationProvider extends ServiceProvider
{
    use OffersModules;

    public function register(): void
    {
        require_once dirname(__DIR__, 3).'/docs/guides/examples/OfficePublicationModule.php';
        require_once dirname(__DIR__, 3).'/docs/guides/examples/OfficeFileDelivery.php';
        require_once dirname(__DIR__, 3).'/docs/guides/examples/OfficePublications.php';
        $this->offerModule(OfficePublicationModule::class);
    }
}

abstract class OfficePublicationCase extends OperationsTestCase
{
    protected function getPackageProviders($app): array
    {
        return [...parent::getPackageProviders($app), OfficePublicationProvider::class];
    }
}

uses(OfficePublicationCase::class, DatabaseMigrations::class);

beforeEach(function (): void {
    (require dirname(__DIR__, 3).'/docs/guides/examples/OfficePublicationMigration.php')->up();
    $this->freezeTime();
    config()->set('vaulter-documents.revisions.limit', 4);
    $this->owner = V1::user();
    $this->reader = V1::user(2);
    $this->drive = V1::drive()->actingAs($this->owner);
    $this->docs = Documents::in($this->drive);
    $this->note = $this->docs->create('Working', content: GrantedDocuments::tiptap('Published A'));
    $this->revision = $this->docs->content($this->note)->headRevisionId;
    $this->vault = V1::folder($this->drive, 'Publisher only');
    $this->editions = app(OfficePublications::class);
    $this->expires = now()->addHour()->getTimestamp();
    $this->audience = true;
    Gate::define('publish-edition', fn ($user) => $user->is($this->owner));
    Gate::define('withdraw-edition', fn ($user) => $user->is($this->owner));
    Gate::define('read-edition', fn ($user) => $this->audience && $user->is($this->reader));
    $this->publish = fn (?array $file = null) => $this->editions->publish(
        $this->drive, $this->note->id, $this->revision, $this->vault->id, $this->expires, $file,
    );
    Route::get('/editions/{id}/{view?}', function (string $id, string $view = 'read') {
        $edition = $this->editions->read($this->drive, request()->user(), $id);
        abort_if($edition === null, 404);

        return response()->json(match ($view) {
            'read' => $edition,
            'preview' => ['content' => $edition['content']],
            'history' => [['id' => $edition['id'], 'content' => $edition['content']]],
            default => abort(404),
        })->header('Cache-Control', 'private, no-store');
    });
    $this->actingAs($this->reader);
});

it('publishes the assigned version even after another checkpoint and only streams authorized attachment bytes', function (): void {
    $file = V1::file($this->drive, 'Restricted title.txt', 'Approved appendix');
    $grant = $this->drive->access()->grant($file, new GrantInput(Subject::ofModel($this->reader), RoleRegistry::READER));
    $attachment = ['node' => $file->id, 'revision' => $file->file->revisionId];
    $this->docs->update($this->note, GrantedDocuments::tiptap('Working B'), 1);
    $this->docs->snapshot($this->note, 'Private B');
    $id = ($this->publish)($attachment);
    expect(($this->publish)($attachment))->toBe($id)
        ->and(fn () => ($this->publish)())->toThrow(LogicException::class)
        ->and($this->drive->nodes()->children($this->vault)->items)->toHaveCount(1)
        ->and(fn () => Documents::in($this->drive->actingAs($this->reader))->content($this->note))->toThrow(NodeNotFoundException::class);

    foreach (['', '/preview', '/history'] as $suffix) {
        $this->getJson('/editions/'.$id.$suffix)->assertOk()->assertSee('Published A')
            ->assertDontSee('Working B')->assertDontSee('Private B')->assertDontSee('Restricted title');
    }
    $stream = $this->editions->attachment($this->drive, $this->reader, $id);
    try {
        expect(stream_get_contents($stream->stream))->toBe('Approved appendix');
    } finally {
        fclose($stream->stream);
    }
    $this->drive->access()->revoke($file, $grant);
    $this->getJson('/editions/'.$id)->assertOk()->assertJsonPath('attachment', false);
    expect($this->editions->attachment($this->drive, $this->reader, $id))->toBeNull();
    $this->editions->withdraw($this->drive, $id);
    $this->editions->withdraw($this->drive, $id);
    foreach (['', '/preview', '/history'] as $suffix) {
        $this->getJson('/editions/'.$id.$suffix)->assertNotFound()->assertDontSee('Published A');
    }
    expect(fn () => ($this->publish)($attachment))->toThrow(LogicException::class)
        ->and(data_get($this->docs->content($this->note)->content->toArray(), 'content.0.content.0.text'))->toBe('Working B');
});

it('rechecks the audience and source after restore and cannot use a surviving copy after purge', function (): void {
    $id = ($this->publish)();
    $url = '/editions/'.$id;
    $this->getJson($url)->assertOk();
    expect($this->editions->read($this->drive->asSystem('Not the publisher'), $this->reader, $id))->toBeNull();
    $this->drive->nodes()->trash($this->note);
    $this->getJson($url)->assertNotFound();
    $this->audience = false;
    $this->drive->trash()->restore($this->note);
    $this->getJson($url)->assertNotFound();
    $this->audience = true;
    $this->getJson($url)->assertOk()->assertSee('Published A');
    $this->drive->nodes()->trash($this->note);
    $this->drive->trash()->purge($this->note);
    $this->getJson($url)->assertNotFound()->assertDontSee('Published A');
    expect($this->drive->nodes()->children($this->vault)->items)->toHaveCount(1);
});

it('preserves both assigned versions through pruning and lets only the publication reason expire', function (): void {
    config()->set('vaulter-documents.revisions.limit', 1);
    $id = ($this->publish)();
    $row = app(VaulterDatabase::class)->connection()->table('office_editions')->find($id);
    $other = $this->docs->snapshot($this->note, 'Legal hold', true);
    foreach ([$this->note->id, $row->copy] as $node) {
        for ($i = 1; $i <= 3; $i++) {
            $this->docs->snapshot($node, 'Later '.$i);
        }
    }
    $this->getJson('/editions/'.$id)->assertOk()->assertSee('Published A');
    $this->travel(1)->hours();
    $this->getJson('/editions/'.$id)->assertNotFound();
    $this->docs->snapshot($this->note, 'Prune');
    $remaining = array_column($this->docs->revisions($this->note)->items, 'id');
    expect($remaining)->toContain($other->id)->not->toContain($this->revision);
});

it('withholds both channels if edition access ends while preparing the attachment', function (string $channel): void {
    $file = V1::file($this->drive);
    $this->drive->access()->grant($file, new GrantInput(Subject::ofModel($this->reader), RoleRegistry::READER));
    $id = ($this->publish)(['node' => $file->id, 'revision' => $file->file->revisionId]);
    $calls = 0;
    Gate::define('read-edition', function ($user) use (&$calls): bool {
        return $user->is($this->reader) && ++$calls === 1;
    });
    expect($this->editions->{$channel}($this->drive, $this->reader, $id))->toBeNull()
        ->and($calls)->toBe(2);
})->with(['read', 'attachment']);

it('hides the entire approved edition when a required source is revoked', function (): void {
    $id = $this->editions->publish(
        $this->drive, $this->note->id, $this->revision, $this->vault->id, $this->expires,
        reportRelease: 'report-1',
    );
    $url = '/editions/'.$id;
    $this->getJson($url)->assertNotFound();
    $allowed = true;
    Gate::define('read-edition-report', function ($user, $drive, $source, $revision, $release) use (&$allowed): bool {
        return $allowed && $user->is($this->reader) && $drive === $this->drive->snapshot()->id
            && $source === $this->note->id && $revision === $this->revision && $release === 'report-1';
    });
    $this->getJson($url)->assertOk()->assertSee('Published A');
    expect(fn () => ($this->publish)())->toThrow(LogicException::class);
    $allowed = false;
    foreach (['', '/preview', '/history'] as $suffix) {
        $this->getJson($url.$suffix)->assertNotFound()->assertDontSee('Published A');
    }
});

it('stages only the issued report and reauthorizes the audience and workbook after opening it', function (string $change): void {
    $id = $this->editions->publish(
        $this->drive, $this->note->id, $this->revision, $this->vault->id, $this->expires,
        reportRelease: 'report-1',
    );
    $audience = $workbookAccess = $downloadAccess = true;
    Gate::define('read-edition', static function () use (&$audience): bool {
        return $audience;
    });
    Gate::define('read-edition-report', static function () use (&$workbookAccess): bool {
        return $workbookAccess;
    });
    Gate::define('download-edition-report', static function () use (&$downloadAccess): bool {
        return $downloadAccess;
    });
    $original = null;
    $open = function ($publisher, $node, $revision, $release) use ($change, &$original, &$workbookAccess, &$downloadAccess, &$audience) {
        expect([$publisher, $node, $revision, $release])->toBe([$this->drive, $this->note->id, $this->revision, 'report-1']);
        if ($change === 'unavailable') {
            throw new RuntimeException('Workbook unavailable.');
        }
        $audience = $change !== 'audience';
        $original = fopen('php://temp', 'w+b');
        fwrite($original, $change === 'digest' ? '44' : '41');
        rewind($original);
        $workbookAccess = $change !== 'source';
        $downloadAccess = $change !== 'download';

        return ['stream' => $original, 'size' => 2, 'sha256' => hash('sha256', '41')];
    };
    $stream = $this->editions->report($this->drive, $this->reader, $id, $open);
    expect(is_resource($original))->toBeFalse();
    if ($change === 'none') {
        try {
            expect(stream_get_contents($stream))->toBe('41');
        } finally {
            fclose($stream);
        }
    } else {
        expect($stream)->toBeNull();
    }
})->with(['none', 'digest', 'source', 'download', 'audience', 'unavailable']);

it('prevents a second edition after reviewer role change and retry with a different revision', function (): void {
    $id = ($this->publish)();
    expect(($this->publish)())->toBe($id);

    $this->docs->update($this->note, GrantedDocuments::tiptap('Revision C'), 1);
    $secondRevision = $this->docs->snapshot($this->note, 'Draft C')->id;

    // Simulate role revocation between review and release retry.
    Gate::define('publish-edition', fn ($user) => false);

    expect(fn () => $this->editions->publish(
        $this->drive, $this->note->id, $secondRevision, $this->vault->id, $this->expires,
    ))->toThrow(AuthorizationException::class);

    expect($this->drive->nodes()->children($this->vault)->items)->toHaveCount(1);
    $this->getJson('/editions/'.$id)->assertOk()->assertSee('Published A')->assertDontSee('Revision C');
});
