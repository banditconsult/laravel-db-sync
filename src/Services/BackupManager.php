<?php

namespace BanditConsult\DbSync\Services;

use BanditConsult\DbSync\Models\DbSyncBackups;
use BanditConsult\DbSync\Traits\UsesSSHTunnel;
use Illuminate\Support\Facades\DB;
use ZipArchive;

class BackupManager
{
    use UsesSSHTunnel;

    protected string $backupPath;
    protected $logger = null;

    public function __construct()
    {
        $this->backupPath = config('db-sync.backup_path', storage_path('db-backups'));
        
        if (!is_dir($this->backupPath)) {
            mkdir($this->backupPath, 0755, true);
        }
    }

    /**
     * Set a logger callback for output.
     */
    public function setLogger(callable $logger): self
    {
        $this->logger = $logger;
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
     * Create a backup of the specified connection.
     */
    public function backup(string $connection = 'local', string $environment = null): string
    {
        $environment = $environment ?? $this->detectEnvironment();
        
        $this->log("Creating {$environment} database backup...");

        if ($connection === 'production' || $environment === 'production') {
            return $this->backupProduction($environment);
        }

        return $this->backupLocal($environment);
    }

    /**
     * Backup the local database.
     */
    protected function backupLocal(string $environment): string
    {
        $config = config('database.connections.' . config('database.default'));
        
        return $this->dumpDatabase($config, $environment);
    }

    /**
     * Backup the production database via SSH tunnel.
     */
    protected function backupProduction(string $environment): string
    {
        $tunnelPort = null;

        try {
            if ($this->sshEnabled()) {
                $this->log('Establishing SSH tunnel...');
                $tunnelPort = $this->createSSHTunnel();
                $this->log('SSH tunnel established on port ' . $tunnelPort);
            }

            $config = $this->getProductionDbConfig($tunnelPort);
            
            return $this->dumpDatabase($config, $environment);
        } finally {
            $this->closeSSHTunnel();
        }
    }

    /**
     * Dump a database to a backup file.
     */
    protected function dumpDatabase(array $config, string $environment): string
    {
        $this->log('Dumping database...');

        $tempDir = $this->backupPath . '/temp-' . time();
        if (!is_dir($tempDir)) {
            mkdir($tempDir, 0755, true);
        }

        $sqlFile = $tempDir . '/' . $config['database'] . '.sql';

        // Use MYSQL_PWD env var to avoid password warning
        $envPrefix = sprintf('MYSQL_PWD=%s ', escapeshellarg($config['password'] ?? ''));

        $binary = escapeshellarg(config('db-sync.mysqldump_path', 'mysqldump'));

        $command = sprintf(
            '%s%s --host=%s --port=%d --user=%s --single-transaction --routines --triggers %s 2>/dev/null',
            $envPrefix,
            $binary,
            escapeshellarg($config['host']),
            $config['port'],
            escapeshellarg($config['username']),
            escapeshellarg($config['database'])
        );

        $sqlContent = shell_exec($command);

        if (empty($sqlContent)) {
            $this->deleteDirectory($tempDir);
            throw new \Exception('Database dump failed or returned empty.');
        }

        file_put_contents($sqlFile, $sqlContent);

        $this->log('Database dumped: ' . $this->formatBytes(filesize($sqlFile)));

        // Create zip archive
        $timestamp = date('Y-m-d-H-i-s');
        $filename = "{$environment}-{$timestamp}.zip";
        $zipPath = $this->backupPath . '/' . $filename;

        $zip = new ZipArchive;
        if ($zip->open($zipPath, ZipArchive::CREATE) !== true) {
            $this->deleteDirectory($tempDir);
            throw new \Exception('Could not create zip archive.');
        }

        $zip->addFile($sqlFile, 'db-dumps/' . basename($sqlFile));
        $zip->close();

        // Cleanup temp
        $this->deleteDirectory($tempDir);

        // Record backup in database
        DbSyncBackups::create([
            'connection' => $environment,
            'file_path' => $filename,
            'file_size' => filesize($zipPath),
            'tables' => json_encode(['all']),
            'type' => 'manual',
        ]);

        $this->log("Backup created: {$filename}");

        return $zipPath;
    }

    /**
     * Restore from a backup file.
     */
    public function restore(string $backupFile, string $connection = null): void
    {
        $this->log('Starting restore from: ' . basename($backupFile));

        $tempDir = $this->backupPath . '/restore-' . time();
        if (!is_dir($tempDir)) {
            mkdir($tempDir, 0755, true);
        }

        try {
            // Extract the zip
            $zip = new ZipArchive;
            if ($zip->open($backupFile) !== true) {
                throw new \Exception('Could not open backup archive.');
            }

            $zip->extractTo($tempDir);
            $zip->close();

            // Find the SQL file
            $sqlFile = $this->findSqlFile($tempDir);

            if (!$sqlFile) {
                throw new \Exception('No SQL dump file found in backup.');
            }

            $this->log('Found SQL file: ' . basename($sqlFile));

            // Restore the database
            $config = config('database.connections.' . ($connection ?? config('database.default')));
            $this->importDatabase($config, $sqlFile);

            $this->log('Database restored successfully!');
        } finally {
            $this->deleteDirectory($tempDir);
        }
    }

    /**
     * Import SQL file to database.
     */
    protected function importDatabase(array $config, string $sqlFile): void
    {
        // Clean SQL file (remove warnings, USE statements)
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
            escapeshellarg($config['database']),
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
     * Restore a backup file to the production database via SSH tunnel.
     */
    public function restoreToProduction(string $backupFile): void
    {
        $this->log('Starting restore to production from: ' . basename($backupFile));

        $tempDir = $this->backupPath . '/restore-to-prod-' . time();
        if (!is_dir($tempDir)) {
            mkdir($tempDir, 0755, true);
        }

        try {
            $zip = new ZipArchive;
            if ($zip->open($backupFile) !== true) {
                throw new \Exception('Could not open backup archive.');
            }
            $zip->extractTo($tempDir);
            $zip->close();

            $sqlFile = $this->findSqlFile($tempDir);
            if (!$sqlFile) {
                throw new \Exception('No SQL dump file found in backup.');
            }

            $this->log('Found SQL file: ' . basename($sqlFile));

            $tunnelPort = null;
            if ($this->sshEnabled()) {
                $this->log('Establishing SSH tunnel to production...');
                $tunnelPort = $this->createSSHTunnel();
                $this->log('SSH tunnel established on port ' . $tunnelPort);
            }

            $prodConfig = $this->getProductionDbConfig($tunnelPort);
            $this->importDatabase($prodConfig, $sqlFile);

            $this->log('Production database restored successfully!');
        } finally {
            $this->closeSSHTunnel();
            $this->deleteDirectory($tempDir);
        }
    }

    /**
     * Get available backups filtered by environment.
     */
    public function getBackups(?string $environment = null): array
    {
        $files = glob($this->backupPath . '/*.zip');
        
        $backups = [];
        foreach ($files as $file) {
            $filename = basename($file);
            
            // Filter by environment if specified
            if ($environment && !str_starts_with($filename, $environment . '-')) {
                continue;
            }

            $backups[] = [
                'path' => $file,
                'filename' => $filename,
                'size' => filesize($file),
                'size_human' => $this->formatBytes(filesize($file)),
                'created_at' => date('Y-m-d H:i:s', filemtime($file)),
                'environment' => explode('-', $filename)[0],
            ];
        }

        // Sort by date (newest first)
        usort($backups, fn($a, $b) => filemtime($b['path']) - filemtime($a['path']));

        return $backups;
    }

    /**
     * Cleanup old backups.
     */
    public function cleanup(int $days = null): int
    {
        $days = $days ?? config('db-sync.backup_retention_days', 7);
        $cutoff = time() - ($days * 24 * 60 * 60);

        $files = glob($this->backupPath . '/*.zip');
        $deleted = 0;

        foreach ($files as $file) {
            if (filemtime($file) < $cutoff) {
                unlink($file);
                $deleted++;
            }
        }

        // Clean up database records
        DbSyncBackups::where('created_at', '<', now()->subDays($days))->delete();

        $this->log("Cleaned up {$deleted} old backup(s).");

        return $deleted;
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
     * Detect current environment.
     */
    protected function detectEnvironment(): string
    {
        $appEnv = config('app.env');
        return $appEnv === 'production' ? 'production' : 'local';
    }

    /**
     * Format bytes to human readable format.
     */
    protected function formatBytes(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB'];
        $i = 0;

        while ($bytes >= 1024 && $i < count($units) - 1) {
            $bytes /= 1024;
            $i++;
        }

        return round($bytes, 2) . ' ' . $units[$i];
    }
}
