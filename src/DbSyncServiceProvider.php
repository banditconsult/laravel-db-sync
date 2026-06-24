<?php

namespace BanditConsult\DbSync;

use BanditConsult\DbSync\Services\BackupManager;
use BanditConsult\DbSync\Services\ConflictResolver;
use BanditConsult\DbSync\Services\SyncEngine;
use Illuminate\Support\ServiceProvider;

class DbSyncServiceProvider extends ServiceProvider
{
    public function register()
    {
        // Merge config
        $this->mergeConfigFrom(__DIR__.'/../config/db-sync.php', 'db-sync');

        // Register services as singletons
        $this->app->singleton(BackupManager::class, function ($app) {
            return new BackupManager();
        });

        $this->app->singleton(ConflictResolver::class, function ($app) {
            return new ConflictResolver();
        });

        $this->app->singleton(SyncEngine::class, function ($app) {
            return new SyncEngine(
                $app->make(BackupManager::class),
                $app->make(ConflictResolver::class)
            );
        });
    }

    public function boot()
    {
        // Publish config
        $this->publishes([
            __DIR__.'/../config/db-sync.php' => config_path('db-sync.php'),
        ], 'db-sync-config');

        // Publish migrations
        $this->publishes([
            __DIR__.'/../database/migrations' => database_path('migrations'),
        ], 'db-sync-migrations');

        // Publish views
        $this->publishes([
            __DIR__.'/../resources/views' => resource_path('views/vendor/db-sync'),
        ], 'db-sync-views');

        // Load migrations
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        // Load routes if UI is enabled
        if (config('db-sync.ui.enabled', true)) {
            $this->loadRoutesFrom(__DIR__.'/../routes/web.php');
            $this->loadViewsFrom(__DIR__.'/../resources/views', 'db-sync');
        }

        // Register commands (always, so Artisan::call() works from web requests too)
        $this->commands([
            Commands\SyncCommand::class,
            Commands\BackupCommand::class,
            Commands\RestoreCommand::class,
            Commands\BackupCleanupCommand::class,
        ]);
    }
}
