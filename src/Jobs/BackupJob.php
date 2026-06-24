<?php

namespace BanditConsult\DbSync\Jobs;

use BanditConsult\DbSync\Services\BackupManager;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class BackupJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 600;
    public int $tries   = 1;

    public function __construct(
        public readonly string $dbConnection,
        public readonly string $environment,
    ) {}

    public function handle(BackupManager $manager): void
    {
        $manager->setLogger(fn ($msg) => Log::info('[db-sync] ' . $msg));
        $manager->backup($this->dbConnection, $this->environment);
        Log::info("[db-sync] BackupJob complete: {$this->environment}");
    }

    public function failed(\Throwable $e): void
    {
        Log::error("[db-sync] BackupJob failed ({$this->environment}): " . $e->getMessage());
    }
}
