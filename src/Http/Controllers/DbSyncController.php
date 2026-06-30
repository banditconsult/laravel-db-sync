<?php

namespace BanditConsult\DbSync\Http\Controllers;

use BanditConsult\DbSync\Jobs\BackupJob;
use BanditConsult\DbSync\Jobs\RestoreJob;
use BanditConsult\DbSync\Jobs\RollbackJob;
use BanditConsult\DbSync\Jobs\SyncFromProductionJob;
use BanditConsult\DbSync\Jobs\SyncToProductionJob;
use BanditConsult\DbSync\Models\DbSyncBackups;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use ZipArchive;

class DbSyncController extends Controller
{
    protected array $excludeTables = [
        'migrations', 'sessions', 'cache', 'cache_locks', 'jobs', 'job_batches',
        'failed_jobs', 'password_resets', 'password_reset_tokens',
        'personal_access_tokens', 'db_sync_backups', 'db_sync_logs', 'db_sync_tracking',
    ];

    public function docs()
    {
        $readmePath = __DIR__ . '/../../../README.md';
        $markdown = file_exists($readmePath) ? file_get_contents($readmePath) : '# Documentation not found';

        return view('db-sync::docs', compact('markdown'));
    }

    public function index()
    {
        $backupPath = config('db-sync.backup_path', storage_path('db-backups'));
        $files = glob($backupPath . '/*.zip') ?: [];

        $knownPrefixes = ['pre-sync-from-production', 'pre-push-to-production', 'pre-sync-to-production', 'production', 'local'];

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
        $connection  = $environment === 'production' ? 'production' : 'local';

        BackupJob::dispatch(dbConnection: $connection, environment: $environment)
            ->onConnection($this->queueConnection())
            ->onQueue($this->queueName());

        $this->ensureWorkerRunning();

        return back()->with('success', ucfirst($environment) . ' backup queued — running in the background.');
    }

    public function restore(Request $request)
    {
        $filename   = $request->input('filename');
        $backupPath = config('db-sync.backup_path', storage_path('db-backups'));
        $fullPath   = $backupPath . '/' . basename($filename);

        if (!file_exists($fullPath)) {
            return back()->with('error', "File not found: {$filename}");
        }

        RestoreJob::dispatch($fullPath, $filename)
            ->onConnection($this->queueConnection())
            ->onQueue($this->queueName());

        $this->ensureWorkerRunning();

        return back()->with('success', "Restore of {$filename} queued — running in the background.");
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
        DbSyncBackups::where('file_path', basename($filename))->delete();

        $this->cleanupOrphanedTempDirs($backupPath);

        return back()->with('success', "Deleted {$filename}.");
    }

    private function cleanupOrphanedTempDirs(string $backupPath): void
    {
        $prefixes = ['temp-', 'preview-', 'restore-'];

        foreach (scandir($backupPath) as $entry) {
            if ($entry === '.' || $entry === '..') continue;
            $path = $backupPath . '/' . $entry;
            if (!is_dir($path)) continue;

            foreach ($prefixes as $prefix) {
                if (str_starts_with($entry, $prefix)) {
                    $this->deleteDirectory($path);
                    break;
                }
            }
        }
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
        $target = $request->input('target');

        if ($target === 'production') {
            SyncToProductionJob::dispatch()
                ->onConnection($this->queueConnection())
                ->onQueue($this->queueName());

            $this->ensureWorkerRunning();

            return redirect()->route('db-sync.index')
                ->with('success', 'Push to production queued — running in the background.');
        }

        SyncFromProductionJob::dispatch()
            ->onConnection($this->queueConnection())
            ->onQueue($this->queueName());

        $this->ensureWorkerRunning();

        return redirect()->route('db-sync.index')
            ->with('success', 'Sync from production queued — running in the background.');
    }

    public function rollback(Request $request): \Illuminate\Http\RedirectResponse
    {
        $filename   = basename($request->input('filename', ''));
        $backupPath = config('db-sync.backup_path', storage_path('db-backups'));
        $fullPath   = $backupPath . '/' . $filename;

        if (!$filename || !file_exists($fullPath)) {
            return redirect()->route('db-sync.index')->with('error', 'Rollback file not found.');
        }

        RollbackJob::dispatch($fullPath, $filename)
            ->onConnection($this->queueConnection())
            ->onQueue($this->queueName());

        $this->ensureWorkerRunning();

        return redirect()->route('db-sync.index')
            ->with('success', 'Rollback queued — running in the background.');
    }

    // -------------------------------------------------------------------------
    // Queue worker management
    // -------------------------------------------------------------------------

    public function queueStatus(): \Illuminate\Http\JsonResponse
    {
        try {
            return $this->resolveQueueStatus();
        } catch (\Throwable $e) {
            return response()->json([
                'running'     => $this->workerRunning(),
                'pending'     => 0,
                'processing'  => 0,
                'pendingJobs' => [],
                'failed'      => [],
                'activity'    => [],
                'error'       => $e->getMessage(),
            ]);
        }
    }

    private function resolveQueueStatus(): \Illuminate\Http\JsonResponse
    {
        $running = $this->workerRunning();
        $queue   = $this->queueName();

        $jobRows = DB::table('jobs')
            ->where('queue', $queue)
            ->orderBy('created_at')
            ->get(['id', 'payload', 'reserved_at', 'created_at']);

        $pending    = $jobRows->count();
        $processing = $jobRows->whereNotNull('reserved_at')->count();

        $pendingJobs = $jobRows->map(function ($job) {
            $payload = json_decode($job->payload, true);
            return [
                'id'         => $job->id,
                'job'        => class_basename($payload['displayName'] ?? 'Unknown'),
                'status'     => $job->reserved_at ? 'processing' : 'waiting',
                'created_at' => $job->created_at,
            ];
        })->values();

        $failedColumns = DB::getSchemaBuilder()->getColumnListing('failed_jobs');
        $idCol  = in_array('uuid', $failedColumns) ? 'uuid' : 'id';

        $failed = DB::table('failed_jobs')
            ->where('queue', $queue)
            ->orderByDesc('failed_at')
            ->limit(5)
            ->get([$idCol, 'payload', 'exception', 'failed_at'])
            ->map(function ($job) use ($idCol) {
                $payload = json_decode($job->payload, true);
                return [
                    'uuid'      => $job->$idCol,
                    'job'       => class_basename($payload['displayName'] ?? 'Unknown'),
                    'error'     => str($job->exception)->before("\n")->toString(),
                    'failed_at' => $job->failed_at,
                ];
            });

        return response()->json([
            'running'     => $running,
            'pending'     => $pending,
            'processing'  => $processing,
            'pendingJobs' => $pendingJobs,
            'failed'      => $failed,
            'activity'    => $this->recentWorkerActivity(),
        ]);
    }


    private function recentWorkerActivity(): array
    {
        $logFile = storage_path('logs/db-sync-worker.log');

        if (!file_exists($logFile) || filesize($logFile) === 0) {
            return [];
        }

        // Read last 100 lines efficiently
        $lines = array_reverse(array_slice(file($logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES), -100));

        $activity = [];
        $jobNames = [
            'BackupJob'              => 'Backup',
            'RestoreJob'             => 'Restore',
            'SyncFromProductionJob'  => 'Sync from Production',
            'SyncToProductionJob'    => 'Push to Production',
            'RollbackJob'            => 'Rollback',
        ];

        foreach ($lines as $line) {
            // Laravel queue worker output format:
            // "  2026-06-22 00:04:25 BanditConsult\DbSync\Jobs\BackupJob ... RUNNING"
            // "  2026-06-22 00:04:25 BanditConsult\DbSync\Jobs\BackupJob ... 499ms DONE"
            if (!preg_match('/(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})\s+\S+\\\\(\w+)\s+.*?\s+(RUNNING|DONE|FAIL(?:ED)?)/i', $line, $m)) {
                continue;
            }

            $activity[] = [
                'time'   => $m[1],
                'job'    => $jobNames[$m[2]] ?? $m[2],
                'status' => strtolower($m[3]) === 'running' ? 'running'
                          : (str_starts_with(strtolower($m[3]), 'fail') ? 'failed' : 'done'),
            ];

            if (count($activity) >= 8) {
                break;
            }
        }

        return $activity;
    }

    public function queueStart(): \Illuminate\Http\JsonResponse
    {
        if ($this->workerRunning()) {
            return response()->json(['message' => 'Worker is already running.']);
        }

        $this->spawnWorker(persistent: true);

        return response()->json(['message' => 'Worker started.']);
    }

    public function queueStop(): \Illuminate\Http\JsonResponse
    {
        $pidFile = $this->workerPidFile();

        if (!file_exists($pidFile)) {
            return response()->json(['message' => 'No worker running.']);
        }

        $pid = (int) file_get_contents($pidFile);

        if ($pid && function_exists('posix_kill')) {
            posix_kill($pid, SIGTERM);
        } else {
            exec("kill {$pid} 2>/dev/null");
        }

        @unlink($pidFile);
        @unlink($pidFile . '.persistent');

        return response()->json(['message' => 'Worker stopped.']);
    }

    public function queueClearLog(): \Illuminate\Http\JsonResponse
    {
        $logFile = storage_path('logs/db-sync-worker.log');
        if (file_exists($logFile)) {
            file_put_contents($logFile, '');
        }
        return response()->json(['message' => 'Log cleared.']);
    }

    public function queueClear(): \Illuminate\Http\JsonResponse
    {
        DB::table('jobs')->where('queue', $this->queueName())->whereNull('reserved_at')->delete();
        return response()->json(['message' => 'Queue cleared.']);
    }

    public function queueCancelJob(int $id): \Illuminate\Http\JsonResponse
    {
        DB::table('jobs')->where('id', $id)->where('queue', $this->queueName())->whereNull('reserved_at')->delete();
        return response()->json(['message' => 'Job cancelled.']);
    }

    public function queueClearFailed(): \Illuminate\Http\JsonResponse
    {
        DB::table('failed_jobs')->where('queue', $this->queueName())->delete();
        return response()->json(['message' => 'Failed jobs cleared.']);
    }

    // -------------------------------------------------------------------------
    // Private: worker helpers
    // -------------------------------------------------------------------------

    private function queueConnection(): string
    {
        return config('db-sync.queue.connection', 'database');
    }

    private function queueName(): string
    {
        return config('db-sync.queue.name', 'db-sync');
    }

    private function workerPidFile(): string
    {
        return config('db-sync.backup_path', storage_path('db-backups')) . '/.worker.pid';
    }

    private function workerRunning(): bool
    {
        $queue = $this->queueName();

        // Primary: check by PID file
        $pidFile = $this->workerPidFile();
        if (file_exists($pidFile)) {
            $pid = (int) file_get_contents($pidFile);
            if ($pid > 0) {
                if (function_exists('posix_kill')) {
                    $alive = posix_kill($pid, 0);
                } else {
                    exec("ps -p {$pid}", $out, $code);
                    $alive = $code === 0;
                }
                if ($alive) {
                    return true;
                }
                @unlink($pidFile);
            }
        }

        // Fallback: scan for any matching process (handles pgrep miss at spawn time)
        exec("pgrep -f " . escapeshellarg("queue:work.*{$queue}"), $pids);
        if (!empty($pids)) {
            file_put_contents($pidFile, (int) trim($pids[0]));
            return true;
        }

        return false;
    }

    private function ensureWorkerRunning(): void
    {
        if (!$this->workerRunning()) {
            $this->spawnWorker(persistent: false);
        }
    }

    private function phpBinary(): string
    {
        $bin = PHP_BINARY;

        // In PHP-FPM context PHP_BINARY points to the FPM binary (e.g. php83-fpm).
        // Strip the -fpm suffix to get the CLI binary (e.g. php83).
        if (str_ends_with($bin, '-fpm')) {
            $cli = substr($bin, 0, -4);
            if (is_executable($cli)) {
                return $cli;
            }
        }

        // Fallback: resolve 'php' from PATH (works when on system PATH)
        exec('which php 2>/dev/null', $out, $code);
        if ($code === 0 && !empty($out[0]) && is_executable(trim($out[0]))) {
            return trim($out[0]);
        }

        return 'php';
    }

    private function spawnWorker(bool $persistent = false): void
    {
        $php        = $this->phpBinary();
        $artisan    = base_path('artisan');
        $connection = $this->queueConnection();
        $queue      = $this->queueName();
        $logFile    = storage_path('logs/db-sync-worker.log');
        $pidFile    = $this->workerPidFile();

        $stopFlag = $persistent ? '' : '--stop-when-empty ';

        $cmd = sprintf(
            'nohup %s %s queue:work %s --queue=%s %s--timeout=600 --tries=1 --sleep=2 >> %s 2>&1 &',
            escapeshellarg($php),
            escapeshellarg($artisan),
            escapeshellarg($connection),
            escapeshellarg($queue),
            $stopFlag,
            escapeshellarg($logFile)
        );

        exec($cmd);

        // Give the OS a moment to fork the process, then find it by pattern
        usleep(500_000);

        exec("pgrep -f " . escapeshellarg("queue:work.*{$queue}"), $pids);
        $pid = isset($pids[0]) ? (int) trim($pids[0]) : 0;

        if ($pid > 0) {
            file_put_contents($pidFile, $pid);
            if ($persistent) {
                file_put_contents($pidFile . '.persistent', '1');
            }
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

    private function deleteOldRollbackBackups(string $prefix): void
    {
        $backupPath = config('db-sync.backup_path', storage_path('db-backups'));
        foreach (glob($backupPath . '/' . $prefix . '-*.zip') ?: [] as $file) {
            DbSyncBackups::where('file_path', basename($file))->delete();
            @unlink($file);
        }
        // backward compat: also clear old local-pre-sync-*.zip naming
        if ($prefix === 'pre-sync-from-production') {
            foreach (glob($backupPath . '/local-pre-sync-*.zip') ?: [] as $file) {
                DbSyncBackups::where('file_path', basename($file))->delete();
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
