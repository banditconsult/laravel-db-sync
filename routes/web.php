<?php

use BanditConsult\DbSync\Http\Controllers\DbSyncController;
use Illuminate\Support\Facades\Route;

Route::group([
    'prefix'     => config('db-sync.ui.route_prefix', 'db-sync'),
    'middleware' => config('db-sync.ui.middleware', ['web', 'auth']),
    'as'         => 'db-sync.',
], function () {
    Route::get('/', [DbSyncController::class, 'index'])->name('index');
    Route::get('/docs', [DbSyncController::class, 'docs'])->name('docs');
    Route::get('/queue/status', [DbSyncController::class, 'queueStatus'])->name('queue.status');
    Route::post('/queue/start', [DbSyncController::class, 'queueStart'])->name('queue.start');
    Route::post('/queue/stop', [DbSyncController::class, 'queueStop'])->name('queue.stop');
    Route::post('/queue/clear-log',    [DbSyncController::class, 'queueClearLog'])->name('queue.clear-log');
    Route::post('/queue/clear',        [DbSyncController::class, 'queueClear'])->name('queue.clear');
    Route::delete('/queue/job/{id}',   [DbSyncController::class, 'queueCancelJob'])->name('queue.cancel-job');
    Route::delete('/queue/failed',     [DbSyncController::class, 'queueClearFailed'])->name('queue.clear-failed');
    Route::post('/backup', [DbSyncController::class, 'backup'])->name('backup');
    Route::post('/restore', [DbSyncController::class, 'restore'])->name('restore');
    Route::get('/sync/preview', [DbSyncController::class, 'previewSync'])->name('sync.preview');
    Route::get('/sync/preview-to-production', [DbSyncController::class, 'previewSyncToProduction'])->name('sync.preview-to-production');
    Route::post('/sync', [DbSyncController::class, 'sync'])->name('sync');
    Route::post('/rollback', [DbSyncController::class, 'rollback'])->name('rollback');
    Route::delete('/backup', [DbSyncController::class, 'delete'])->name('delete');
});
