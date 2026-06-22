<?php

namespace BanditConsult\DbSync\Jobs;

use BanditConsult\DbSync\Services\BackupManager;
use BanditConsult\DbSync\Services\SyncEngine;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class SyncFromProductionJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 600;
    public int $tries   = 1;

    public function handle(SyncEngine $engine, BackupManager $backupManager): void
    {
        $backupPath = config('db-sync.backup_path', storage_path('db-backups'));

        // Replace any stale rollback snapshot for this direction
        foreach (glob($backupPath . '/pre-sync-from-production-*.zip') ?: [] as $f) {
            @unlink($f);
        }
        foreach (glob($backupPath . '/local-pre-sync-*.zip') ?: [] as $f) {
            @unlink($f);
        }

        $logger = fn ($msg) => Log::info('[db-sync] ' . $msg);
        $engine->setLogger($logger);

        $stats = $engine->sync('production', null, true);

        Log::info('[db-sync] SyncFromProductionJob complete', $stats);
    }

    public function failed(\Throwable $e): void
    {
        Log::error('[db-sync] SyncFromProductionJob failed: ' . $e->getMessage());
    }
}
