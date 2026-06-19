<?php

namespace BanditConsult\DbSync\Commands;

use BanditConsult\DbSync\Services\BackupManager;
use Illuminate\Console\Command;

class RestoreCommand extends Command
{
    protected $signature = 'db:restore
                            {--production : Restore from production backups}
                            {--local : Restore from local backups}
                            {--backup= : Specific backup filename to restore}
                            {--force : Skip confirmation prompt}';

    protected $description = 'Restore database from a backup file';

    public function handle(): int
    {
        $manager = new BackupManager();
        $manager->setLogger(fn($msg) => $this->line($msg));

        $environment = $this->getEnvironment();
        $backups = $manager->getBackups($environment);

        if (empty($backups)) {
            $this->error("No {$environment} backups found.");
            return 1;
        }

        // If specific backup provided
        $backupFile = $this->option('backup');

        if ($backupFile) {
            $found = null;
            foreach ($backups as $backup) {
                if ($backup['filename'] === $backupFile) {
                    $found = $backup;
                    break;
                }
            }

            if (!$found) {
                $this->error("Backup not found: {$backupFile}");
                return 1;
            }

            $backupPath = $found['path'];
        } else {
            // Interactive selection
            $this->info('Available backups:');
            $this->newLine();

            foreach ($backups as $index => $backup) {
                $this->line(sprintf(
                    '[%d] %s (%s) - %s',
                    $index + 1,
                    $backup['filename'],
                    $backup['size_human'],
                    $backup['created_at']
                ));
            }

            $this->newLine();
            $choice = $this->ask('Enter the number of the backup to restore (or "q" to quit)');

            if ($choice === 'q' || $choice === null) {
                $this->info('Restore cancelled.');
                return 0;
            }

            $index = (int) $choice - 1;

            if (!isset($backups[$index])) {
                $this->error('Invalid selection.');
                return 1;
            }

            $backupPath = $backups[$index]['path'];
        }

        // Confirm
        if (!$this->option('force')) {
            $this->warn('⚠️  WARNING: This will OVERWRITE your current database!');
            $this->line('Restoring from: ' . basename($backupPath));
            $this->newLine();

            if (!$this->confirm('Are you sure you want to continue?')) {
                $this->info('Restore cancelled.');
                return 0;
            }
        }

        try {
            $manager->restore($backupPath);

            $this->newLine();
            $this->info('✓ Database restored successfully!');

            return 0;
        } catch (\Exception $e) {
            $this->error('Restore failed: ' . $e->getMessage());
            return 1;
        }
    }

    protected function getEnvironment(): string
    {
        if ($this->option('production')) {
            return 'production';
        }

        if ($this->option('local')) {
            return 'local';
        }

        // Default to current environment
        $appEnv = config('app.env');
        return $appEnv === 'production' ? 'production' : 'local';
    }
}
