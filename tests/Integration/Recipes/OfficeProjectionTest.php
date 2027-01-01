<?php

declare(strict_types=1);

use App\Office\OfficeFileDelivery;
use App\Office\OfficeProjection;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Storage;
use Vaulter\Configuration\DatabaseOptions;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Drive\Data\Uploads\InitiateUploadInput;
use Vaulter\Drive\Enums\Uploads\UploadProtocol;
use Vaulter\Drive\Testing\Drive\DriveTestHelpers;
use Vaulter\Drive\Testing\Http\V1;
use Vaulter\Events\Outbox\ConsumeResult;
use Vaulter\Events\Outbox\DeliveryControl;
use Vaulter\Events\Outbox\OutboxEnvelope;
use Vaulter\Integration\Tests\TestCase;

uses(TestCase::class, DatabaseMigrations::class);

it('repairs a lost task from its owner on reverse and duplicate delivery without a second notice', function (): void {
    require_once dirname(__DIR__, 3).'/docs/guides/examples/OfficeProjection.php';
    (require dirname(__DIR__, 3).'/docs/guides/examples/OfficeProjectionMigration.php')->up();
    $database = app(VaulterDatabase::class);
    $db = $database->connection();
    $projection = new OfficeProjection($database);
    $key = OfficeProjection::key('acme', '2', '4');
    $db->table('office_assignments')->insert(['review_key' => $key, 'generation' => 1, 'reviewer' => 'A']);
    $deliver = static function (int $sequence, string $tenant = 'acme') use ($projection, $database): void {
        $event = new OutboxEnvelope(
            "event-$sequence", $sequence, $sequence === 1 ? 'file.uploaded' : 'file.revision_added',
            true, $tenant, 'drive', '2', 'node', '4', $sequence, CarbonImmutable::now(),
            ['subject' => ['type' => 'node', 'id' => '4']],
        );
        $control = new DeliveryControl($database, new DatabaseOptions, $event->eventId, $projection->id(), 1, null);
        expect($projection->consume($event, $control)->outcome)->toBe(ConsumeResult::DONE);
    };
    $deliver(2, 'other');
    expect($db->table('office_tasks')->count())->toBe(0);
    $deliver(2);
    $deliver(1);
    $db->table('office_assignments')->where('review_key', $key)->update(['generation' => 2, 'reviewer' => 'B']);
    $db->table('office_tasks')->where('review_key', $key)->delete();
    $deliver(2);
    expect($db->table('office_tasks')->pluck('reviewer')->all())->toBe(['B'])
        ->and($db->table('office_receipts')->count())->toBe(2)
        ->and($db->table('office_notices')->count())->toBe(1);
    $db->table('office_assignments')->where('review_key', $key)->update(['generation' => 3, 'reviewer' => null]);
    $projection->refresh($key);
    expect($db->table('office_tasks')->count())->toBe(0);
});

it('only serves the exact authorized bytes of a committed resumable upload', function (): void {
    require_once dirname(__DIR__, 3).'/docs/guides/examples/OfficeFileDelivery.php';
    config()->set('vaulter-drive.uploads.resumable.min_chunk_size', 1);
    Storage::fake('local');
    $drive = V1::drive()->actingAs($owner = V1::user());
    $digest = hash('sha256', 'firstlast');
    $session = $drive->uploads()->initiate(new InitiateUploadInput(
        UploadProtocol::Tus, targetName: 'report.txt', expectedSha256: $digest, totalSizeBytes: 9,
    ));
    foreach ([[0, 'first'], [0, 'first'], [5, 'last']] as [$offset, $bytes]) {
        $part = DriveTestHelpers::streamFor($bytes);
        try {
            $drive->uploads()->patch($session, $part, $offset);
        } finally {
            if (is_resource($part)) {
                fclose($part);
            }
        }
        expect($drive->nodes()->children())->toHaveCount(0);
    }
    $file = $drive->uploads()->complete($session);
    $revision = $file->file->revisionId;
    expect($drive->uploads()->complete($session)->id)->toBe($file->id)
        ->and($drive->nodes()->children())->toHaveCount(1)
        ->and($drive->files()->revisions($file))->toHaveCount(1)
        ->and(OfficeFileDelivery::open($drive, V1::user(2), $file->id, $revision, $digest))->toBeNull()
        ->and(OfficeFileDelivery::open($drive, $owner, $file->id, $revision, hash('sha256', 'wrong')))->toBeNull();
    $verified = OfficeFileDelivery::open($drive, $owner, $file->id, $revision, $digest);
    expect($verified)->not->toBeNull();
    try {
        expect(stream_get_contents($verified->stream))->toBe('firstlast');
    } finally {
        fclose($verified->stream);
    }
    foreach (Storage::disk('local')->allFiles() as $path) {
        Storage::disk('local')->put($path, 'tampering');
    }
    expect(OfficeFileDelivery::open($drive, $owner, $file->id, $revision, $digest))->toBeNull();
});
