<?php

namespace BanditConsult\DbSync\Services;

use BanditConsult\DbSync\Models\DbSyncTracking;
use BanditConsult\DbSync\Traits\UsesSSHTunnel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ZipArchive;

class SyncEngine
{
    use UsesSSHTunnel;

    protected BackupManager $backupManager;
    protected ConflictResolver $conflictResolver;
    protected $logger = null;

    protected array $excludeTables = [];
    protected array $includeTables = [];
    protected array $userIdMapping = [];
    protected array $stats = [
        'tables_synced' => 0,
        'records_inserted' => 0,
        'records_updated' => 0,
        'conflicts_resolved' => 0,
    ];

    public function __construct(
        BackupManager $backupManager = null,
        ConflictResolver $conflictResolver = null
    ) {
        $this->backupManager = $backupManager ?? new BackupManager();
        $this->conflictResolver = $conflictResolver ?? new ConflictResolver();
        $this->excludeTables = config('db-sync.tables.exclude', []);
        $this->includeTables = config('db-sync.tables.include', []);
    }

    /**
     * Set a logger callback for output.
     */
    public function setLogger(callable $logger): self
    {
        $this->logger = $logger;
        $this->backupManager->setLogger($logger);
        return $this;
    }

    /**
     * Log a message.
     */
    protected function log(string $message): void
    {
        if ($this->logger) {
            ($this->logger)($message);
        }
    }

    /**
     * Set conflict resolution strategy.
     */
    public function setConflictStrategy(string $strategy): self
    {
        $this->conflictResolver->setStrategy($strategy);
        return $this;
    }

    /**
     * Set tables to include.
     */
    public function setTables(array $tables): self
    {
        $this->includeTables = $tables;
        return $this;
    }

    /**
     * Set tables to exclude.
     */
    public function setExcludeTables(array $tables): self
    {
        $this->excludeTables = array_merge($this->excludeTables, $tables);
        return $this;
    }

    /**
     * Sync from source to target using merge mode (update/insert, never delete).
     */
    public function sync(
        string $sourceConnection = 'production',
        string $targetConnection = null,
        bool $createBackup = true
    ): array {
        $this->stats = [
            'tables_synced' => 0,
            'records_inserted' => 0,
            'records_updated' => 0,
            'conflicts_resolved' => 0,
        ];

        $targetConnection = $targetConnection ?? config('database.default');

        $this->log("Starting sync from {$sourceConnection} to {$targetConnection}...");

        // Create backup before sync if enabled
        if ($createBackup && config('db-sync.backup_before_sync', true)) {
            $this->log('Creating backup before sync...');
            $this->backupManager->backup($targetConnection, 'pre-sync-from-production');
        }

        // If syncing from production, use backup file approach
        if ($sourceConnection === 'production') {
            return $this->syncFromProduction($targetConnection);
        }

        // Direct database-to-database sync
        return $this->syncDirect($sourceConnection, $targetConnection);
    }

    /**
     * Sync from production using backup file and merge logic.
     */
    protected function syncFromProduction(string $targetConnection): array
    {
        $this->log('Fetching production backup...');
        
        // Create a fresh production backup
        $backupFile = $this->backupManager->backup('production', 'production');
        
        $this->log('Importing and merging data...');
        
        return $this->syncFromBackupFile($backupFile, $targetConnection);
    }

    /**
     * Sync from a backup file using merge mode.
     */
    public function syncFromBackupFile(string $backupFile, string $targetConnection = null): array
    {
        $targetConnection = $targetConnection ?? config('database.default');
        $targetConfig = config('database.connections.' . $targetConnection);
        $tempDatabase = $targetConfig['database'] . '_temp_sync';
        $mainDatabase = $targetConfig['database'];

        $tempDir = config('db-sync.backup_path', storage_path('db-backups')) . '/sync-' . time();
        if (!is_dir($tempDir)) {
            mkdir($tempDir, 0755, true);
        }

        try {
            // Extract backup
            $zip = new ZipArchive;
            if ($zip->open($backupFile) !== true) {
                throw new \Exception('Could not open backup archive.');
            }
            $zip->extractTo($tempDir);
            $zip->close();

            // Find SQL file
            $sqlFile = $this->findSqlFile($tempDir);
            if (!$sqlFile) {
                throw new \Exception('No SQL dump file found in backup.');
            }

            // Create temp database
            $this->log('Creating temporary database...');
            DB::statement("DROP DATABASE IF EXISTS `{$tempDatabase}`");
            DB::statement("CREATE DATABASE `{$tempDatabase}`");

            // Import SQL to temp database
            $this->log('Importing backup to temporary database...');
            $this->importToDatabase($targetConfig, $tempDatabase, $sqlFile);

            // Build user ID mapping by email
            $this->log('Building user mapping by email...');
            $this->buildUserIdMapping($tempDatabase, $mainDatabase);
            $this->log('Mapped ' . count($this->userIdMapping) . ' users by email.');

            // Get tables from temp database
            $tables = DB::select("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = ?", [$tempDatabase]);

            // Define table sync order
            $priorityTables = ['users', 'movies'];
            $tablesWithUserFk = $this->getTablesWithUserForeignKey($mainDatabase);

            $this->log('Merging tables...');

            // Sync priority tables first
            foreach ($priorityTables as $tableName) {
                if ($this->shouldSyncTable($tableName) && Schema::hasTable($tableName)) {
                    $this->mergeTable($tempDatabase, $mainDatabase, $tableName);
                }
            }

            // Sync tables with user foreign keys (with remapping)
            foreach ($tablesWithUserFk as $tableName) {
                if ($this->shouldSyncTable($tableName) && Schema::hasTable($tableName)) {
                    $this->mergeTableWithUserMapping($tempDatabase, $mainDatabase, $tableName);
                }
            }

            // Sync remaining tables
            foreach ($tables as $table) {
                $tableName = $table->TABLE_NAME;

                if (!$this->shouldSyncTable($tableName)) {
                    continue;
                }

                if (in_array($tableName, $priorityTables) || in_array($tableName, $tablesWithUserFk)) {
                    continue; // Already processed
                }

                if (!Schema::hasTable($tableName)) {
                    continue;
                }

                $this->mergeTable($tempDatabase, $mainDatabase, $tableName);
            }

            $this->log('Sync completed successfully!');

            return $this->stats;
        } finally {
            // Cleanup
            DB::statement("DROP DATABASE IF EXISTS `{$tempDatabase}`");
            $this->deleteDirectory($tempDir);
            $this->log('Cleanup completed.');
        }
    }

    /**
     * Direct database-to-database sync.
     */
    protected function syncDirect(string $sourceConnection, string $targetConnection): array
    {
        // Get tables from source
        $tables = Schema::connection($sourceConnection)->getTableListing();

        foreach ($tables as $tableName) {
            if (!$this->shouldSyncTable($tableName)) {
                continue;
            }

            if (!Schema::connection($targetConnection)->hasTable($tableName)) {
                continue;
            }

            $this->syncTableDirect($sourceConnection, $targetConnection, $tableName);
        }

        return $this->stats;
    }

    /**
     * Sync a single table directly between connections.
     */
    protected function syncTableDirect(string $sourceConn, string $targetConn, string $table): void
    {
        $primaryKey = $this->getPrimaryKey($table, $targetConn);
        if (!$primaryKey) {
            return;
        }

        $chunkSize = config('db-sync.chunk_size', 1000);

        DB::connection($sourceConn)->table($table)->orderBy($primaryKey)->chunk($chunkSize, function ($records) use ($targetConn, $table, $primaryKey) {
            foreach ($records as $record) {
                $data = (array) $record;
                $id = $data[$primaryKey] ?? null;

                if (!$id) {
                    continue;
                }

                $existing = DB::connection($targetConn)->table($table)->where($primaryKey, $id)->first();

                if ($existing) {
                    // Check for conflict and resolve
                    $existingData = (array) $existing;
                    
                    if ($this->conflictResolver->hasConflict($data, $existingData)) {
                        $data = $this->conflictResolver->resolve($data, $existingData, 'source', 'target');
                        $this->stats['conflicts_resolved']++;
                    }

                    DB::connection($targetConn)->table($table)->where($primaryKey, $id)->update($data);
                    $this->stats['records_updated']++;
                } else {
                    DB::connection($targetConn)->table($table)->insert($data);
                    $this->stats['records_inserted']++;
                }
            }
        });

        $this->stats['tables_synced']++;
    }

    /**
     * Merge a table from temp to main database using INSERT ... ON DUPLICATE KEY UPDATE.
     */
    protected function mergeTable(string $tempDb, string $mainDb, string $table): void
    {
        $primaryKey = $this->getPrimaryKeyFromSchema($mainDb, $table);

        if (!$primaryKey) {
            return;
        }

        $columns = DB::select(
            "SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?",
            [$mainDb, $table]
        );
        $columnNames = array_map(fn($col) => $col->COLUMN_NAME, $columns);

        if (empty($columnNames)) {
            return;
        }

        $columnList = implode(', ', array_map(fn($c) => "`{$c}`", $columnNames));
        $updateList = implode(', ', array_map(
            fn($c) => "`{$c}` = VALUES(`{$c}`)",
            array_filter($columnNames, fn($c) => $c !== $primaryKey)
        ));

        if (empty($updateList)) {
            return;
        }

        $sql = "INSERT INTO `{$mainDb}`.`{$table}` ({$columnList})
                SELECT {$columnList} FROM `{$tempDb}`.`{$table}`
                ON DUPLICATE KEY UPDATE {$updateList}";

        DB::statement($sql);
        $this->stats['tables_synced']++;
    }

    /**
     * Merge a table with user_id remapping.
     */
    protected function mergeTableWithUserMapping(string $tempDb, string $mainDb, string $table): void
    {
        $records = DB::select("SELECT * FROM `{$tempDb}`.`{$table}`");

        foreach ($records as $record) {
            $data = (array) $record;

            // Remap user_id if present and mapping exists
            if (isset($data['user_id']) && isset($this->userIdMapping[$data['user_id']])) {
                $data['user_id'] = $this->userIdMapping[$data['user_id']];
            } elseif (isset($data['user_id'])) {
                // Skip records for users that don't exist locally
                continue;
            }

            // Determine unique key for upsert
            $uniqueKeys = $this->getUniqueKeysForPivot($table, $data);
            
            if ($uniqueKeys) {
                $exists = DB::table($table)->where($uniqueKeys)->first();

                unset($data['id']); // Let it auto-generate

                if ($exists) {
                    DB::table($table)->where('id', $exists->id)->update($data);
                    $this->stats['records_updated']++;
                } else {
                    DB::table($table)->insert($data);
                    $this->stats['records_inserted']++;
                }
            }
        }

        $this->stats['tables_synced']++;
    }

    /**
     * Build user ID mapping by email.
     */
    protected function buildUserIdMapping(string $tempDb, string $mainDb): void
    {
        $this->userIdMapping = [];

        $prodUsers = DB::select("SELECT id, email FROM `{$tempDb}`.`users`");

        foreach ($prodUsers as $prodUser) {
            $localUser = DB::selectOne(
                "SELECT id FROM `{$mainDb}`.`users` WHERE email = ?",
                [$prodUser->email]
            );

            if ($localUser) {
                $this->userIdMapping[$prodUser->id] = $localUser->id;
            }
        }
    }

    /**
     * Get tables that have a user_id foreign key.
     */
    protected function getTablesWithUserForeignKey(string $database): array
    {
        $tables = DB::select(
            "SELECT DISTINCT TABLE_NAME FROM information_schema.COLUMNS 
             WHERE TABLE_SCHEMA = ? AND COLUMN_NAME = 'user_id'",
            [$database]
        );

        return array_map(fn($t) => $t->TABLE_NAME, $tables);
    }

    /**
     * Get unique keys for pivot table upsert.
     */
    protected function getUniqueKeysForPivot(string $table, array $data): ?array
    {
        // Common pivot table patterns
        $patterns = [
            'movie_user' => ['movie_id', 'user_id'],
            'role_user' => ['role_id', 'user_id'],
            'permission_user' => ['permission_id', 'user_id'],
        ];

        if (isset($patterns[$table])) {
            $keys = [];
            foreach ($patterns[$table] as $key) {
                if (isset($data[$key])) {
                    $keys[$key] = $data[$key];
                }
            }
            return count($keys) === count($patterns[$table]) ? $keys : null;
        }

        // Generic pattern: look for *_id columns
        $keys = [];
        foreach ($data as $key => $value) {
            if (str_ends_with($key, '_id') && $key !== 'id') {
                $keys[$key] = $value;
            }
        }

        return count($keys) >= 2 ? $keys : null;
    }

    /**
     * Check if a table should be synced.
     */
    protected function shouldSyncTable(string $table): bool
    {
        // If include list is specified, only sync those
        if (!empty($this->includeTables)) {
            return in_array($table, $this->includeTables);
        }

        // Otherwise, exclude the exclusion list
        return !in_array($table, $this->excludeTables);
    }

    /**
     * Get primary key for a table.
     */
    protected function getPrimaryKey(string $table, string $connection = null): ?string
    {
        $connection = $connection ?? config('database.default');
        $database = config("database.connections.{$connection}.database");

        return $this->getPrimaryKeyFromSchema($database, $table);
    }

    /**
     * Get primary key from schema.
     */
    protected function getPrimaryKeyFromSchema(string $database, string $table): ?string
    {
        $result = DB::select(
            "SELECT COLUMN_NAME FROM information_schema.COLUMNS 
             WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_KEY = 'PRI'",
            [$database, $table]
        );

        return $result[0]->COLUMN_NAME ?? null;
    }

    /**
     * Import SQL file to database.
     */
    protected function importToDatabase(array $config, string $database, string $sqlFile): void
    {
        // Clean SQL
        $sql = file_get_contents($sqlFile);
        $sql = preg_replace('/^mysqldump:.*$/mi', '', $sql);
        $sql = preg_replace('/^USE\s+`?[^`;]+`?;?\s*$/mi', '', $sql);
        $sql = preg_replace('/^CREATE DATABASE.*$/mi', '', $sql);

        $modifiedSqlFile = $sqlFile . '.modified';
        file_put_contents($modifiedSqlFile, $sql);

        $mysqlBin = escapeshellarg(str_replace('mysqldump', 'mysql', config('db-sync.mysqldump_path', 'mysql')));

        $command = sprintf(
            'MYSQL_PWD=%s %s --host=%s --port=%s --user=%s %s < %s 2>&1',
            escapeshellarg($config['password'] ?? ''),
            $mysqlBin,
            escapeshellarg($config['host']),
            escapeshellarg($config['port'] ?? 3306),
            escapeshellarg($config['username']),
            escapeshellarg($database),
            escapeshellarg($modifiedSqlFile)
        );

        exec($command, $output, $exitCode);

        @unlink($modifiedSqlFile);

        if ($exitCode !== 0) {
            $errors = array_filter($output, fn($line) => !str_contains($line, 'Using a password'));
            if (!empty($errors)) {
                throw new \Exception('Failed to import SQL: ' . implode("\n", $errors));
            }
        }
    }

    /**
     * Find SQL file in directory.
     */
    protected function findSqlFile(string $directory): ?string
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory)
        );

        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'sql') {
                return $file->getPathname();
            }
        }

        return null;
    }

    /**
     * Recursively delete a directory.
     */
    protected function deleteDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $files = array_diff(scandir($dir), ['.', '..']);

        foreach ($files as $file) {
            $path = $dir . '/' . $file;
            is_dir($path) ? $this->deleteDirectory($path) : unlink($path);
        }

        rmdir($dir);
    }

    /**
     * Get sync statistics.
     */
    public function getStats(): array
    {
        return $this->stats;
    }
}
