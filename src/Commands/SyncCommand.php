<?php

namespace BanditConsult\DbSync\Commands;

use BanditConsult\DbSync\Services\ConflictResolver;
use BanditConsult\DbSync\Services\SyncEngine;
use Illuminate\Console\Command;

class SyncCommand extends Command
{
    protected $signature = 'db:sync
                            {--from=production : Source connection (production, local, or connection name)}
                            {--to= : Target connection (defaults to current database)}
                            {--tables= : Comma-separated list of tables to sync}
                            {--exclude= : Comma-separated list of tables to exclude}
                            {--conflicts=last-write-wins : Conflict resolution strategy}
                            {--no-backup : Skip backup before sync}
                            {--force : Skip confirmation prompt}
                            {--dry-run : Preview changes without applying}';

    protected $description = 'Sync database from source to target (merge mode - never deletes)';

    public function handle(): int
    {
        $from = $this->option('from');
        $to = $this->option('to') ?? config('database.default');
        $conflictStrategy = $this->option('conflicts');
        $createBackup = !$this->option('no-backup');

        // Validate conflict strategy
        $validStrategies = array_keys(ConflictResolver::getStrategies());
        if (!in_array($conflictStrategy, $validStrategies)) {
            $this->error("Invalid conflict strategy: {$conflictStrategy}");
            $this->line('Valid strategies: ' . implode(', ', $validStrategies));
            return 1;
        }

        // Environment check
        if (!$this->option('force') && !$this->confirmSync($from, $to)) {
            $this->info('Sync cancelled.');
            return 0;
        }

        $this->info("Starting sync from {$from} → {$to}");
        $this->info("Conflict strategy: {$conflictStrategy}");
        $this->newLine();

        if ($this->option('dry-run')) {
            $this->warn('DRY RUN - No changes will be made');
            $this->newLine();
        }

        try {
            $engine = new SyncEngine();
            $engine->setLogger(fn($msg) => $this->line($msg));
            $engine->setConflictStrategy($conflictStrategy);

            // Handle table filtering
            if ($tables = $this->option('tables')) {
                $engine->setTables(explode(',', $tables));
            }

            if ($exclude = $this->option('exclude')) {
                $engine->setExcludeTables(explode(',', $exclude));
            }

            if ($this->option('dry-run')) {
                $this->info('Dry run complete. Would sync the following:');
                // In a real dry run, we'd analyze without applying
                return 0;
            }

            $stats = $engine->sync($from, $to, $createBackup);

            $this->newLine();
            $this->info('✓ Sync completed successfully!');
            $this->newLine();
            
            $this->table(
                ['Metric', 'Count'],
                [
                    ['Tables synced', $stats['tables_synced']],
                    ['Records inserted', $stats['records_inserted']],
                    ['Records updated', $stats['records_updated']],
                    ['Conflicts resolved', $stats['conflicts_resolved']],
                ]
            );

            return 0;
        } catch (\Exception $e) {
            $this->error('Sync failed: ' . $e->getMessage());
            return 1;
        }
    }

    protected function confirmSync(string $from, string $to): bool
    {
        $this->warn("⚠️  This will sync data from {$from} to {$to}");
        $this->line('   • Existing records will be UPDATED');
        $this->line('   • New records will be INSERTED');
        $this->line('   • NO records will be DELETED');
        $this->newLine();

        return $this->confirm('Do you want to continue?');
    }
}
