<?php

declare(strict_types=1);

use App\Office\OfficeProjection;
use App\Office\OfficeReport;
use App\Office\OfficeReportDesk;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Vaulter\Ai\Core\Contracts\ApprovedCommandContextResolver;
use Vaulter\Ai\Core\Contracts\Office;
use Vaulter\Ai\Core\Data\OfficeRequest;
use Vaulter\Ai\Core\Enums\OfficeOperation;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Documents\Facades\Documents;
use Vaulter\Drive\Data\ListOptions;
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

/** Only the assisted drill loads AI services. Never dispatch a write or replay a prompt. */
function verifyRecoveredComment(array $case, object $source): array
{
    $agent = $case['agent'];
    $db = app(VaulterDatabase::class)->connection();
    // A04 and A05 can be different actions. A direct estimate proposal has no run step of its own.
    $step = $db->table('v_ai_run_steps as s')
        ->join('v_ai_runs as run', 'run.run_id', '=', 's.run_id')
        ->join('v_ai_owner_routes as r', 'r.proposal_id', '=', 's.proposal_id')
        ->where([
            's.run_id' => $agent['run_id'], 's.step_id' => $agent['step_id'], 's.operation' => 'office.commit',
            's.receipt_id' => $agent['step_receipt'], 's.resource_id' => $agent['step_resource'],
        ])->whereIn('s.state', ['finished', 'verified'])
        ->whereColumn('r.tenant_id', 'run.tenant_id')->whereColumn('r.project_scope', 'run.project_scope')
        ->whereColumn('r.effective_subject', 'run.effective_subject')->whereColumn('r.command_id', 's.command_id')
        ->whereColumn('r.resource_id', 's.resource_id')->whereColumn('r.receipt_id', 's.receipt_id');
    ensureDrill($step->count() === 1, 'Run step and owner route disagree.');
    $route = $db->table('v_ai_owner_routes as r')
        ->join('v_ai_proposals as p', 'r.proposal_id', '=', 'p.proposal_id')
        ->where([
            'r.proposal_id' => $agent['proposal'], 'r.resource_id' => $case['memo'],
            'r.command_id' => $agent['command'], 'r.receipt_id' => $agent['receipt'],
            'p.command_name' => 'text.add_comment@1', 'p.approval_mode' => 'human', 'p.decision' => 'approved',
        ])->whereNotNull('p.approver_subject')->whereNotNull('p.decided_at')->first(['r.*', 'p.policy_revision']);
    ensureDrill($route !== null, 'No approved route for the recovered comment.');
    $context = app(ApprovedCommandContextResolver::class)->resolve($route->tenant_id, $route->proposal_id);
    ensureDrill($context !== null && $context->tenantId === $route->tenant_id
        && $context->projectScope === $route->project_scope && $context->effectiveSubject === $route->effective_subject
        && $context->policyRevision === $route->policy_revision && $context->actor !== null && !isset($context->attributes['office_run_id']),
        'Restore the original host policy and initiator before reconciling.');
    $office = app(Office::class);
    $query = static function (OfficeOperation $operation, array $input) use ($office, $context, $case): object {
        $response = $office->handle($context, new OfficeRequest(1, $operation, (object) [
            'resource_id' => $case['memo'], ...$input,
        ]));
        ensureDrill($response->ok && is_object($response->result), 'AI owner evidence unavailable.');

        return $response->result;
    };
    $status = $query(OfficeOperation::Status, ['command_id' => $agent['command']]);
    ensureDrill($status->state === 'committed' && $status->receipt_id === $agent['receipt']
        && $status->command_id === $agent['command'], 'Command receipt changed.');
    foreach (['at_commit' => 'passed', 'current' => $agent['current']] as $mode => $expected) {
        $proof = $query(OfficeOperation::Verify, ['receipt_id' => $agent['receipt'], 'mode' => $mode]);
        $checks = array_column($proof->checks, 'actual', 'name');
        ensureDrill($proof->outcome === $expected && $proof->receipt_id === $agent['receipt']
            && $proof->marker->generation === $status->marker->generation
            && $checks['marks'] === [$agent['comment'], $agent['anchor_sha256']],
            'Comment identity, anchor or verification changed.');
        if ($mode === 'at_commit') {
            $accepted = $checks['text_exact'];
        } else {
            ensureDrill($checks['text_exact'] === $accepted, 'Recovered comment body differs.');
        }
    }

    $viewer = Vaulter::findDriveById($case['drive'])->actingAs($context->actor);
    $comments = Documents::comments($viewer);
    $cursor = null;
    $matches = 0;
    do {
        $page = $comments->list($case['memo'], new ListOptions(perPage: 100, cursor: $cursor));
        foreach ($page->items as $item) {
            if (($item->anchor['anchor_digest'] ?? null) !== $agent['anchor_sha256'] || $item->body !== $accepted) {
                continue;
            }
            $citation = $item->anchor['citation'] ?? [];
            ensureDrill($item->id === $agent['comment'] && ($citation['kind'] ?? null) === 'sheet_ref'
                && ($citation['resource_id'] ?? null) === $source->sourceNodeId
                && ($citation['revision_id'] ?? null) === $source->sourceRevisionId
                && ($citation['value_digest'] ?? null) === $agent['value_sha256'],
                'Comment is detached from the reviewed workbook checkpoint.');
            $matches++;
        }
        $cursor = $page->nextCursor;
    } while ($cursor !== null);
    ensureDrill($matches === 1, 'Expected exactly one accepted estimate comment.');

    return ['at_commit' => 'passed', 'current' => $agent['current'],
        'step_receipt_sha256' => hash('sha256', $agent['step_receipt']),
        'receipt_sha256' => hash('sha256', $agent['receipt']), 'matching_comments' => $matches];
}

function verifyTenantIsolation(array $case, object $release, object $drive): array
{
    $tenantB = $case['tenant_b'] ?? null;
    if (!is_array($tenantB)) {
        return ['checked' => false, 'reason' => 'single_tenant_pilot'];
    }
    $foreignUserId = $tenantB['user'] ?? null;
    $foreignDriveId = $tenantB['drive'] ?? null;
    ensureDrill($foreignUserId !== null && $foreignDriveId !== null, 'Incomplete tenant_b fixture.');
    $foreignDrive = Vaulter::findDriveById((string) $foreignDriveId);
    ensureDrill($foreignDrive !== null && $foreignDrive->snapshot()->id !== $drive->snapshot()->id, 'tenant_b must be an isolated drive.');
    $foreignUser = Auth::createUserProvider()->retrieveById($foreignUserId);
    ensureDrill($foreignUser !== null, 'Missing tenant_b user.');
    $foreignActor = $foreignDrive->actingAs($foreignUser);
    $node = (string) ($tenantB['node'] ?? $case['memo']);
    $exchange = app(ExchangeManager::class);
    $denied = false;
    try {
        $leak = $exchange->releases($foreignActor)->download($node, $release->id);
        fclose($leak->stream);
    } catch (Throwable) {
        $denied = true;
    }
    ensureDrill($denied, 'tenant_b accessed tenant_a release artifact.');

    return [
        'checked' => true,
        'tenant_b_drive' => $foreignDrive->snapshot()->id,
        'matching_node_id' => $node === (string) $case['memo'],
        'release_access' => 'denied',
    ];
}

function verifyPublicationUniqueness(object $db, string $releaseId): int
{
    $count = $db->table('office_receipts')->where('event_id', '!=', '')->count();
    ensureDrill($count >= 1, 'Expected at least one recorded publication/review receipt.');
    $duplicates = $db->selectOne(
        'SELECT count(*) AS total FROM (SELECT event_id FROM office_receipts GROUP BY event_id HAVING count(*) > 1) d',
    );
    ensureDrill((int) ($duplicates->total ?? 0) === 0, 'Duplicate publication receipts detected.');

    return $count;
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
$aiDisabled = getenv('OFFICE_REPLAY_DISABLE_AI') === '1' || (($case['ai_disabled'] ?? false) === true);
$agent = $aiDisabled
    ? ['skipped' => true, 'reason' => 'ai_disabled']
    : (isset($case['agent']) ? verifyRecoveredComment($case, $binding->sources[0]) : null);
$tenantIsolation = verifyTenantIsolation($case, $release, $drive);
$uniqueReceipts = verifyPublicationUniqueness($db, $release->id);
file_put_contents($work.'/replay.json', json_encode([
    'ok' => true, 'agent' => $agent, 'ai_disabled' => $aiDisabled,
    'tenant_isolation' => $tenantIsolation, 'unique_receipts' => $uniqueReceipts,
    'redelivered' => count($events), 'tasks' => $db->table('office_tasks')->count(),
    'artifact_sha256' => $sha, 'revoked' => 'source_access_denied', 'approval' => $binding->id,
    'release_id' => $release->id, 'revision' => $binding->revisionId,
    'workbook_revision' => $binding->sources[0]->sourceRevisionId,
    'value_sha256' => $binding->sources[0]->valueSha256, 'ack' => $ack,
], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
