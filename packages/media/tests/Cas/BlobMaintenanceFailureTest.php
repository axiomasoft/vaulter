<?php

declare(strict_types=1);

use Illuminate\Database\DeadlockException;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Console\Command\Command;
use Vaulter\Contracts\Observability\MetricsRecorder;
use Vaulter\Media\Cas\BlobGarbageCollector;
use Vaulter\Media\Cas\BlobReconciler;
use Vaulter\Media\Contracts\Cas\ContentStore;
use Vaulter\Media\Enums\Cas\BlobStatus;
use Vaulter\Media\Tests\Cas\CasTestHelpers;
use Vaulter\Testing\FakeMetricsRecorder;

beforeEach(function (): void {
    Storage::fake('local');
    Exceptions::fake();
    $this->metrics = new FakeMetricsRecorder;
    $this->app->instance(MetricsRecorder::class, $this->metrics);
});

function assertBlobFailureMetric(FakeMetricsRecorder $metrics, string $phase): void
{
    $metrics->assertCounter('vaulter_gc_failures_total', ['phase' => $phase]);
    $failures = array_filter($metrics->emissions(), static fn (array $metric): bool => $metric['name'] === 'vaulter_gc_failures_total');
    expect(array_column($failures, 'value'))->toBe([1]);
}

it('rolls back a retired disk delete and sweeps the next blob', function (BlobStatus $status, string $phase): void {
    [$first, $middle, $last] = CasTestHelpers::seedBlobRows(3, 'sweep ', $status, [
        'delete_after_at' => now()->subHour(),
        'first_seen_at' => now()->subDays(2),
    ]);
    $middle->forceFill(['disk' => 'retired'])->save();

    $gc = app(BlobGarbageCollector::class);
    $pending = $status === BlobStatus::Pending;
    $result = $pending ? $gc->sweepPending(1) : $gc->sweep();

    expect($result)->toBe(['swept' => 2, 'skipped' => 0, 'failed' => 1])
        ->and($first->fresh()->status)->toBe(BlobStatus::Deleted)
        ->and($middle->fresh()->status)->toBe($status)
        ->and($last->fresh()->status)->toBe(BlobStatus::Deleted);
    Storage::disk('local')->assertMissing($last->storage_key);
    Exceptions::assertReported(InvalidArgumentException::class);
    assertBlobFailureMetric($this->metrics, $phase);

    $this->artisan('vaulter:blobs:gc', ['--pending' => $pending, '--grace' => 1])
        ->expectsOutputToContain('Blob sweep failures: 1.')
        ->assertExitCode(Command::FAILURE);
})->with([[BlobStatus::Tombstoned, 'sweep'], [BlobStatus::Pending, 'pending']]);

it('distinguishes an unreachable disk from a later missing object and continues recounting', function (): void {
    $rows = CasTestHelpers::seedBlobRows(1001, 'reconcile ', BlobStatus::Committed);
    $rows[1]->forceFill(['disk' => 'retired'])->save();
    $rows[1000]->forceFill(['ref_count' => 7])->save();
    Storage::disk('local')->delete($rows[2]->storage_key);

    $result = app(BlobReconciler::class)->reconcile();

    expect($result)->toBe([
        'reconciled' => 1001,
        'changed' => 1,
        'dangling' => [(string) $rows[2]->getKey()],
        'unverified' => [(string) $rows[1]->getKey()],
    ])->and($rows[1000]->fresh()->ref_count)->toBe(0);
    Exceptions::assertReported(InvalidArgumentException::class);
    assertBlobFailureMetric($this->metrics, 'reconcile');

    // The unverified object alone must fail the command.
    Storage::disk('local')->put($rows[2]->storage_key, 'reconcile 2');
    $this->artisan('vaulter:blobs:reconcile')
        ->expectsOutputToContain('Unverified blobs: '.$rows[1]->getKey())
        ->assertExitCode(Command::FAILURE);
});

it('counts a row-specific database error without treating it as a disconnect', function (): void {
    CasTestHelpers::seedBlobRows(2, 'row failure ', BlobStatus::Tombstoned, ['delete_after_at' => now()->subHour()]);
    $store = $this->mock(ContentStore::class);
    $store->shouldReceive('delete')->once()->andThrow(new PDOException('SQLSTATE[23000]: constraint violation'));
    $store->shouldReceive('delete')->once();

    expect(app(BlobGarbageCollector::class)->sweep())->toBe(['swept' => 1, 'skipped' => 0, 'failed' => 1]);
    Exceptions::assertReported(PDOException::class);
});

it('propagates a database disconnect from the content store', function (BlobStatus $status, string $method): void {
    CasTestHelpers::seedBlobRows(1, 'disconnect ', $status, ['delete_after_at' => now()->subHour()]);
    $error = new PDOException('MySQL server has gone away');
    $this->mock(ContentStore::class)->shouldReceive($method)->once()->andThrow($error);

    expect(fn () => $method === 'delete'
        ? app(BlobGarbageCollector::class)->sweep()
        : app(BlobReconciler::class)->reconcile())->toThrow($error);
    Exceptions::assertNothingReported();
})->with([[BlobStatus::Tombstoned, 'delete'], [BlobStatus::Committed, 'exists']]);

it('propagates deadlocks to the enclosing transaction without reporting a blob failure', function (BlobStatus $status, string $method): void {
    CasTestHelpers::seedBlobRows(1, 'deadlock ', $status, ['delete_after_at' => now()->subHour()]);
    $cause = new PDOException('Deadlock found when trying to get lock', 40001);
    // RefreshDatabase supplies the outer transaction. The sweep opens a nested one,
    // while reconciliation can receive an already wrapped failure from the store.
    $error = $method === 'delete' ? $cause : new DeadlockException('Nested transaction failed', previous: $cause);
    $this->mock(ContentStore::class)->shouldReceive($method)->once()->andThrow($error);

    expect(fn () => $method === 'delete'
        ? app(BlobGarbageCollector::class)->sweep()
        : app(BlobReconciler::class)->reconcile())->toThrow(DeadlockException::class);
    Exceptions::assertNothingReported();
})->with([[BlobStatus::Tombstoned, 'delete'], [BlobStatus::Committed, 'exists']]);
