# Laravel DB Sync

A Laravel package for database synchronization between environments with SSH tunnel support, conflict resolution, and merge-mode syncing that never deletes data.

## Features

- 🔄 **Merge Mode Sync** - Updates existing records, inserts new ones, never deletes
- 🔐 **SSH Tunnel Support** - Connect to remote production databases securely
- 🏷️ **Environment-Prefixed Backups** - `production-*.zip` and `local-*.zip`
- ⚔️ **Conflict Resolution** - Multiple strategies (last-write-wins, production-wins, etc.)
- 👤 **User ID Mapping** - Remaps foreign keys by matching users via email
- 🧹 **Backup Management** - Create, restore, and cleanup old backups

---

## Installation

```bash
composer require banditconsult/laravel-db-sync
```

### Publish Configuration & Migrations

```bash
php artisan vendor:publish --tag=db-sync-config
php artisan vendor:publish --tag=db-sync-migrations
php artisan migrate
```

---

## Configuration

Add these to your `.env` file:

```env
# Production Database Credentials
DB_SYNC_PRODUCTION_HOST=127.0.0.1
DB_SYNC_PRODUCTION_PORT=3306
DB_SYNC_PRODUCTION_DATABASE=your_production_db
DB_SYNC_PRODUCTION_USERNAME=db_user
DB_SYNC_PRODUCTION_PASSWORD=db_password

# SSH Tunnel (if database is behind firewall)
DB_SYNC_SSH_ENABLED=true
DB_SYNC_SSH_HOST=your-server.com
DB_SYNC_SSH_USER=deploy
DB_SYNC_SSH_PORT=22

# SSH key names to try (comma-separated, looks in ~/.ssh/)
DB_SYNC_SSH_KEYS=my_key,backup_key
```

### Configuration Options

The full configuration file (`config/db-sync.php`) includes:

| Option | Description | Default |
|--------|-------------|----------|
| `connections.source` | Default source connection | `production` |
| `connections.target` | Default target connection | `local` |
| `conflict_strategy` | Default conflict resolution | `last-write-wins` |
| `tables.exclude` | Tables to always skip | `migrations`, `sessions`, etc. |
| `tables.include` | Specific tables to sync (empty = all) | `[]` |
| `backup_before_sync` | Auto-backup before syncing | `true` |
| `backup_retention_days` | Days to keep backups | `7` |
| `chunk_size` | Records per batch | `1000` |

---

## CLI Commands

### 1. Sync Database (`db:sync`)

Syncs data using **merge mode** - updates existing records, inserts new ones, **never deletes**.

```bash
# Basic sync from production to local
php artisan db:sync

# Specify source and target
php artisan db:sync --from=production --to=local

# Choose conflict resolution strategy
php artisan db:sync --conflicts=production-wins

# Sync only specific tables
php artisan db:sync --tables=users,posts,comments

# Exclude certain tables
php artisan db:sync --exclude=sessions,cache,logs

# Skip pre-sync backup
php artisan db:sync --no-backup

# Skip confirmation prompt
php artisan db:sync --force

# Dry run (preview without changes)
php artisan db:sync --dry-run
```

#### Conflict Resolution Strategies

| Strategy | Description |
|----------|-------------|
| `last-write-wins` | Record with newer `updated_at` wins (default) |
| `production-wins` | Production data always takes precedence |
| `local-wins` | Local data always takes precedence |
| `source-wins` | Source connection always wins |
| `target-wins` | Target connection always wins |

---

### 2. Create Backup (`db:backup`)

Creates environment-prefixed backups (`production-*.zip` or `local-*.zip`).

```bash
# Backup current environment (auto-detects from APP_ENV)
php artisan db:backup

# Backup production database (via SSH tunnel)
php artisan db:backup --production

# Backup local database
php artisan db:backup --local

# List all available backups
php artisan db:backup --list
```

---

### 3. Restore from Backup (`db:restore`)

Restores database from a backup file.

```bash
# Interactive selection from current environment
php artisan db:restore

# Restore from production backups only
php artisan db:restore --production

# Restore from local backups only
php artisan db:restore --local

# Restore a specific backup file
php artisan db:restore --backup=production-2024-01-15-10-30-00.zip

# Skip confirmation prompt
php artisan db:restore --force
```

---

### 4. Cleanup Old Backups (`db:backup:cleanup`)

Removes backups older than the retention period.

```bash
# Remove backups older than configured retention (default: 7 days)
php artisan db:backup:cleanup

# Remove backups older than specific days
php artisan db:backup:cleanup --days=14

# Skip confirmation prompt
php artisan db:backup:cleanup --force
```

---

## How Sync Works

### The Sync Process

1. **SSH Tunnel** - Creates secure tunnel to production server (if configured)
2. **Backup** - Dumps production database via `mysqldump`
3. **Temp Database** - Imports backup to a temporary database
4. **User Mapping** - Maps users by email between environments
5. **Merge Tables** - Uses `INSERT ... ON DUPLICATE KEY UPDATE`
6. **Remap Foreign Keys** - Updates `user_id` references to local users
7. **Cleanup** - Drops temporary database and removes temp files

### User ID Mapping

When syncing tables with `user_id` foreign keys (like pivot tables), the package:

1. Finds users with matching emails in both environments
2. Creates a mapping: `production_user_id → local_user_id`
3. Remaps all `user_id` values during sync

This ensures records are associated with the correct local user, even though user IDs differ between environments.

### Tables Excluded by Default

- `migrations`
- `sessions`
- `cache`
- `jobs`
- `failed_jobs`
- `password_resets`
- `password_reset_tokens`
- `personal_access_tokens`

---

## Programmatic Usage

```php
use BanditConsult\DbSync\Services\SyncEngine;
use BanditConsult\DbSync\Services\BackupManager;

// Sync from production
$engine = app(SyncEngine::class);
$engine->setLogger(fn($msg) => logger()->info($msg));
$engine->setConflictStrategy('last-write-wins');
$engine->setTables(['users', 'posts', 'comments']);

$stats = $engine->sync('production', 'local');
// Returns: ['tables_synced' => 5, 'records_inserted' => 100, ...]

// Create backup
$manager = app(BackupManager::class);
$backupFile = $manager->backup('production', 'production');

// Restore from backup
$manager->restore($backupFile);

// List backups
$backups = $manager->getBackups('production');

// Cleanup old backups
$deleted = $manager->cleanup(7); // older than 7 days
```

---

## SSH Tunnel Details

When `DB_SYNC_SSH_ENABLED=true`, the package:

1. Reads SSH key names from `DB_SYNC_SSH_KEYS` (comma-separated)
2. Looks for keys in `~/.ssh/` directory
3. Tries each key in order until one exists
4. Creates tunnel: `localhost:33066 → production_db:3306`
5. Runs `mysqldump` through the tunnel
6. Closes tunnel when complete

### SSH Key Fallback

```env
# Will try: ~/.ssh/deploy_key, then ~/.ssh/id_rsa
DB_SYNC_SSH_KEYS=deploy_key,id_rsa
```

---

## Backup File Naming

Backups are named with environment prefix and timestamp:

```
production-2024-01-15-10-30-00.zip
local-2024-01-15-10-30-00.zip
pre-sync-2024-01-15-10-30-00.zip  (auto-created before sync)
```

Stored in: `storage/db-backups/` (configurable via `backup_path`)

---

## Requirements

- **PHP:** >= 8.1
- **Laravel:** >= 10.0
- **Database:** MySQL 5.7+ (PostgreSQL support planned)
- **CLI Tools:** `mysqldump`, `mysql`
- **SSH Client:** Required for remote production backups

---

## Troubleshooting

### "SSH key not found"

Ensure your SSH keys are in `~/.ssh/` and listed in `DB_SYNC_SSH_KEYS`:

```bash
ls -la ~/.ssh/
```

### "Database dump failed or returned empty"

Check production database credentials and ensure `mysqldump` is installed:

```bash
which mysqldump
mysqldump --version
```

### "Table doesn't exist in temp database"

The SQL file may contain warnings. The package automatically strips:
- `mysqldump:` warnings
- `USE database` statements
- `CREATE DATABASE` statements

---

## License

MIT License

---

## Contributing

Pull requests are welcome! Please ensure tests pass before submitting.
