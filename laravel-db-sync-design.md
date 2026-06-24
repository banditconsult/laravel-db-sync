# Laravel Database Sync Package - Complete Design Document

## Overview

A Laravel package for bidirectional database synchronization between environments (production ↔ development/staging). The package provides both CLI commands and a web UI for syncing data, managing backups, and resolving conflicts.

## Implementation Status

### Shipped
- ✅ Web UI — backup, restore, delete, sync from/to production with diff preview
- ✅ CLI commands — `db:sync`, `db:backup`, `db:restore`, `db:backup:cleanup`
- ✅ SSH tunnel support with stale-tunnel auto-cleanup
- ✅ Merge-mode sync (INSERT … ON DUPLICATE KEY UPDATE, never deletes)
- ✅ Automatic pre-sync backup + auto-cleanup on success
- ✅ Direction-aware backup naming (`pre-sync-from-production`, `pre-sync-to-production`)
- ✅ Field-level diff preview before applying any sync
- ✅ Conflict resolution strategies
- ✅ User ID remapping by email for foreign keys
- ✅ Configurable `mysqldump` binary path
- ✅ Laravel 10 / 11 / 12 support

### Planned / Not Yet Implemented
- ⬜ Data sanitization for sensitive columns
- ⬜ Real-time / scheduled sync
- ⬜ Queue/job-based async sync
- ⬜ Events & listeners (SyncStarted, SyncCompleted, SyncFailed)
- ⬜ Parallel table sync
- ⬜ Hard-delete tracking
- ⬜ PostgreSQL / SQLite support

---

## Architecture

### Core Components

1. **SyncEngine** - Main sync orchestration
   - Detect changes (compare databases)
   - Determine sync direction per record
   - Handle conflicts
   - Execute sync operations

2. **ChangeDetector** - Change detection
   - Find modified records since last sync
   - Detect deletions (soft and hard)
   - Build sync plan

3. **ConflictResolver** - Conflict management
   - Apply resolution strategy
   - Log conflicts for review
   - Support multiple strategies

4. **BackupManager** - Backup operations
   - Create backups before sync
   - Manage backup retention
   - Restore from backups

5. **SyncStateManager** - State tracking
   - Track last sync time per table
   - Store sync metadata
   - Prevent concurrent syncs

---

## CLI Commands

### Sync Commands

```bash
# Basic sync
php artisan db:sync --from=production --to=local

# With conflict strategy
php artisan db:sync --from=production --to=local --conflicts=last-write-wins
php artisan db:sync --from=production --to=local --conflicts=production-wins
php artisan db:sync --from=production --to=local --conflicts=local-wins

# Bidirectional sync
php artisan db:sync --bidirectional --conflicts=last-write-wins

# Selective tables
php artisan db:sync --tables=users,posts --exclude=sessions,cache

# With sanitization
php artisan db:sync --from=production --to=local --sanitize

# Dry run (preview only)
php artisan db:sync --from=production --to=local --dry-run

# Pass connection strings directly
php artisan db:sync --from-url=mysql://... --to=local
```

### Backup Commands

```bash
# Create backup
php artisan db:backup --connection=local

# List all backups
php artisan db:backup:list

# Restore from backup
php artisan db:restore --backup=<backup-id>

# Cleanup old backups
php artisan db:backup:cleanup --days=7
```

---

## Configuration

### Main Config File (`config/db-sync.php`)

```php
<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Default Connections
    |--------------------------------------------------------------------------
    */
    'connections' => [
        'source' => env('DB_SYNC_SOURCE', 'production'),
        'target' => env('DB_SYNC_TARGET', 'local'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Conflict Resolution Strategy
    |--------------------------------------------------------------------------
    | Options: 'last-write-wins', 'production-wins', 'local-wins', 
    |          'source-wins', 'target-wins'
    */
    'conflict_strategy' => env('DB_SYNC_CONFLICT_STRATEGY', 'last-write-wins'),

    /*
    |--------------------------------------------------------------------------
    | Tables Configuration
    |--------------------------------------------------------------------------
    */
    'tables' => [
        // Tables to always exclude
        'exclude' => [
            'migrations',
            'sessions',
            'cache',
            'jobs',
            'failed_jobs',
        ],
        
        // Specific tables to include (empty = all except excluded)
        'include' => [],
        
        // Per-table overrides
        'overrides' => [
            'users' => [
                'conflict_strategy' => 'production-wins',
                'sanitize' => ['password', 'remember_token'],
            ],
            'posts' => [
                'conflict_strategy' => 'last-write-wins',
                'handle_deletes' => true,
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Sync Tracking
    |--------------------------------------------------------------------------
    */
    'track_changes' => true,
    'track_table' => 'db_sync_tracking',

    /*
    |--------------------------------------------------------------------------
    | Backup Settings
    |--------------------------------------------------------------------------
    */
    'auto_backup' => true,
    'backup_before_sync' => true,
    'backup_retention_days' => 7,
    'backup_path' => storage_path('db-backups'),

    /*
    |--------------------------------------------------------------------------
    | Performance Settings
    |--------------------------------------------------------------------------
    */
    'chunk_size' => 1000,
    'timeout' => 3600, // seconds

    /*
    |--------------------------------------------------------------------------
    | Scheduling (for real-time/periodic sync)
    |--------------------------------------------------------------------------
    */
    'schedule' => [
        'enabled' => false,
        'frequency' => 'hourly', // hourly, daily, weekly
        'time' => '02:00', // For daily/weekly syncs
    ],

    /*
    |--------------------------------------------------------------------------
    | Security Settings
    |--------------------------------------------------------------------------
    */
    'require_confirmation' => true,
    'allowed_environments' => ['local', 'staging'],

    /*
    |--------------------------------------------------------------------------
    | Sanitization Rules
    |--------------------------------------------------------------------------
    | Define how to sanitize sensitive data when syncing to non-production
    */
    'sanitizers' => [
        'email' => fn($value) => 'user_' . uniqid() . '@example.com',
        'password' => fn() => bcrypt('password'),
        'remember_token' => fn() => null,
        'api_token' => fn() => Str::random(60),
    ],

    /*
    |--------------------------------------------------------------------------
    | UI Settings
    |--------------------------------------------------------------------------
    */
    'ui' => [
        'enabled' => true,
        'route_prefix' => 'db-sync',
        'middleware' => ['web', 'auth'], // Add your auth middleware
    ],
];
```

### Environment Variables

```env
DB_SYNC_SOURCE=production
DB_SYNC_TARGET=local
DB_SYNC_CONFLICT_STRATEGY=last-write-wins
```

---

## Database Schema

### Sync Tracking Table

```php
Schema::create('db_sync_tracking', function (Blueprint $table) {
    $table->id();
    $table->string('connection'); // production, local, etc
    $table->string('table_name');
    $table->timestamp('last_synced_at');
    $table->json('metadata')->nullable(); // Stats, conflicts, etc
    $table->timestamps();
    
    $table->unique(['connection', 'table_name']);
});
```

### Sync History/Logs Table

```php
Schema::create('db_sync_logs', function (Blueprint $table) {
    $table->id();
    $table->string('type'); // sync, backup, restore
    $table->string('status'); // pending, running, completed, failed
    $table->string('from_connection');
    $table->string('to_connection');
    $table->json('tables'); // Tables involved
    $table->string('conflict_strategy');
    $table->json('stats')->nullable(); // Records synced, conflicts, etc
    $table->text('error')->nullable();
    $table->timestamp('started_at');
    $table->timestamp('completed_at')->nullable();
    $table->timestamps();
});
```

### Backups Metadata Table

```php
Schema::create('db_backups', function (Blueprint $table) {
    $table->id();
    $table->string('connection');
    $table->string('file_path');
    $table->bigInteger('file_size');
    $table->json('tables'); // Tables included
    $table->string('type'); // manual, auto
    $table->timestamps();
});
```

---

## Package Structure

```
db-sync/
├── src/
│   ├── DbSyncServiceProvider.php
│   ├── Commands/
│   │   ├── SyncCommand.php
│   │   ├── BackupCommand.php
│   │   ├── RestoreCommand.php
│   │   └── BackupCleanupCommand.php
│   ├── Services/
│   │   ├── SyncEngine.php
│   │   ├── ChangeDetector.php
│   │   ├── ConflictResolver.php
│   │   ├── BackupManager.php
│   │   └── SyncStateManager.php
│   ├── Http/
│   │   ├── Controllers/
│   │   │   ├── SyncController.php
│   │   │   ├── BackupController.php
│   │   │   └── DashboardController.php
│   │   └── Middleware/
│   │       └── PreventSyncInProduction.php
│   ├── Models/
│   │   ├── SyncTracking.php
│   │   ├── SyncLog.php
│   │   └── Backup.php
│   ├── Jobs/
│   │   └── SyncDatabaseJob.php
│   └── Events/
│       ├── SyncStarted.php
│       ├── SyncCompleted.php
│       └── SyncFailed.php
├── resources/
│   └── views/
│       ├── dashboard.blade.php
│       ├── sync.blade.php
│       ├── backups.blade.php
│       └── logs.blade.php
├── routes/
│   └── web.php
├── database/
│   └── migrations/
│       ├── create_db_sync_tracking_table.php
│       ├── create_db_sync_logs_table.php
│       └── create_db_backups_table.php
├── config/
│   └── db-sync.php
├── tests/
│   ├── Feature/
│   └── Unit/
└── composer.json
```

---

## Web UI Features (Implemented)

### Main Page (`GET /db-sync`)

- Lists all `*.zip` backup files from `storage/db-backups/`
- Colour-coded environment badges: Production (violet), Local (indigo), Pre-sync ↓ prod (teal), Pre-sync ↑ prod (orange)
- **Restore** action — confirm modal → `POST /db-sync/restore`
- **Delete** action — confirm modal → `DELETE /db-sync/backup`
- Header buttons: Backup Local, Backup Production, Sync from Production, Sync to Production

### Sync Preview Pages

**`GET /db-sync/sync/preview`** (Sync from Production):
- Imports latest `production-*.zip` into a temp database
- Computes table-level diff vs local: rows to insert, rows to update
- Expandable per-table rows: new records table + field-level change diff
- "Apply Sync" button → `POST /db-sync/sync?environment=production`

**`GET /db-sync/sync/preview-to-production`** (Sync to Production):
- Imports latest `production-*.zip` into a temp database
- Computes table-level diff local vs production snapshot
- Same expandable diff UI, direction-aware labels
- "Push to Production" button → `POST /db-sync/sync?environment=local&target=production`

### Routes

```
GET    /db-sync                              index
POST   /db-sync/backup                       backup
DELETE /db-sync/backup                       delete
POST   /db-sync/restore                      restore
GET    /db-sync/sync/preview                 sync.preview
GET    /db-sync/sync/preview-to-production   sync.preview-to-production
POST   /db-sync/sync                         sync
```

---

## API Endpoints

### For UI AJAX Calls

```
POST   /db-sync/sync              # Start sync operation
GET    /db-sync/status/{id}       # Get sync progress
POST   /db-sync/sync/{id}/cancel  # Cancel running sync
POST   /db-sync/backup            # Create backup
POST   /db-sync/restore/{id}      # Restore from backup
GET    /db-sync/logs              # Get sync history (paginated)
GET    /db-sync/logs/{id}         # Get specific sync details
GET    /db-sync/backups           # List all backups
DELETE /db-sync/backups/{id}      # Delete backup
GET    /db-sync/tables            # List available tables
POST   /db-sync/settings          # Update settings
```

---

## Conflict Resolution Strategies

### 1. Last Write Wins (`last-write-wins`)
- Compare `updated_at` timestamps
- Record with newer timestamp wins
- **Use case:** Continuous bidirectional sync where changes are infrequent

### 2. Production Wins (`production-wins`)
- Production data always takes precedence
- Local changes are overwritten
- **Use case:** When production is source of truth

### 3. Local Wins (`local-wins`)
- Local data takes precedence
- Production changes are overwritten
- **Use case:** Pushing local development to production

### 4. Source Wins (`source-wins`)
- Source connection always wins
- **Use case:** One-way sync scenarios

### 5. Target Wins (`target-wins`)
- Target connection always wins
- **Use case:** Preserving target modifications

---

## Sync Workflow

### 1. Pre-Sync Phase
```
1. Validate connections
2. Check environment restrictions
3. Create automatic backup (if enabled)
4. Acquire sync lock
5. Load configuration
```

### 2. Change Detection Phase
```
1. Get last sync timestamp per table
2. Query records where updated_at > last_sync
3. Detect soft deletes (deleted_at changed)
4. Detect hard deletes (optional, via tracking)
5. Build change sets for each table
```

### 3. Conflict Detection Phase
```
1. Compare change sets from both sides
2. Identify records modified in both databases
3. Apply conflict resolution strategy
4. Generate conflict report
```

### 4. Sync Execution Phase
```
1. Start transaction
2. For each table:
   - Chunk records for performance
   - Apply inserts
   - Apply updates
   - Apply deletes (if enabled)
   - Sanitize data (if enabled)
   - Update tracking metadata
3. Commit transaction
4. Update last_synced_at timestamps
```

### 5. Post-Sync Phase
```
1. Release sync lock
2. Log sync statistics
3. Fire SyncCompleted event
4. Send notifications (optional)
5. Cleanup old backups (if enabled)
```

---

## Delete Handling

### Soft Deletes (Recommended)
- Sync the `deleted_at` field like any other column
- Preserves delete information across environments
- No additional tracking needed

### Hard Deletes (Optional)
- Requires tracking table to detect missing records
- Compare record IDs between databases
- Apply deletions in target database
- **Configuration per table:**
  ```php
  'tables' => [
      'overrides' => [
          'posts' => [
              'handle_deletes' => true,
          ],
      ],
  ],
  ```

---

## Data Sanitization

### Column-Level Sanitization

```php
'sanitizers' => [
    'email' => fn($value) => 'user_' . uniqid() . '@example.com',
    'password' => fn() => bcrypt('password'),
    'remember_token' => fn() => null,
    'api_token' => fn() => Str::random(60),
],
```

### Table-Level Sanitization

```php
'tables' => [
    'overrides' => [
        'users' => [
            'sanitize' => ['password', 'remember_token', 'email'],
        ],
    ],
],
```

### Custom Sanitizers

```php
'sanitizers' => [
    'credit_card' => function($value) {
        return '****-****-****-' . substr($value, -4);
    },
    'phone' => fn($value) => fake()->phoneNumber(),
],
```

---

## Security Considerations

### Environment Protection
```php
'allowed_environments' => ['local', 'staging'],
```
- Prevent accidental sync in production
- Middleware checks current environment
- Confirmation prompts for destructive operations

### Connection Security
- Use read-only credentials when possible for source
- Store connection strings in `.env` file
- Never log sensitive connection details

### Data Protection
- Automatic backup before every sync
- Sanitize sensitive data in non-production
- Option to exclude sensitive tables entirely

### Access Control
```php
'ui' => [
    'middleware' => ['web', 'auth', 'can:manage-database'],
],
```

---

## Performance Optimization

### Chunking Strategy
```php
'chunk_size' => 1000,
```
- Process large tables in chunks
- Prevents memory exhaustion
- Configurable per deployment

### Query Optimization
- Use indexes on `updated_at` columns
- Batch inserts/updates
- Minimal SELECT queries with only necessary columns

### Background Processing
- Queue large sync operations
- Use `SyncDatabaseJob` for async execution
- Progress tracking via database

### Parallel Processing (Future Enhancement)
- Sync multiple tables simultaneously
- Respect foreign key constraints order
- Configurable parallelism level

---

## Scheduled Sync

### Laravel Scheduler Integration

```php
// In app/Console/Kernel.php
protected function schedule(Schedule $schedule)
{
    if (config('db-sync.schedule.enabled')) {
        $frequency = config('db-sync.schedule.frequency');
        
        $sync = $schedule->command('db:sync --bidirectional --conflicts=last-write-wins');
        
        match($frequency) {
            'hourly' => $sync->hourly(),
            'daily' => $sync->dailyAt(config('db-sync.schedule.time')),
            'weekly' => $sync->weeklyOn(1, config('db-sync.schedule.time')),
        };
    }
}
```

### Real-Time Sync (Future Enhancement)
- Listen to model events (created, updated, deleted)
- Queue sync operations
- Debounce to prevent excessive syncing

---

## Events & Hooks

### Available Events

```php
// Fired when sync starts
Event::listen(SyncStarted::class, function($event) {
    // $event->from
    // $event->to
    // $event->tables
});

// Fired when sync completes
Event::listen(SyncCompleted::class, function($event) {
    // $event->stats
    // $event->conflicts
    // $event->duration
});

// Fired when sync fails
Event::listen(SyncFailed::class, function($event) {
    // $event->error
    // Send notification, log, etc
});
```

### Custom Hooks

```php
// Before sync (in config)
'hooks' => [
    'before_sync' => function($tables) {
        // Custom logic before sync
    },
    'after_sync' => function($stats) {
        // Custom logic after sync
    },
    'on_conflict' => function($record, $source, $target) {
        // Custom conflict resolution
    },
],
```

---

## Testing Strategy

### Unit Tests
- Test conflict resolution strategies
- Test change detection logic
- Test sanitization functions
- Test backup/restore operations

### Feature Tests
- Test full sync workflow
- Test CLI commands
- Test API endpoints
- Test UI interactions

### Integration Tests
- Test with actual database connections
- Test large dataset handling
- Test concurrent sync prevention
- Test rollback scenarios

---

## Installation & Usage

### Installation

```bash
composer require yourvendor/laravel-db-sync
```

### Publish Configuration

```bash
php artisan vendor:publish --tag=db-sync-config
php artisan vendor:publish --tag=db-sync-migrations
```

### Run Migrations

```bash
php artisan migrate
```

### Configure Connections

Add to `.env`:
```env
DB_SYNC_SOURCE=production
DB_SYNC_TARGET=local
```

Or define in `config/database.php`:
```php
'connections' => [
    'production' => [...],
    'local' => [...],
],
```

### Basic Usage

```bash
# First time sync
php artisan db:sync --from=production --to=local

# Subsequent syncs with bidirectional
php artisan db:sync --bidirectional --conflicts=last-write-wins
```

### Access UI

```
http://yourapp.test/db-sync
```

---

## Development Phases

### Phase 1: Core Functionality (MVP)
- [x] Package scaffolding
- [x] Basic sync engine (timestamp-based merge)
- [x] Conflict resolver with strategies
- [x] CLI commands (`db:sync`, `db:backup`, `db:restore`, `db:backup:cleanup`)
- [x] Configuration system (`config/db-sync.php`, `.env` vars)
- [x] Database migrations (`db_sync_backups`, `db_sync_logs`, `db_sync_tracking`)

### Phase 2: Web UI
- [x] Service provider with routes (`/db-sync/*`)
- [x] `DbSyncController` — single controller for all UI actions
- [x] Blade views — `index.blade.php`, `sync-preview.blade.php`, `layouts/app.blade.php`
- [x] Delete backup action with confirmation modal
- [x] Sync from Production — offline diff preview + apply
- [x] Sync to Production — offline diff preview + SSH push
- [x] Direction-aware pre-sync backup naming + auto-cleanup
- [x] Environment badges with colour coding per backup type
- [x] `ui.layout` override for host app integration
- [x] Stale SSH tunnel auto-cleanup

### Phase 3: Advanced Features
- [ ] Queue/job support for async sync
- [ ] Scheduled sync
- [ ] Events & listeners (SyncStarted, SyncCompleted, SyncFailed)
- [ ] Advanced sanitization (column-level, table-level)
- [ ] Parallel table sync
- [ ] Real-time sync (model observers)
- [ ] Hard-delete tracking

### Phase 4: Polish
- [x] README with full installation + troubleshooting guide
- [x] CHANGELOG
- [ ] Automated tests (Unit + Feature)
- [ ] CI/CD integration examples
- [ ] Security audit

---

## Future Enhancements

### Potential Features
1. **Multi-environment sync** - Sync between 3+ environments
2. **Selective field sync** - Sync only specific columns
3. **Transformation rules** - Transform data during sync
4. **Sync profiles** - Save/load different sync configurations
5. **Webhooks** - Call external APIs on sync events
6. **Slack/Email notifications** - Notify team of sync status
7. **Rollback to specific point** - Time-travel restore
8. **Diff viewer** - Visual comparison before sync
9. **Conflict resolution UI** - Manual conflict resolution in browser
10. **Sync analytics** - Dashboard with metrics and trends

---

## Requirements

- **PHP:** >= 8.1
- **Laravel:** >= 10.0
- **Database:** MySQL 5.7+, PostgreSQL 12+, SQLite 3.8+
- **Required PHP Extensions:** PDO, mbstring, json
- **Optional:** Redis (for queue support)

---

## License

MIT License

---

## Support & Contributing

- **Issues:** GitHub Issues
- **Discussions:** GitHub Discussions
- **Pull Requests:** Welcome!

---

## Credits

Created for bidirectional database synchronization needs in Laravel applications.

---

## Changelog

### v1.0.0 (Planned)
- Initial release
- Core sync functionality
- CLI commands
- Web UI
- Conflict resolution
- Backup/restore
