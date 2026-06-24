<?php

namespace BanditConsult\DbSync\Commands;

use BanditConsult\DbSync\Services\BackupManager;
use Illuminate\Console\Command;

class BackupCommand extends Command
{
    protected $signature = 'db:backup
                            {--production : Create a production backup (via SSH tunnel)}
                            {--local : Create a local backup}
                            {--connection= : Specify a connection name}
                            {--list : List available backups}';

    protected $description = 'Create a database backup with environment prefix';

    public function handle(): int
    {
        $manager = new BackupManager();
        $manager->setLogger(fn($msg) => $this->line($msg));

        // List mode
        if ($this->option('list')) {
            return $this->listBackups($manager);
        }

        // Determine environment
        $environment = $this->getEnvironment();
        $connection = $this->option('connection') ?? ($environment === 'production' ? 'production' : 'local');

        $this->info("Creating {$environment} database backup...");
        $this->newLine();

        try {
            $backupFile = $manager->backup($connection, $environment);

            $this->newLine();
            $this->info('✓ Backup created successfully!');
            $this->line('File: ' . basename($backupFile));

            return 0;
        } catch (\Exception $e) {
            $this->error('Backup failed: ' . $e->getMessage());
            \Illuminate\Support\Facades\Log::error('[db-sync] Backup failed: ' . $e->getMessage());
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

    protected function listBackups(BackupManager $manager): int
    {
        $backups = $manager->getBackups();

        if (empty($backups)) {
            $this->info('No backups found.');
            return 0;
        }

        $this->info('Available backups:');
        $this->newLine();

        $rows = array_map(fn($b) => [
            $b['filename'],
            $b['environment'],
            $b['size_human'],
            $b['created_at'],
        ], $backups);

        $this->table(
            ['Filename', 'Environment', 'Size', 'Created'],
            $rows
        );

        return 0;
    }
}
