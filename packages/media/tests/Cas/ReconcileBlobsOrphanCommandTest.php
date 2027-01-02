<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Console\Command\Command;
use Vaulter\Media\Contracts\Cas\ContentStore;
use Vaulter\Media\Tests\Cas\CasTestHelpers;
use Vaulter\Media\Tests\Fixtures\Cas\NonListableContentStore;

/**
 * The vaulter:blobs:reconcile --orphans console wiring:
 * the command surfaces the orphan disk-walk and maps its result to an exit code so
 * cron/CI sees the hazard. The contract pinned here:
 *
 *  - --orphans that FINDS an orphan (report-only) exits FAILURE and lists it;
 *  - --orphans --prune on sqlite is REFUSED (prints the "needs PostgreSQL/MySQL"
 *    guidance), leaves the bytes, and still exits FAILURE (the orphan is still there);
 *  - a clean disk exits SUCCESS;
 *  - a non-listable driver is reported "listing unsupported", not failed.
 *
 * Time is frozen so the grace arithmetic is deterministic.
 */
beforeEach(function (): void {
    Storage::fake('local');
    config()->set('vaulter-media.dedup.scope', 'tenant');
    Carbon::setTestNow('2026-06-30 12:00:00');
    // Floor the orphan grace to 1h so a 48h-old seeded object is comfortably past it.
    config()->set('vaulter-media.gc.orphan_grace_hours', 1);
});

it('vaulter:blobs:reconcile --orphans with an orphan fails and lists the object', function (): void {
    $orphanKey = CasTestHelpers::seedOrphan(bytes: 'cmd orphan', scope: 't-1', ageHours: 48);

    $this->artisan('vaulter:blobs:reconcile', ['--orphans' => true])
        ->expectsOutputToContain('Orphan walk (report-only)')
        ->expectsOutputToContain($orphanKey)
        ->assertExitCode(Command::FAILURE);

    // Report-only never deletes.
    Storage::disk('local')->assertExists($orphanKey);
});

it('vaulter:blobs:reconcile --orphans --prune on sqlite prunes only the temporary sibling and fails', function (): void {
    $orphanKey = CasTestHelpers::seedOrphan(bytes: 'cmd prune refused', scope: 't-1', ageHours: 48);

    $temporary = $orphanKey.'.tmp-0123456789abcdef';
    Storage::disk('local')->put($temporary, 'abandoned');
    CasTestHelpers::ageObject($temporary, 48);

    $this->artisan('vaulter:blobs:reconcile', ['--orphans' => true, '--prune' => true])
        ->expectsOutputToContain('temporary siblings pruned')
        ->expectsOutputToContain('Orphan pruning needs PostgreSQL/MySQL')
        ->assertExitCode(Command::FAILURE);

    Storage::disk('local')->assertMissing($temporary);
    Storage::disk('local')->assertExists($orphanKey);
})->skip(
    fn (): bool => DB::connection()->getDriverName() !== 'sqlite',
    'the FAILURE exit is the SQLite prune-refusal premise; PG/MySQL prune succeeds.',
);

it('vaulter:blobs:reconcile --orphans on a clean disk succeeds', function (): void {
    // No orphan seeded — a clean disk reconciles cleanly.
    $this->artisan('vaulter:blobs:reconcile', ['--orphans' => true])
        ->expectsOutputToContain('Orphan walk (report-only)')
        ->assertExitCode(Command::SUCCESS);
});

it('vaulter:blobs:reconcile --orphans: a non-listable driver reports "listing unsupported" instead of failing on it', function (): void {
    // A genuine aged orphan is present, but the active store cannot enumerate — the
    // walk is skipped cleanly; with no dangling row the command still SUCCEEDs.
    CasTestHelpers::seedOrphan(bytes: 'unwalkable cmd', scope: 't-1', ageHours: 48);
    app()->instance(ContentStore::class, new NonListableContentStore);

    $this->artisan('vaulter:blobs:reconcile', ['--orphans' => true, '--prune' => true])
        ->expectsOutputToContain('does not support listing')
        ->assertExitCode(Command::SUCCESS);
});

it('vaulter:blobs:reconcile --orphan-grace overrides the window (a fresh object is not an orphan)', function (): void {
    // A 2h-old object: past the 1h floor, but a 24h --orphan-grace keeps it fresh.
    CasTestHelpers::seedOrphan(bytes: 'within override grace', scope: 't-1', ageHours: 2);

    $this->artisan('vaulter:blobs:reconcile', ['--orphans' => true, '--orphan-grace' => 24])
        ->expectsOutputToContain('grace 24h')
        ->assertExitCode(Command::SUCCESS);
});

it('successfully prunes a stale swap after the canonical blob has gone', function (): void {
    $key = CasTestHelpers::seedOrphan('gone', 't-1');
    $swap = $key.'.swap-0123456789abcdef';
    Storage::disk('local')->move($key, $swap);
    CasTestHelpers::ageObject($swap, 48);

    $this->artisan('vaulter:blobs:reconcile', ['--orphans' => true, '--prune' => true])
        ->expectsOutputToContain('pruned 1')
        ->assertExitCode(Command::SUCCESS);
    Storage::disk('local')->assertMissing($swap);
});
