<?php

namespace BanditConsult\DbSync\Commands;

use BanditConsult\DbSync\Services\BackupManager;
use Illuminate\Console\Command;

class BackupCleanupCommand extends Command
{
    protected $signature = 'db:backup:cleanup
                            {--days= : Delete backups older than this many days}
                            {--force : Skip confirmation prompt}';

    protected $description = 'Remove old backup files';

    public function handle(): int
    {
        $days = $this->option('days') ?? config('db-sync.backup_retention_days', 7);

        $manager = new BackupManager();
        $manager->setLogger(fn($msg) => $this->line($msg));

        // Show what will be deleted
        $cutoff = now()->subDays($days);
        $backups = $manager->getBackups();
        $toDelete = array_filter($backups, fn($b) => strtotime($b['created_at']) < $cutoff->timestamp);

        if (empty($toDelete)) {
            $this->info("No backups older than {$days} days found.");
            return 0;
        }

        $this->info("Found " . count($toDelete) . " backup(s) older than {$days} days:");
        $this->newLine();

        foreach ($toDelete as $backup) {
            $this->line("  • {$backup['filename']} ({$backup['size_human']}) - {$backup['created_at']}");
        }

        $this->newLine();

        if (!$this->option('force')) {
            if (!$this->confirm('Delete these backups?')) {
                $this->info('Cleanup cancelled.');
                return 0;
            }
        }

        $deleted = $manager->cleanup($days);

        $this->newLine();
        $this->info("✓ Deleted {$deleted} backup(s).");

        return 0;
    }
}
