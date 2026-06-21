<?php

namespace BanditConsult\DbSync\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use ZipArchive;

class DbSyncController extends Controller
{
    protected array $excludeTables = [
        'migrations', 'sessions', 'cache', 'cache_locks', 'jobs', 'job_batches',
        'failed_jobs', 'password_resets', 'password_reset_tokens',
        'personal_access_tokens', 'db_sync_backups', 'db_sync_logs', 'db_sync_tracking',
    ];

    public function index()
    {
        $backupPath = config('db-sync.backup_path', storage_path('db-backups'));
        $files = glob($backupPath . '/*.zip') ?: [];

        $knownPrefixes = ['pre-sync-from-production', 'pre-sync-to-production', 'production', 'local'];

        $backups = array_map(function ($file) use ($knownPrefixes) {
            $filename = basename($file);
            $bytes = filesize($file);
            $units = ['B', 'KB', 'MB', 'GB'];
            $i = 0;
            while ($bytes >= 1024 && $i < count($units) - 1) {
                $bytes /= 1024;
                $i++;
            }

            $env = 'unknown';
            foreach ($knownPrefixes as $prefix) {
                if (str_starts_with($filename, $prefix . '-')) {
                    $env = $prefix;
                    break;
                }
            }

            return [
                'path'        => $file,
                'filename'    => $filename,
                'size'        => round($bytes, 2) . ' ' . $units[$i],
                'created_at'  => date('Y-m-d H:i:s', filemtime($file)),
                'environment' => $env,
            ];
        }, $files);

        usort($backups, fn ($a, $b) => filemtime($b['path']) - filemtime($a['path']));

        return view('db-sync::index', compact('backups'));
    }

    public function backup(Request $request)
    {
        $environment = $request->input('environment', 'local');
        $flag = $environment === 'production' ? '--production' : '--local';

        try {
            $exitCode = Artisan::call('db:backup', [$flag => true]);

            $msg = $exitCode === 0
                ? ucfirst($environment) . ' backup created successfully.'
                : 'Backup failed. Check logs for details.';

            return back()->with($exitCode === 0 ? 'success' : 'error', $msg);
        } catch (\Exception $e) {
            return back()->with('error', 'Backup failed: ' . $e->getMessage());
        }
    }

    public function restore(Request $request)
    {
        $filename = $request->input('filename');
        $env = str_starts_with($filename, 'production-') ? 'production' : 'local';

        try {
            $exitCode = Artisan::call('db:restore', [
                "--{$env}" => true,
                '--backup' => $filename,
                '--force'  => true,
            ]);

            $msg = $exitCode === 0
                ? "Database restored from {$filename}."
                : 'Restore failed. Check logs for details.';

            return back()->with($exitCode === 0 ? 'success' : 'error', $msg);
        } catch (\Exception $e) {
            return back()->with('error', 'Restore failed: ' . $e->getMessage());
        }
    }

    public function delete(Request $request)
    {
        $filename = $request->input('filename');
        $backupPath = config('db-sync.backup_path', storage_path('db-backups'));
        $fullPath = $backupPath . '/' . basename($filename);

        if (!file_exists($fullPath)) {
            return back()->with('error', "File not found: {$filename}");
        }

        unlink($fullPath);

        return back()->with('success', "Deleted {$filename}.");
    }

    public function previewSync()
    {
        $backupPath = config('db-sync.backup_path', storage_path('db-backups'));
        $files = glob($backupPath . '/production-*.zip') ?: [];

        if (empty($files)) {
            return redirect()->route('db-sync.index')
                ->with('error', 'No production backup found. Run "Backup Production" first.');
        }

        usort($files, fn ($a, $b) => filemtime($b) - filemtime($a));
        $backupFile = $files[0];
        $filename   = basename($backupFile);

        $dbConfig    = config('database.connections.' . config('database.default'));
        $mainDb      = $dbConfig['database'];
        $tempDb      = $mainDb . '_sync_preview_' . time();
        $tempDir     = storage_path('db-backups/preview-' . time());

        try {
            mkdir($tempDir, 0755, true);

            $zip = new ZipArchive();
            if ($zip->open($backupFile) !== true) {
                throw new \Exception('Could not open backup archive.');
            }
            $zip->extractTo($tempDir);
            $zip->close();

            $sqlFile = $this->findSqlFile($tempDir);
            if (!$sqlFile) {
                throw new \Exception('No SQL file found in backup.');
            }

            DB::statement("CREATE DATABASE `{$tempDb}`");
            $this->importSql($dbConfig, $tempDb, $sqlFile);

            $diff         = $this->computeDiff($tempDb, $mainDb);
            $totalInsert  = array_sum(array_column($diff, 'to_insert'));
            $totalUpdate  = array_sum(array_column($diff, 'to_update'));

            return view('db-sync::sync-preview', compact('diff', 'filename', 'totalInsert', 'totalUpdate'));

        } catch (\Exception $e) {
            return redirect()->route('db-sync.index')
                ->with('error', 'Preview failed: ' . $e->getMessage());
        } finally {
            try { DB::statement("DROP DATABASE IF EXISTS `{$tempDb}`"); } catch (\Exception $e) {}
            $this->deleteDirectory($tempDir);
        }
    }

    public function previewSyncToProduction()
    {
        $backupPath = config('db-sync.backup_path', storage_path('db-backups'));

        // We need a recent production backup to know what's currently in production
        $prodFiles = glob($backupPath . '/production-*.zip') ?: [];
        if (empty($prodFiles)) {
            return redirect()->route('db-sync.index')
                ->with('error', 'No production backup found. Run "Backup Production" first so we can diff against it.');
        }
        usort($prodFiles, fn ($a, $b) => filemtime($b) - filemtime($a));
        $prodBackup  = $prodFiles[0];
        $filename    = basename($prodBackup);

        $dbConfig = config('database.connections.' . config('database.default'));
        $localDb  = $dbConfig['database'];

        // Two temp DBs: one for production snapshot, one for local snapshot
        $tempProdDb = $localDb . '_prod_snap_' . time();
        $tempDir    = storage_path('db-backups/preview-to-prod-' . time());

        try {
            mkdir($tempDir, 0755, true);

            // Extract and import the production backup into a temp DB
            $zip = new ZipArchive();
            if ($zip->open($prodBackup) !== true) {
                throw new \Exception('Could not open production backup archive.');
            }
            $zip->extractTo($tempDir);
            $zip->close();

            $sqlFile = $this->findSqlFile($tempDir);
            if (!$sqlFile) {
                throw new \Exception('No SQL file found in production backup.');
            }

            DB::statement("CREATE DATABASE `{$tempProdDb}`");
            $this->importSql($dbConfig, $tempProdDb, $sqlFile);

            // Diff: local (source) vs production snapshot (target)
            // What's in local that differs from production → what would change in prod
            $diff        = $this->computeDiff($localDb, $tempProdDb);
            $totalInsert = array_sum(array_column($diff, 'to_insert'));
            $totalUpdate = array_sum(array_column($diff, 'to_update'));
            $direction   = 'to-production';

            return view('db-sync::sync-preview', compact('diff', 'filename', 'totalInsert', 'totalUpdate', 'direction'));

        } catch (\Exception $e) {
            return redirect()->route('db-sync.index')
                ->with('error', 'Preview failed: ' . $e->getMessage());
        } finally {
            try { DB::statement("DROP DATABASE IF EXISTS `{$tempProdDb}`"); } catch (\Exception $e) {}
            $this->deleteDirectory($tempDir);
        }
    }

    public function sync(Request $request)
    {
        $environment = $request->input('environment', 'production');
        $target      = $request->input('target');

        if ($target === 'production') {
            return $this->applySyncToProduction();
        }

        try {
            $exitCode = Artisan::call('db:sync', ['--from' => $environment, '--force' => true]);

            if ($exitCode === 0) {
                $this->deletePreSyncBackups();
                return redirect()->route('db-sync.index')
                    ->with('success', "Synced from latest {$environment} backup.");
            }

            return redirect()->route('db-sync.index')->with('error', 'Sync failed. Check logs for details.');
        } catch (\Exception $e) {
            return redirect()->route('db-sync.index')
                ->with('error', 'Sync failed: ' . $e->getMessage());
        }
    }

    private function applySyncToProduction(): \Illuminate\Http\RedirectResponse
    {
        set_time_limit(600);

        try {
            $backupManager = new \BanditConsult\DbSync\Services\BackupManager();
            $backupManager->setLogger(fn ($msg) => \Illuminate\Support\Facades\Log::info('[db-sync] ' . $msg));

            // Dump local DB and label it as pre-sync-to-production (serves as the push payload)
            $pushFile = $backupManager->backup('local', 'pre-sync-to-production');

            // Import that dump into production via SSH tunnel
            $backupManager->restoreToProduction($pushFile);

            $this->deletePreSyncBackups();

            return redirect()->route('db-sync.index')
                ->with('success', 'Local database pushed to production successfully.');
        } catch (\Exception $e) {
            return redirect()->route('db-sync.index')
                ->with('error', 'Push to production failed: ' . $e->getMessage());
        }
    }

    // -------------------------------------------------------------------------
    // Private helpers
    // -------------------------------------------------------------------------

    private function computeDiff(string $tempDb, string $mainDb): array
    {
        $limit  = 15;
        $tables = DB::select(
            'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = ?',
            [$tempDb]
        );

        $diff = [];

        foreach ($tables as $row) {
            $table = $row->TABLE_NAME;

            if (in_array($table, $this->excludeTables)) {
                continue;
            }

            $exists = DB::selectOne(
                'SELECT COUNT(*) as cnt FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?',
                [$mainDb, $table]
            );
            if (!$exists || !$exists->cnt) {
                continue;
            }

            $pkRow = DB::selectOne(
                "SELECT COLUMN_NAME FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_KEY = 'PRI'
                 LIMIT 1",
                [$mainDb, $table]
            );
            if (!$pkRow) {
                continue;
            }
            $pk = $pkRow->COLUMN_NAME;

            $backupCount = DB::selectOne("SELECT COUNT(*) as cnt FROM `{$tempDb}`.`{$table}`")->cnt;
            $localCount  = DB::selectOne("SELECT COUNT(*) as cnt FROM `{$mainDb}`.`{$table}`")->cnt;

            $toInsert = DB::selectOne(
                "SELECT COUNT(*) as cnt FROM `{$tempDb}`.`{$table}` t
                 WHERE NOT EXISTS (SELECT 1 FROM `{$mainDb}`.`{$table}` m WHERE m.`{$pk}` = t.`{$pk}`)"
            )->cnt;

            $hasUpdatedAt = DB::selectOne(
                'SELECT COUNT(*) as cnt FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?',
                [$mainDb, $table, 'updated_at']
            )->cnt;

            if ($hasUpdatedAt) {
                $toUpdate = DB::selectOne(
                    "SELECT COUNT(*) as cnt FROM `{$tempDb}`.`{$table}` t
                     INNER JOIN `{$mainDb}`.`{$table}` m ON m.`{$pk}` = t.`{$pk}`
                     WHERE t.updated_at > m.updated_at"
                )->cnt;
            } else {
                $toUpdate = DB::selectOne(
                    "SELECT COUNT(*) as cnt FROM `{$tempDb}`.`{$table}` t
                     WHERE EXISTS (SELECT 1 FROM `{$mainDb}`.`{$table}` m WHERE m.`{$pk}` = t.`{$pk}`)"
                )->cnt;
            }

            if ($toInsert === 0 && $toUpdate === 0) {
                continue;
            }

            // Sample inserts — first N rows that will be new
            $sampleInserts = [];
            if ($toInsert > 0) {
                $rows = DB::select(
                    "SELECT t.* FROM `{$tempDb}`.`{$table}` t
                     WHERE NOT EXISTS (SELECT 1 FROM `{$mainDb}`.`{$table}` m WHERE m.`{$pk}` = t.`{$pk}`)
                     LIMIT {$limit}"
                );
                $sampleInserts = array_map(fn ($r) => (array) $r, $rows);
            }

            // Sample updates — first N rows where backup differs, showing only changed fields
            $sampleUpdates = [];
            if ($toUpdate > 0) {
                if ($hasUpdatedAt) {
                    $pkRows = DB::select(
                        "SELECT t.`{$pk}` FROM `{$tempDb}`.`{$table}` t
                         INNER JOIN `{$mainDb}`.`{$table}` m ON m.`{$pk}` = t.`{$pk}`
                         WHERE t.updated_at > m.updated_at
                         LIMIT {$limit}"
                    );
                } else {
                    $pkRows = DB::select(
                        "SELECT t.`{$pk}` FROM `{$tempDb}`.`{$table}` t
                         WHERE EXISTS (SELECT 1 FROM `{$mainDb}`.`{$table}` m WHERE m.`{$pk}` = t.`{$pk}`)
                         LIMIT {$limit}"
                    );
                }

                foreach ($pkRows as $pkRow2) {
                    $pkValue   = $pkRow2->{$pk};
                    $newRow    = (array) DB::selectOne("SELECT * FROM `{$tempDb}`.`{$table}` WHERE `{$pk}` = ?", [$pkValue]);
                    $oldRow    = (array) DB::selectOne("SELECT * FROM `{$mainDb}`.`{$table}` WHERE `{$pk}` = ?", [$pkValue]);
                    $changes   = [];

                    foreach ($newRow as $field => $newVal) {
                        $oldVal = $oldRow[$field] ?? null;
                        if ((string) $oldVal !== (string) $newVal) {
                            $changes[$field] = ['old' => $oldVal, 'new' => $newVal];
                        }
                    }

                    if (!empty($changes)) {
                        $sampleUpdates[] = ['pk_value' => $pkValue, 'changes' => $changes];
                    }
                }
            }

            $diff[] = [
                'table'          => $table,
                'backup_count'   => $backupCount,
                'local_count'    => $localCount,
                'to_insert'      => $toInsert,
                'to_update'      => $toUpdate,
                'sample_inserts' => $sampleInserts,
                'sample_updates' => $sampleUpdates,
                'limit'          => $limit,
            ];
        }

        return $diff;
    }

    private function importSql(array $config, string $database, string $sqlFile): void
    {
        $sql = file_get_contents($sqlFile);
        $sql = preg_replace('/^mysqldump:.*$/mi', '', $sql);
        $sql = preg_replace('/^USE\s+`?[^`;]+`?;?\s*$/mi', '', $sql);
        $sql = preg_replace('/^CREATE DATABASE.*$/mi', '', $sql);

        $modified = $sqlFile . '.tmp';
        file_put_contents($modified, $sql);

        $binary = escapeshellarg(config('db-sync.mysqldump_path', 'mysql'));
        // Use mysql binary (not mysqldump) - derive from the same path
        $mysqlBin = str_replace('mysqldump', 'mysql', config('db-sync.mysqldump_path', 'mysql'));

        $command = sprintf(
            'MYSQL_PWD=%s %s --host=%s --port=%s --user=%s %s < %s 2>&1',
            escapeshellarg($config['password'] ?? ''),
            escapeshellarg($mysqlBin),
            escapeshellarg($config['host']),
            escapeshellarg($config['port'] ?? 3306),
            escapeshellarg($config['username']),
            escapeshellarg($database),
            escapeshellarg($modified)
        );

        exec($command, $output, $exitCode);
        @unlink($modified);

        if ($exitCode !== 0) {
            $errors = array_filter($output, fn ($l) => !str_contains($l, 'Using a password'));
            if (!empty($errors)) {
                throw new \Exception('SQL import failed: ' . implode("\n", $errors));
            }
        }
    }

    private function findSqlFile(string $dir): ?string
    {
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir));
        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'sql') {
                return $file->getPathname();
            }
        }
        return null;
    }

    private function deletePreSyncBackups(): void
    {
        $backupPath = config('db-sync.backup_path', storage_path('db-backups'));
        $patterns = [
            '/pre-sync-from-production-*.zip',
            '/pre-sync-to-production-*.zip',
            '/*local-pre-sync*.zip', // backward compat with old naming
        ];
        foreach ($patterns as $pattern) {
            foreach (glob($backupPath . $pattern) ?: [] as $file) {
                @unlink($file);
            }
        }
    }

    private function deleteDirectory(string $dir): void
    {
        if (!is_dir($dir)) return;
        foreach (array_diff(scandir($dir), ['.', '..']) as $file) {
            $path = $dir . '/' . $file;
            is_dir($path) ? $this->deleteDirectory($path) : unlink($path);
        }
        rmdir($dir);
    }
}
