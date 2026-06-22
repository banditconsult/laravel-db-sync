<?php

namespace BanditConsult\DbSync\Jobs;

use BanditConsult\DbSync\Models\DbSyncBackups;
use BanditConsult\DbSync\Services\BackupManager;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class RollbackJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 600;
    public int $tries   = 1;

    public function __construct(
        public readonly string $fullPath,
        public readonly string $filename,
    ) {}

    public function handle(BackupManager $manager): void
    {
        $manager->setLogger(fn ($msg) => Log::info('[db-sync] ' . $msg));

        if (str_starts_with($this->filename, 'pre-push-to-production-')) {
            $manager->restoreToProduction($this->fullPath);
            $target = 'production';
        } else {
            $manager->restore($this->fullPath);
            $target = 'local';
        }

        DbSyncBackups::where('file_path', $this->filename)->delete();
        @unlink($this->fullPath);

        Log::info("[db-sync] RollbackJob complete — rolled back {$target}");
    }

    public function failed(\Throwable $e): void
    {
        Log::error('[db-sync] RollbackJob failed: ' . $e->getMessage());
    }
}
