<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Vaulter\Sync\Http\SyncCommandController;

Route::prefix('sync/v1')->group(static function (): void {
    Route::post('/commands', [SyncCommandController::class, 'submit'])->name('vaulter.sync.commands.submit');
    Route::get('/operations/{operationId}', [SyncCommandController::class, 'status'])->name('vaulter.sync.operations.status');
});
