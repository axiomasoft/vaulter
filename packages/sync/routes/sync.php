<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Vaulter\Sync\Http\MergeController;
use Vaulter\Sync\Http\RequireSyncScope;
use Vaulter\Sync\Http\SyncCommandController;

Route::prefix('sync/v1')->middleware(RequireSyncScope::class)->group(static function (): void {
    Route::post('/commands', [SyncCommandController::class, 'submit'])->name('vaulter.sync.commands.submit');
    Route::get('/operations/{operationId}', [SyncCommandController::class, 'status'])->name('vaulter.sync.operations.status');
    Route::post('/merge/preview', [MergeController::class, 'preview'])->name('vaulter.sync.merge.preview');
    Route::post('/merge/plans/{planId}/commit', [MergeController::class, 'commit'])->name('vaulter.sync.merge.commit');
    Route::get('/merge/plans/{planId}', [MergeController::class, 'status'])->name('vaulter.sync.merge.status');
});
