<?php

use App\Repositories\DatabaseHealthRepository;
use App\Repositories\ReleaseSchemaRepository;
use App\Services\BusinessApplicationService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('business:recover-stalled', function (BusinessApplicationService $service) {
    $service->recoverStalled();
})->purpose('Recover interrupted business approvals')->everyFiveMinutes()->withoutOverlapping(10);

Artisan::command('accounting:db-health', function (DatabaseHealthRepository $repository) {
    try {
        $threshold = config('database.connection_warning_percent');
        if (! (is_int($threshold) || is_string($threshold)) || ! preg_match('/^(?:[1-9][0-9]?|100)$/D', (string) $threshold)) {
            $this->error('Invalid MySQL warning threshold.');

            return 1;
        }
        $sample = cache()->lock('accounting:db-health:sample', 60)->get(function () use ($repository) {
            try {
                $stats = $repository->snapshot();
            } catch (Throwable) {
                $this->error('Unable to read central MySQL connection metrics.');

                return null;
            }
            if (! isset($stats['Threads_connected'], $stats['Connection_errors_max_connections'], $stats['capacity'])
                || $stats['capacity'] < 1) {
                $this->error('Invalid MySQL metrics or warning threshold.');

                return null;
            }
            $stats['percent'] = round(100 * $stats['Threads_connected'] / max(1, $stats['capacity']), 2);
            $key = 'accounting:db-health:rejected';
            try {
                $previous = cache()->get($key);
                if ($previous !== null) {
                    $previous = DatabaseHealthRepository::counter($previous);
                }
                throw_unless(cache()->put($key, $stats['Connection_errors_max_connections'], 600), RuntimeException::class);
            } catch (Throwable) {
                $this->error('Cannot persist the MySQL health baseline.');

                return null;
            }

            return [$stats, $previous];
        });
    } catch (Throwable) {
        $this->error('Unable to lock the MySQL health monitor.');

        return 1;
    }
    if (! is_array($sample)) {
        if ($sample === false) {
            $this->error('Another MySQL health sample is running.');
        }

        return 1;
    }
    [$stats, $previous] = $sample;
    $rejected = $stats['Connection_errors_max_connections'];
    $stats['new_rejections'] = $previous === null ? 0 : max(0, $rejected - $previous);
    $this->line(json_encode($stats, JSON_THROW_ON_ERROR));
    if (100 * $stats['Threads_connected'] >= $stats['capacity'] * (int) $threshold || $stats['new_rejections'] > 0) {
        logger()->warning('MySQL connection pressure', $stats);

        return 1;
    }

    return 0;
})->purpose('Check central MySQL connection capacity and rejected connections')->everyMinute()->withoutOverlapping(5);

Artisan::command('accounting:release-check {--schema-only} {--preflight} {--central-only} {--origin=*} {--api-origin=}', function (ReleaseSchemaRepository $schemas) {
    if ($this->option('central-only') && $this->option('preflight')) {
        $this->error('Choose one release phase.');

        return 1;
    }
    if ($this->option('schema-only') && ($this->option('central-only') || $this->option('preflight') || $this->option('origin') || $this->option('api-origin'))) {
        $this->error('Cannot skip production settings for preflight or origin checks.');

        return 1;
    }
    if (! $this->option('schema-only')) {
        $queue = config('queue.default');
        $migration = config('tenancy.migration_parameters');
        $origins = config('cors.allowed_origins');
        $httpsOrigin = static fn ($url) => is_string($url) && filter_var($url, FILTER_VALIDATE_URL)
            && preg_match('~^https://[a-z0-9.-]+(:[0-9]+)?$~iD', $url);
        $cookies = config('session.context_cookies');
        $checks = [
            'Expected API origin' => $this->option('api-origin') === null || $this->option('api-origin') === config('app.url'),
            'Required portal and tenant origins' => ! array_diff($this->option('origin'), $origins),
            'Production mode and debug disabled' => app()->environment('production') && ! config('app.debug'),
            'Encryption key' => filled(config('app.key')),
            'HTTPS API URL' => $httpsOrigin(config('app.url')),
            'Trusted browser origins' => count(array_unique(array_filter($origins, $httpsOrigin))) >= 2
                && ! array_diff($origins, array_filter($origins, $httpsOrigin)) && config('cors.supports_credentials'),
            'Central and tenant migration isolation' => config('database.default') === 'central'
                && config('tenancy.database.central_connection') === 'central'
                && ($migration['--database'] ?? null) === 'tenant'
                && ($migration['--realpath'] ?? false) && ($migration['--path'] ?? []) === [database_path('migrations/tenant')],
            'Provisioning retry window' => ! in_array($queue, ['database', 'redis'], true)
                || (int) config("queue.connections.$queue.retry_after") > 300,
            'Secure isolated sessions' => config('session.secure') && config('session.http_only') && count(array_unique(array_filter($cookies))) === 3,
            'Persistent session and cache' => in_array(config('session.driver'), ['redis', 'database'], true) && in_array(config('cache.default'), ['redis', 'database'], true),
            'Background queue' => in_array(config('queue.default'), ['redis', 'database', 'sqs'], true),
            'CAPTCHA' => config('recaptcha.enabled') && filled(config('recaptcha.secret_key')),
        ];
        $failures = array_keys(array_filter($checks, fn ($ok) => ! $ok));
        foreach ($failures as $failure) {
            $this->error($failure);
        }
        if ($failures) {
            return 1;
        }
    }
    try {
        if ($this->option('preflight')) {
            $count = $schemas->verifyRegistry();
            $this->info("Verified release settings and $count linked tenants.");

            return 0;
        }
        if ($this->option('central-only')) {
            $count = $schemas->verifyCentral();
            $this->info("Verified central migrations and $count linked tenants.");

            return 0;
        }
        $count = $schemas->verify();
    } catch (UnderflowException $e) {
        $this->error($e->getMessage());

        return 1;
    } catch (Throwable) {
        $this->error('Cannot verify central or tenant migrations and financial schema. Check connectivity and migration status.');

        return 1;
    }
    $this->info("Verified central migrations and $count tenant schemas.");

    return $count > 0 ? 0 : 1;
})->purpose('Verify production settings and registered business schemas without writing data');
