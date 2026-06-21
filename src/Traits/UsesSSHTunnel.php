<?php

namespace BanditConsult\DbSync\Traits;

trait UsesSSHTunnel
{
    protected ?int $sshTunnelPid = null;

    /**
     * Check if SSH tunnel is configured and enabled.
     */
    protected function sshEnabled(): bool
    {
        return config('db-sync.ssh.enabled', false) 
            && !empty(config('db-sync.ssh.host'));
    }

    /**
     * Create SSH tunnel to remote server.
     */
    protected function createSSHTunnel(): int
    {
        $localPort = config('db-sync.ssh.local_port', 33066);
        $sshHost = config('db-sync.ssh.host');
        $sshUser = config('db-sync.ssh.user');
        $sshPort = config('db-sync.ssh.port', 22);
        $dbHost = config('db-sync.production.host', '127.0.0.1');
        $dbPort = config('db-sync.production.port', 3306);

        $sshKeyPath = $this->resolveSSHKeyPath();

        if (!$sshKeyPath) {
            throw new \Exception('No SSH key found. Set DB_SYNC_SSH_KEYS in your .env file.');
        }

        // Kill any stale tunnel on this port (e.g. from a previous timed-out request)
        exec("pkill -f 'ssh.*{$localPort}.*{$sshHost}' 2>/dev/null");
        sleep(1);

        $command = sprintf(
            'ssh -f -N -L %d:%s:%d -i %s -p %d -o StrictHostKeyChecking=no -o ExitOnForwardFailure=yes %s@%s',
            $localPort,
            $dbHost,
            $dbPort,
            escapeshellarg($sshKeyPath),
            $sshPort,
            escapeshellarg($sshUser),
            escapeshellarg($sshHost)
        );

        exec($command . ' 2>&1', $output, $exitCode);

        if ($exitCode !== 0) {
            throw new \Exception('Failed to create SSH tunnel: ' . implode("\n", $output));
        }

        // Find the SSH tunnel PID
        exec("pgrep -f 'ssh.*{$localPort}.*{$sshHost}'", $pidOutput);
        $this->sshTunnelPid = !empty($pidOutput) ? (int) $pidOutput[0] : null;

        // Wait for tunnel to establish
        sleep(2);

        return $localPort;
    }

    /**
     * Close the SSH tunnel.
     */
    protected function closeSSHTunnel(): void
    {
        if ($this->sshTunnelPid) {
            exec("kill {$this->sshTunnelPid} 2>/dev/null");
            $this->sshTunnelPid = null;
        }
    }

    /**
     * Resolve the SSH key path with fallback.
     */
    protected function resolveSSHKeyPath(): ?string
    {
        $home = $_SERVER['HOME'] ?? getenv('HOME');
        $sshDir = $home . '/.ssh';

        // Get key names from config (comma-separated)
        $keyNames = config('db-sync.ssh.keys', 'id_rsa');
        $keys = array_map('trim', explode(',', $keyNames));

        foreach ($keys as $keyName) {
            $keyPath = $sshDir . '/' . $keyName;
            if (file_exists($keyPath)) {
                return $keyPath;
            }
        }

        return null;
    }

    /**
     * Get production database config with tunnel port if SSH is enabled.
     */
    protected function getProductionDbConfig(?int $tunnelPort = null): array
    {
        return [
            'host' => $tunnelPort ? '127.0.0.1' : config('db-sync.production.host'),
            'port' => $tunnelPort ?? config('db-sync.production.port', 3306),
            'database' => config('db-sync.production.database'),
            'username' => config('db-sync.production.username'),
            'password' => config('db-sync.production.password'),
        ];
    }
}
