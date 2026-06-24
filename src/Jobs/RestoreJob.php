<?php

namespace BanditConsult\DbSync\Jobs;

use BanditConsult\DbSync\Services\BackupManager;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class RestoreJob implements ShouldQueue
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
        $manager->restore($this->fullPath);
        Log::info('[db-sync] RestoreJob complete: ' . $this->filename);
    }

    public function failed(\Throwable $e): void
    {
        Log::error('[db-sync] RestoreJob failed (' . $this->filename . '): ' . $e->getMessage());
    }
}
