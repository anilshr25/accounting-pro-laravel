<?php

declare(strict_types=1);

namespace App\Providers;

use App\Repositories\ReleaseSchemaRepository;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Stancl\JobPipeline\JobPipeline;
use Stancl\Tenancy\Events;
use Stancl\Tenancy\Jobs;
use Stancl\Tenancy\Listeners;

class TenancyServiceProvider extends ServiceProvider
{
    // By default, no namespace is used to support the callable array syntax.
    public static string $controllerNamespace = '';

    public function events()
    {
        return [
            // Tenant events
            Events\CreatingTenant::class => [],
            Events\TenantCreated::class => [
                JobPipeline::make([
                    Jobs\CreateDatabase::class,
                    Jobs\MigrateDatabase::class,
                    // Jobs\SeedDatabase::class,

                    // Your own jobs to prepare the tenant.
                    // Provision API keys, create S3 buckets, anything you want!

                ])->send(function (Events\TenantCreated $event) {
                    return $event->tenant;
                })->shouldBeQueued(false), // `false` by default, but you probably want to make this `true` for production.
            ],
            Events\SavingTenant::class => [],
            Events\TenantSaved::class => [],
            Events\UpdatingTenant::class => [],
            Events\TenantUpdated::class => [],
            Events\DeletingTenant::class => [],
            Events\TenantDeleted::class => [
                JobPipeline::make([
                    Jobs\DeleteDatabase::class,
                ])->send(function (Events\TenantDeleted $event) {
                    return $event->tenant;
                })->shouldBeQueued(false), // `false` by default, but you probably want to make this `true` for production.
            ],

            // Database events
            Events\DatabaseCreated::class => [],
            Events\MigratingDatabase::class => [
                static function (Events\MigratingDatabase $event): void {
                    if (app()->environment('production')) {
                        app(ReleaseSchemaRepository::class)->verifyActiveTarget($event->tenant);
                    }
                },
            ],
            Events\DatabaseMigrated::class => [],
            Events\DatabaseSeeded::class => [],
            Events\DatabaseRolledBack::class => [],
            Events\DatabaseDeleted::class => [],

            // Tenancy events
            Events\InitializingTenancy::class => [],
            Events\TenancyInitialized::class => [
                Listeners\BootstrapTenancy::class,
            ],

            Events\EndingTenancy::class => [],
            Events\TenancyEnded::class => [
                Listeners\RevertToCentralContext::class,
            ],

            Events\BootstrappingTenancy::class => [],
            Events\TenancyBootstrapped::class => [],
            Events\RevertingToCentralContext::class => [],
            Events\RevertedToCentralContext::class => [],

            // Resource syncing
            Events\SyncedResourceSaved::class => [
                Listeners\UpdateSyncedResource::class,
            ],

            // Fired only when a synced resource is changed in a different DB than the origin DB (to avoid infinite loops)
            Events\SyncedResourceChangedInForeignDatabase::class => [],
        ];
    }

    public function register()
    {
        //
    }

    public function boot()
    {
        // Stancl dispatches MigratingDatabase before Laravel applies the CLI connection.
        Event::listen(CommandStarting::class, static function (CommandStarting $event): void {
            if ($event->command !== 'tenants:migrate' || ! app()->environment('production')) {
                return;
            }

            $input = $event->input;
            $parameters = config('tenancy.migration_parameters');
            if (($parameters['--database'] ?? null) !== 'tenant'
                || ($parameters['--realpath'] ?? null) !== true
                || ($parameters['--path'] ?? null) !== [database_path('migrations/tenant')]
                || ($input->hasParameterOption('--database') && $input->getOption('database') !== 'tenant')
                || array_diff_key($parameters, array_flip(['--force', '--database', '--path', '--realpath']))
                || $input->hasParameterOption(['--path', '--schema-path', '--graceful'])) {
                throw new \RuntimeException('Production tenant migrations require the tenant connection and configured migration directory.');
            }
        });

        // Retries can skip JobProcessed and JobFailed. Start the next worker loop centrally.
        Queue::looping(static function () {
            if (tenancy()->initialized) {
                tenancy()->end();
            }
        });
        $this->bootEvents();
        $this->mapRoutes();

    }

    protected function bootEvents()
    {
        foreach ($this->events() as $event => $listeners) {
            foreach ($listeners as $listener) {
                if ($listener instanceof JobPipeline) {
                    $listener = $listener->toListener();
                }

                Event::listen($event, $listener);
            }
        }
    }

    protected function mapRoutes()
    {
        $this->app->booted(function () {
            if (file_exists(base_path('routes/tenant.php'))) {
                Route::namespace(static::$controllerNamespace)
                    ->group(base_path('routes/tenant.php'));
            }

            if (file_exists(base_path('routes/mobile.php'))) {
                Route::namespace(static::$controllerNamespace)
                    ->group(base_path('routes/mobile.php'));
            }
        });
    }
}
