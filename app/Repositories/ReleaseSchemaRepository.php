<?php

namespace App\Repositories;

use App\Models\Tenant\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class ReleaseSchemaRepository
{
    private function migrationTarget(Tenant $tenant): string
    {
        $database = $tenant->database();
        $name = $database->getName();
        $central = DB::connection('central')->getDatabaseName();
        if (! is_string($name) || ! preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $name)
            || in_array(strtolower($name), [strtolower($central), 'mysql', 'performance_schema', 'information_schema', 'sys'], true)) {
            throw new \UnderflowException('Tenant database names must identify a separate application schema.');
        }
        if ($database->getTemplateConnectionName() !== 'central'
            || array_diff(array_keys($database->tenantConfig()), ['username', 'password'])) {
            throw new \UnderflowException('Tenant routing overrides are not allowed on the production migration connection.');
        }

        return $name;
    }

    public function verifyActiveTarget(Tenant $tenant): void
    {
        $expected = $this->migrationTarget($tenant);
        if (DB::getDefaultConnection() !== 'tenant'
            || DB::connection('tenant')->selectOne('SELECT DATABASE() AS active_schema', [], false)?->active_schema !== $expected) {
            throw new \UnderflowException('The active tenant write connection does not match the registered database.');
        }
    }

    public function verifyRegistry(): int
    {
        return $this->inspectRegistry(false);
    }

    private function inspectRegistry(bool $verifySchema): int
    {
        $db = DB::connection('central');
        if ($db->getDriverName() === 'mysql'
            && $db->selectOne('SELECT DATABASE() AS active_schema', [], false)?->active_schema !== $db->getDatabaseName()) {
            throw new \UnderflowException('The central write connection does not match the configured database.');
        }
        $count = $db->table('tenants')->count();
        $linked = $db->table('businesses')->join('tenants', 'tenants.id', '=', 'businesses.tenant_id')
            ->distinct()->count('tenants.id');
        if (! $count || $count !== $linked || $count !== $db->table('businesses')->count()) {
            throw new \UnderflowException('Expected a nonempty one-to-one tenant and business registry. Reconcile links before migration.');
        }

        // This installation uses one MySQL server and a separate schema per business.
        $seen = [strtolower($db->getDatabaseName()) => true];
        foreach (Tenant::on('central')->lazyById(100) as $tenant) {
            $name = strtolower($this->migrationTarget($tenant));
            if (isset($seen[$name])) {
                throw new \UnderflowException('Tenant database names must be nonempty, distinct and separate from central.');
            }
            $seen[$name] = true;
            if ($verifySchema || $db->getDriverName() === 'mysql') {
                TenantContext::run($tenant, function () use ($tenant, $verifySchema) {
                    $this->verifyActiveTarget($tenant);
                    if ($verifySchema) {
                        $this->verifyMigrations('tenant', database_path('migrations/tenant'));
                        $this->verifyFinancialSchema();
                    }
                });
            }
        }
        throw_unless(count($seen) === $count + 1, \RuntimeException::class);

        return $count;
    }

    public function verifyCentral(): int
    {
        $this->verifyMigrations('central', database_path('migrations'));

        return $this->verifyRegistry();
    }

    public function verify(): int
    {
        $this->verifyMigrations('central', database_path('migrations'));

        return $this->inspectRegistry(true);
    }

    public function verifyFinancialSchema(): void
    {
        $schema = Schema::connection('tenant');
        foreach (['payments', 'invoices', 'cheques'] as $table) {
            throw_unless($schema->hasColumn($table, 'revision'), \RuntimeException::class);
        }
        throw_unless($schema->hasColumns('financial_requests', ['request_key', 'fingerprint', 'response', 'created_at']), \RuntimeException::class);
        throw_unless($schema->hasIndex('financial_requests', ['request_key'], 'unique'), \RuntimeException::class);
    }

    private function verifyMigrations(string $connection, string $directory): void
    {
        $files = glob($directory.'/*.php');
        $applied = DB::connection($connection)->table('migrations')->pluck('migration')->all();
        throw_unless($files, \RuntimeException::class);
        $pending = array_diff(array_map(fn ($file) => basename($file, '.php'), $files), $applied);
        if ($pending) {
            throw new \UnderflowException($connection.' pending migrations: '.implode(', ', $pending));
        }
    }
}
