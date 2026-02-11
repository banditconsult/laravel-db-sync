# Laravel DB Sync

A Laravel package for database synchronization between environments with SSH tunnel support, conflict resolution, and merge-mode syncing that never deletes data.

## Features

- 🔄 **Merge Mode Sync** - Updates existing records, inserts new ones, never deletes
- 🔐 **SSH Tunnel Support** - Connect to remote production databases securely
- 🏷️ **Environment-Prefixed Backups** - `production-*.zip` and `local-*.zip`
- ⚔️ **Conflict Resolution** - Multiple strategies (last-write-wins, production-wins, etc.)
- 👤 **User ID Mapping** - Remaps foreign keys by matching users via email
- 🧹 **Backup Management** - Create, restore, and cleanup old backups

## Installation

```bash
composer require banditconsult/laravel-db-sync
```

### Publish Configuration

```bash
php artisan vendor:publish --tag=db-sync-config
php artisan vendor:publish --tag=db-sync-migrations
php artisan migrate
```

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
DB_SYNC_SSH_KEYS=my_key,backup_key
```

## CLI Commands

### Sync Database (Merge Mode)

```bash
php artisan db:sync                           # Sync from production
php artisan db:sync --from=production --to=local
php artisan db:sync --conflicts=production-wins
php artisan db:sync --tables=users,posts
php artisan db:sync --exclude=sessions,cache
php artisan db:sync --no-backup --force
```

**Conflict Strategies:** `last-write-wins`, `production-wins`, `local-wins`, `source-wins`, `target-wins`

### Backups

```bash
php artisan db:backup                    # Backup current env
php artisan db:backup --production       # Backup production via SSH
php artisan db:backup --list             # List backups
```

### Restore

```bash
php artisan db:restore                   # Interactive selection
php artisan db:restore --production      # From production backups
php artisan db:restore --backup=file.zip # Specific file
```

### Cleanup

```bash
php artisan db:backup:cleanup            # Remove old backups
php artisan db:backup:cleanup --days=14  # Older than 14 days
```

## How Sync Works

1. Creates SSH tunnel (if configured)
2. Creates production backup via `mysqldump`
3. Imports to temporary database
4. Maps users by email across environments
5. Merges tables using `INSERT ... ON DUPLICATE KEY UPDATE`
6. Remaps `user_id` foreign keys to local users
7. Cleans up temporary database

## Requirements

- PHP >= 8.1
- Laravel >= 10.0
- MySQL 5.7+
- `mysqldump` and `mysql` CLI tools

## License

MIT License