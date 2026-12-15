<?php

declare(strict_types=1);

namespace Clearcut\Video;

use Clearcut\Video\Console\InstallCommand;
use Clearcut\Video\Exceptions\ClearcutException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\ServiceProvider;

/**
 * Registers the client as a singleton, publishes the config and the examples,
 * and registers `clearcut:install`, which publishes them all in one go.
 *
 * The provider is the ONLY part of this package that knows it is running in
 * Laravel; `ClearcutClient` takes an HTTP factory and plain strings, so it can
 * be constructed by hand in a test, a console script, or another framework.
 */
class ClearcutServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Merged rather than required, so an application that has not
        // published the config still gets working defaults.
        $this->mergeConfigFrom(__DIR__.'/../config/clearcut.php', 'clearcut');

        $this->app->singleton(ClearcutClient::class, function ($app) {
            $config = $app['config']['clearcut'];

            $token = (string) ($config['token'] ?? '');
            if ($token === '') {
                // Fail at resolution with a message naming the variable,
                // rather than at the first request with a 401 that looks like
                // the service rejecting a valid token.
                throw new ClearcutException(
                    'CLEARCUT_TOKEN is not set. The service refuses every '
                    .'request without it.'
                );
            }

            return new ClearcutClient(
                http: $app->make(HttpFactory::class),
                baseUrl: (string) $config['url'],
                token: $token,
                timeout: (int) $config['timeout'],
                retries: (int) $config['retries'],
            );
        });

        $this->app->alias(ClearcutClient::class, 'clearcut');
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/clearcut.php' => config_path('clearcut.php'),
            ], 'clearcut-config');

            // Published, never loaded from vendor/: the table is the
            // application's to change, and a migration that runs from here
            // would change under it on the next composer update. The date in
            // the name is replaced with the moment of publishing where the
            // application has database.migrations.update_date_on_publish on,
            // as new installs do; otherwise it stands, and still orders after
            // the framework's own tables.
            $this->publishesMigrations([
                __DIR__.'/../examples/migration_create_clearcut_jobs_table.php' => database_path('migrations/2026_01_01_000000_create_clearcut_jobs_table.php'),
                __DIR__.'/../examples/migration_add_upload_columns_to_clearcut_jobs_table.php' => database_path('migrations/2026_11_01_000000_add_upload_columns_to_clearcut_jobs_table.php'),
                __DIR__.'/../examples/migration_add_trimmed_to_clearcut_jobs_table.php' => database_path('migrations/2026_11_05_000000_add_trimmed_to_clearcut_jobs_table.php'),
            ], 'clearcut-migrations');

            // The later ones on their own too, for a table created before
            // them: publishing the whole tag again would add a second create.
            $this->publishesMigrations([
                __DIR__.'/../examples/migration_add_upload_columns_to_clearcut_jobs_table.php' => database_path('migrations/2026_11_01_000000_add_upload_columns_to_clearcut_jobs_table.php'),
            ], 'clearcut-migrations-uploads');
            $this->publishesMigrations([
                __DIR__.'/../examples/migration_add_trimmed_to_clearcut_jobs_table.php' => database_path('migrations/2026_11_05_000000_add_trimmed_to_clearcut_jobs_table.php'),
            ], 'clearcut-migrations-trimmed');

            // The rest of the examples, same reasoning: once published they are
            // application code, and each has lines to adapt before it runs.
            $this->publishes([
                __DIR__.'/../examples/ClearcutJob.php' => app_path('Models/ClearcutJob.php'),
            ], 'clearcut-models');

            $this->publishes([
                __DIR__.'/../examples/RecordingReviewController.php' => app_path('Http/Controllers/RecordingReviewController.php'),
            ], 'clearcut-controllers');

            $this->publishes([
                __DIR__.'/../examples/UploadController.php' => app_path('Http/Controllers/UploadController.php'),
            ], 'clearcut-upload-controller');

            $this->publishes([
                __DIR__.'/../examples/BrandController.php' => app_path('Http/Controllers/BrandController.php'),
            ], 'clearcut-brand-controller');

            // A file of its own rather than lines pasted into routes/api.php,
            // so the application's routes and these stay apart and the `use`
            // lines cannot collide.
            $this->publishes([
                __DIR__.'/../examples/routes.php' => base_path('routes/clearcut.php'),
            ], 'clearcut-routes');

            $this->publishes([
                __DIR__.'/../examples/ClearcutFiles.php' => app_path('Services/ClearcutFiles.php'),
            ], 'clearcut-services');

            $this->publishes([
                __DIR__.'/../examples/WatchClearcutJob.php' => app_path('Jobs/WatchClearcutJob.php'),
            ], 'clearcut-jobs');

            // Its own tag: an install from before it keeps its watch job and
            // still needs this one.
            $this->publishes([
                __DIR__.'/../examples/AutoProcessRecordings.php' => app_path('Jobs/AutoProcessRecordings.php'),
            ], 'clearcut-auto-job');

            $this->publishes([
                __DIR__.'/../examples/Commands/ClearcutProcess.php' => app_path('Console/Commands/ClearcutProcess.php'),
                __DIR__.'/../examples/Commands/ClearcutSync.php' => app_path('Console/Commands/ClearcutSync.php'),
            ], 'clearcut-commands');

            $this->commands([InstallCommand::class]);
        }
    }

    /**
     * @return array<int, string>
     */
    public function provides(): array
    {
        return [ClearcutClient::class, 'clearcut'];
    }
}
