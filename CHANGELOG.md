# Changelog

All notable changes to this package are documented here.
Format follows [Keep a Changelog](https://keepachangelog.com/en/1.0.0/).

---

## [1.1.0] — 2026-06-21

### Added
- **Rollback after sync** — Every sync now saves a rollback snapshot before making any changes:
  - Sync from Production saves `pre-sync-from-production-{ts}.zip` (local state before pull) — amber badge in UI
  - Sync to Production saves `pre-push-to-production-{ts}.zip` (production state before push) — teal badge in UI
  - Both are kept after the sync completes so the change can be reversed
- **`POST /db-sync/rollback`** — New route + `DbSyncController::rollback()` method. Detects direction from filename prefix: `pre-push-to-production-*` calls `BackupManager::restoreToProduction()`, anything else calls `BackupManager::restore()` (local). Deletes the snapshot file after successful rollback
- **Rollback confirmation modal** — In the UI, rollback snapshot rows show a **↺ Rollback** button (instead of Restore). Modal shows the target environment and a warning tailored to local vs. production
- **`pre-push-to-production` environment badge** (amber) — Rollback snapshots for the to-production direction are visually distinct from local rollback snapshots (teal)
- **`deleteOldRollbackBackups(string $prefix)`** — Before each sync, the previous rollback snapshot for that direction is replaced, ensuring only the most recent one is kept per direction

### Changed
- Sync from Production no longer deletes `pre-sync-from-production-*.zip` after success — it is kept as a rollback point until the next sync (which replaces it) or until manually deleted
- Sync to Production now snapshots production FIRST as `pre-push-to-production-{ts}.zip` before pushing local data; the push payload is now labelled `local-{ts}.zip` instead of `pre-sync-to-production-{ts}.zip`
- `deletePreSyncBackups()` removed; replaced by `deleteOldRollbackBackups(string $prefix)` which targets a single prefix rather than all pre-sync files at once
- Rollback snapshot rows in the UI show **↺ Rollback** instead of **Restore** to make the intent clear; regular production/local backups still show **Restore**

---

## [1.0.0] — 2026-06-21

### Added
- **Web UI** — Full backup/restore/sync dashboard at `/db-sync` (no third-party frontend deps; uses Tailwind CDN + Alpine.js CDN in the built-in layout)
- **Built-in Blade views** — `index.blade.php`, `sync-preview.blade.php`, `layouts/app.blade.php` shipped inside the package; publishable via `--tag=db-sync-views`
- **`DbSyncController`** — Single controller handling all UI routes: index, backup, restore, delete, sync, previewSync, previewSyncToProduction
- **Delete backup action** — Remove zip files directly from the UI with an Alpine.js confirmation modal
- **Sync from Production preview** (`GET /db-sync/sync/preview`) — Offline diff using latest `production-*.zip` imported into a temp database; shows per-table insert/update counts and expandable field-level `old → new` comparisons (up to 15 sample rows per table)
- **Sync to Production** (`GET /db-sync/sync/preview-to-production` + `POST /db-sync/sync`) — Reverse direction: diffs local data against a production snapshot, then pushes local DB to production via SSH tunnel using `BackupManager::restoreToProduction()`
- **`BackupManager::restoreToProduction(string $backupFile)`** — Extracts a backup zip, opens an SSH tunnel, and imports the SQL into production using the configured `mysql` binary
- **Pre-sync backup naming** — Before syncing FROM production: saves `pre-sync-from-production-{ts}.zip` (teal badge). Before/during push TO production: saves `pre-sync-to-production-{ts}.zip` (orange badge). Both are deleted automatically on sync success
- **`ui.layout` config key** — Allows the host application to override the built-in standalone layout with their own Blade layout (`'ui' => ['layout' => 'layouts.app']`)
- **`mysqldump_path` config key + `DB_SYNC_MYSQLDUMP_PATH` env var** — Supports non-standard binary locations (e.g. Laravel Herd's `mysqldump` path contains spaces and is not on `$PATH`)
- **Stale SSH tunnel auto-cleanup** — `UsesSSHTunnel::createSSHTunnel()` now kills any existing process on the configured local port before opening a new one, preventing "Address already in use" errors after PHP request timeouts
- **`set_time_limit(600)`** in the sync-to-production web action to prevent 30 s PHP timeouts during large database transfers
- **`BackupCommand` error logging** — Failures from `db:backup` are now written to `Log::error()` so they appear in `laravel.log`
- **Laravel 12 support** — `illuminate/support` constraint extended to `^10.0|^11.0|^12.0`
- **Environment badge improvements** — Colour-coded badges for all four backup types; environment detection uses prefix matching instead of a simple `explode('-')[0]` to handle multi-segment prefixes like `pre-sync-from-production`

### Fixed
- `protected ?callable $logger = null` — PHP does not allow `callable` as a typed property. Changed to untyped `protected $logger = null` in both `BackupManager` and `SyncEngine`
- `escapeshellarg()` missing from `mysqldump` binary path — paths with spaces (Herd) were causing empty dump output
- PSR-4 filename mismatch: `DbBackups.php` renamed to `DbSyncBackups.php` to match class name `DbSyncBackups`
- Namespace casing: all `banditconsult\DbSync\*` references corrected to `BanditConsult\DbSync\*`
- Broken migration stub (`$table->` with no column call) fixed to include all required columns
- Commands registered inside `runningInConsole()` guard were invisible to `Artisan::call()` from web requests; moved outside the guard in `DbSyncServiceProvider::boot()`
- `BackupManager::importDatabase()` — `mysql` binary now derived from `mysqldump_path` config (same path, `mysqldump` → `mysql`) instead of relying on `mysql` being on `$PATH`
- "Sync to Production" apply step no longer calls `db:sync --to=production` (which tried `DB::connection('production')` — a non-existent Laravel connection — causing a 30 s timeout). Now handled directly via `BackupManager::restoreToProduction()`
- `pre-sync` badge showing as bare "pre" in the Environment column — caused by `explode('-', filename)[0]` on filenames like `local-pre-sync-*.zip`. Fixed via named prefix detection

### Changed
- Pre-sync backup label renamed from `local-pre-sync` to `pre-sync-from-production` (direction-aware naming)
- `deletePreSyncBackups()` updated to match both `pre-sync-from-production-*.zip` and `pre-sync-to-production-*.zip` (plus backward-compat glob for old `local-pre-sync-*.zip` files)
