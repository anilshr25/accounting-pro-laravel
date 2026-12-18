<?php

declare(strict_types=1);

namespace App\Tenancy;

final class TenantMigrationPolicy
{
    public static function configuredForProduction(): bool
    {
        $parameters = config('tenancy.migration_parameters');

        // Stancl also applies these defaults to non-interactive provisioning jobs.
        return is_array($parameters)
            && count($parameters) === 4
            && ($parameters['--force'] ?? null) === true
            && ($parameters['--database'] ?? null) === 'tenant'
            && ($parameters['--realpath'] ?? null) === true
            && ($parameters['--path'] ?? null) === [database_path('migrations/tenant')];
    }
}
