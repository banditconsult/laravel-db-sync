<?php

namespace BanditConsult\DbSync\Jobs;

use BanditConsult\DbSync\Services\BackupManager;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class SyncToProductionJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 600;
    public int $tries   = 1;

    public function handle(BackupManager $manager): void
    {
        $backupPath = config('db-sync.backup_path', storage_path('db-backups'));
        $logger     = fn ($msg) => Log::info('[db-sync] ' . $msg);

        $manager->setLogger($logger);

        // Replace any stale rollback snapshot for this direction
        foreach (glob($backupPath . '/pre-push-to-production-*.zip') ?: [] as $f) {
            @unlink($f);
        }

        // Snapshot production BEFORE overwriting it (rollback point)
        $manager->backup('production', 'pre-push-to-production');

        // Dump local and push to production
        $localDump = $manager->backup('local', 'local');
        $manager->restoreToProduction($localDump);

        Log::info('[db-sync] SyncToProductionJob complete');
    }

    public function failed(\Throwable $e): void
    {
        Log::error('[db-sync] SyncToProductionJob failed: ' . $e->getMessage());
    }
}
