<?php

namespace App\Repositories;

use App\Models\Tenant\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class ReleaseSchemaRepository
{
    public function verify(): int
    {
        $this->verifyMigrations('central', database_path('migrations'));
        $count = 0;
        foreach (Tenant::on('central')->lazyById(100) as $tenant) {
            TenantContext::run($tenant, function () {
                $this->verifyMigrations('tenant', database_path('migrations/tenant'));
                $schema = Schema::connection('tenant');
                foreach (['payments', 'invoices', 'cheques'] as $table) {
                    throw_unless($schema->hasColumn($table, 'revision'), \RuntimeException::class);
                }
                throw_unless($schema->hasColumns('financial_requests', ['request_key', 'fingerprint', 'response', 'created_at']), \RuntimeException::class);
            });
            $count++;
        }

        return $count;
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
