<?php

declare(strict_types=1);

use App\Office\OfficeProjection;
use App\Office\OfficeReport;
use App\Office\OfficeReportDesk;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Documents\Facades\Documents;
use Vaulter\Drive\Enums\Access\Ability;
use Vaulter\Drive\Facades\Vaulter;
use Vaulter\EditorPro\Exchange\Errors\ExchangeErrorCode;
use Vaulter\EditorPro\Exchange\Exceptions\ExchangeException;
use Vaulter\EditorPro\Exchange\ExchangeManager;
use Vaulter\Events\Outbox\OutboxRelay;

function ensureDrill(bool $condition, string $reason): void
{
    if (!$condition) {
        throw new RuntimeException($reason);
    }
}

ensureDrill(PHP_SAPI === 'cli' && $argc === 3 && getenv('APP_ENV') === 'testing'
    && preg_match('/^office_restored_[a-f0-9]{16}$/D', (string) getenv('DB_DATABASE')) === 1,
    'Run from the isolated recovery controller.');
$case = json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
$work = realpath($argv[2]);
ensureDrill(is_string($work) && is_dir($work.'/media') && !file_exists($work.'/replay.json'), 'Invalid rehearsal directory.');
require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$db = app(VaulterDatabase::class)->connection();
ensureDrill($app->environment('testing') && $db->getDriverName() === 'pgsql'
    && $db->getConfig('host') === getenv('DB_HOST') && (string) $db->getConfig('port') === getenv('DB_PORT')
    && $db->selectOne('SELECT current_database() AS name')->name === getenv('DB_DATABASE'),
    'Refusing to replay outside the restored database.');
ensureDrill(config('vaulter-media.disk') === 'local' && !config('vaulter.tenancy.enabled')
    && !config('vaulter.modules.webhooks') && config('filesystems.disks.local.driver') === 'local',
    'Only the single-tenant local-disk pilot is supported.');
config(['filesystems.disks' => ['local' => ['driver' => 'local', 'root' => $work.'/media', 'throw' => true]]]);
Storage::forgetDisk('local');

// Verify continuity independently of the dump's byte-level fingerprints, including an uncompacted tail.
$bad = $db->selectOne(<<<'SQL'
    SELECT count(*) AS failures
    FROM v_collaboration_heads h
    JOIN v_documents d ON d.id = h.document_id
    LEFT JOIN v_document_sync_states s ON s.document_id = d.id
    WHERE h.retired_at IS NULL AND (
        h.generation <> d.collab_epoch OR h.checkpoint_version <> d.state_version
        OR h.checkpoint_seq < 0 OR h.checkpoint_seq > h.head_seq
        OR (h.head_seq = h.checkpoint_seq AND s.pending_through_seq IS NOT NULL)
        OR (h.head_seq > h.checkpoint_seq AND
            (s.pending_through_seq IS DISTINCT FROM h.head_seq OR s.pending_generation IS DISTINCT FROM h.generation))
        OR (SELECT count(*) FROM v_collaboration_updates u
            WHERE u.document_id = h.document_id AND u.generation = h.generation) <> h.head_seq - h.checkpoint_seq
        OR EXISTS (
            SELECT 1 FROM v_collaboration_updates u
            LEFT JOIN v_collaboration_receipts r USING (document_id, generation, update_id, seq, sha256)
            WHERE u.document_id = h.document_id AND u.generation = h.generation
              AND (u.seq <= h.checkpoint_seq OR u.seq > h.head_seq OR r.update_id IS NULL
                OR u.payload IS NULL OR encode(sha256(CASE WHEN u.payload_raw THEN u.payload
                    ELSE decode(convert_from(u.payload, 'UTF8'), 'base64') END), 'hex') IS DISTINCT FROM u.sha256)
        )
    )
    SQL);
ensureDrill((int) $bad->failures === 0, 'Invalid checkpoint or missing journal receipt.');
$actor = Auth::createUserProvider()->retrieveById($case['publisher']);
$revoked = Auth::createUserProvider()->retrieveById($case['revoked_reader']);
ensureDrill($actor !== null && $revoked !== null && !$actor->is($revoked), 'Expected two distinct pilot users.');
$drive = Vaulter::findDriveById($case['drive']) ?? throw new RuntimeException('Missing pilot drive.');
$publisher = $drive->actingAs($actor);
$node = $case['memo'];
$reports = app(OfficeReport::class);
$binding = $reports->approved($publisher, $node, $case['request'], $case['snapshot_digest']);
$memo = Documents::in($publisher)->content($node, $binding->revisionId);
ensureDrill($memo->revision !== null && $memo->content->contentHash() === $case['memo_hash'], 'Wrong memo revision.');
$ack = $case['ack'];
$confirmed = app(OfficeReportDesk::class)->confirmed($publisher, $node, $binding);
ensureDrill($confirmed->revision === $memo->revision->id && (int) $confirmed->state_version === $memo->revision->stateVersion
    && (int) $confirmed->generation === $ack['generation'] && (int) $confirmed->ack_seq === $ack['seq']
    && $confirmed->update_id === $ack['update_id'] && $confirmed->update_hash === $ack['sha256']
    && (int) $confirmed->covered_through >= $ack['seq'] && $confirmed->release_id === $case['release']
    && $confirmed->artifact_sha256 === $case['artifact_sha256'], 'ACK, selection and decision do not agree.');
$receipt = ['document_id' => $memo->documentId, 'generation' => $ack['generation'], 'update_id' => $ack['update_id']];
ensureDrill($db->table('v_collaboration_receipts')->where($receipt + ['seq' => $ack['seq'], 'sha256' => $ack['sha256']])->count() === 1
    && $memo->revision->epoch === $ack['generation']
    && $db->table('v_collaboration_heads')->where(['document_id' => $memo->documentId, 'generation' => $ack['generation']])
        ->where('checkpoint_seq', '>=', $confirmed->covered_through)->exists(), 'Missing approval checkpoint.');
$exchange = app(ExchangeManager::class);
$releases = $exchange->releases($publisher);
$release = $releases->find($node, $case['release']);
$reports->matchRelease($binding, $release);
$download = $releases->download($node, $release->id);
try {
    $hash = hash_init('sha256');
    $size = hash_update_stream($hash, $download->stream);
    $sha = hash_final($hash);
    ensureDrill($size === $release->artifactBytes && $size > 0 && $sha === $case['artifact_sha256']
        && $sha === $release->artifactSha256 && $sha === $download->sha256, 'Release bytes differ.');
} finally {
    fclose($download->stream);
}
$reader = $drive->actingAs($revoked);
ensureDrill($reader->nodes()->abilities($node)->flags[Ability::Download->value] ?? false,
    'The revoked user must still have download rights on the memo itself.');
try {
    $leak = $exchange->releases($reader)->download($node, $release->id);
    fclose($leak->stream);
    throw new RuntimeException('Revoked workbook access did not block delivery.');
} catch (ExchangeException $failure) {
    ensureDrill($failure->exchangeCode() === ExchangeErrorCode::SourceAccessDenied, 'Unexpected reason for denial.');
}

// Only the local projection is allowed to consume. A real network receiver must remain disabled.
$projection = app(OfficeProjection::class);
$consumer = $projection->id();
$relay = app(OutboxRelay::class);
ensureDrill(isset($relay->consumers()[$consumer]), 'Register the Office projection before taking the snapshot.');
$events = $db->table('v_outbox_deliveries')->where('consumer_id', $consumer)->where('state', 'pending')
    ->orderByDesc('outbox_seq')->pluck('outbox_seq', 'event_id')->all();
ensureDrill($events !== [], 'No queued review delivery.');
$drain = static function () use ($relay, $consumer, $db): void {
    for ($pass = 0; $pass < 100; $pass++) {
        $relay->pass($consumer, 100);
        if (!$db->table('v_outbox_deliveries')->where('consumer_id', $consumer)->where('state', '!=', 'done')->exists()) {
            return;
        }
    }

    throw new RuntimeException('Pending, leased or dead delivery remains. Inspect the isolated copy.');
};
$drain();
$effects = static fn (): array => [
    $db->table('office_receipts')->orderBy('review_key')->orderBy('event_id')->get()->toJson(),
    $db->table('office_notices')->orderBy('review_key')->orderBy('generation')->get()->toJson(),
];
$first = $effects();
foreach ($events as $event => $seq) {
    ensureDrill($db->table('office_receipts')->where('event_id', $event)->count() === 1, 'Expected one review effect.');
    $result = $relay->replay($consumer, (int) $seq, (int) $seq, false);
    ensureDrill($result['rows'] === 1, 'Event left the replay window.');
    $drain();
}
ensureDrill($effects() === $first, 'A duplicate delivery changed receipts or notifications.');
// Simulate losing only the derived index on the new database.
$db->transaction(static function () use ($db, $projection): void {
    $db->table('office_tasks')->delete();
    foreach ($db->table('office_assignments')->orderBy('review_key')->pluck('review_key') as $key) {
        $projection->refresh($key);
    }
    $expected = $db->table('office_assignments')->whereNotNull('reviewer')->orderBy('review_key')->get();
    $tasks = $db->table('office_tasks')->orderBy('review_key')->get();
    ensureDrill($expected->isNotEmpty() && $tasks->toJson() === $expected->toJson(), 'Incomplete task rebuild.');
});
ensureDrill($effects() === $first, 'Rebuild queued another notice.');
file_put_contents($work.'/replay.json', json_encode([
    'ok' => true, 'redelivered' => count($events), 'tasks' => $db->table('office_tasks')->count(),
    'artifact_sha256' => $sha, 'revoked' => 'source_access_denied', 'approval' => $binding->id,
    'revision' => $binding->revisionId, 'workbook_revision' => $binding->sources[0]->sourceRevisionId,
    'value_sha256' => $binding->sources[0]->valueSha256, 'ack' => $ack,
], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
