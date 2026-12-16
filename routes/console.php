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
    $stats = $repository->snapshot();
    $stats['percent'] = round(100 * $stats['Threads_connected'] / max(1, $stats['capacity']), 2);
    $key = 'accounting:db-health:rejected';
    $previous = cache()->get($key);
    $rejected = $stats['Connection_errors_max_connections'];
    cache()->put($key, $rejected, 600);
    $stats['new_rejections'] = $previous === null ? 0 : max(0, $rejected - $previous);
    $this->line(json_encode($stats, JSON_THROW_ON_ERROR));
    if ($stats['percent'] >= config('database.connection_warning_percent') || $stats['new_rejections'] > 0) {
        logger()->warning('MySQL connection pressure', $stats);

        return 1;
    }

    return 0;
})->purpose('Check central MySQL connection capacity and rejected connections')->everyMinute()->withoutOverlapping(5);

Artisan::command('accounting:release-check {--schema-only}', function (ReleaseSchemaRepository $schemas) {
    if (! $this->option('schema-only')) {
        $cookies = config('session.context_cookies');
        $checks = [
            'Production mode and debug disabled' => app()->environment('production') && ! config('app.debug'),
            'Encryption key' => filled(config('app.key')),
            'HTTPS API URL' => str_starts_with((string) config('app.url'), 'https://'),
            'Trusted browser origins' => filled(config('cors.allowed_origins')) && ! in_array('*', config('cors.allowed_origins'), true),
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
