<?php

namespace Tests\Feature;

use App\Models\Tenant\Tenant;
use App\Tenancy\DatabaseCacheBootstrapper;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantPool;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

class TenantConnectionTest extends TestCase
{
    public function test_exception_releases_tenant_and_restores_central_connection(): void
    {
        try {
            TenantContext::run(new Tenant(['id' => 'alpha']), function () {
                $this->assertSame('tenant', DB::getDefaultConnection());
                DB::connection('tenant');
                throw new RuntimeException('test exception');
            });
            $this->fail();
        } catch (RuntimeException $e) {
            $this->assertSame('test exception', $e->getMessage());
        }
        $this->assertNull(tenant());
        $this->assertSame('central', DB::getDefaultConnection());
        $this->assertArrayNotHasKey('tenant', DB::getConnections());
        $this->assertNull(config('database.connections.tenant'));
    }

    public function test_database_cache_is_scoped_and_restored(): void
    {
        config(['database.connections.central' => ['driver' => 'sqlite', 'database' => ':memory:'], 'cache.default' => 'database', 'cache.stores.database.table' => 'cache']);
        DB::purge('central');
        DB::connection('central')->statement('CREATE TABLE cache (key TEXT PRIMARY KEY, value TEXT, expiration INTEGER)');
        cache()->put('example', 'central', 60);
        $cache = new DatabaseCacheBootstrapper;
        foreach (['alpha', 'beta', 'alpha'] as $i => $id) {
            $cache->bootstrap(new Tenant(['id' => $id]));
            $this->assertSame($i === 2 ? 'alpha' : null, cache()->get('example'));
            cache()->put('example', $id, 60);
            $cache->revert();
            $this->assertSame('central', cache()->get('example'));
        }
    }

    public function test_pool_uses_only_mapped_schema_and_fails_on_incomplete_credentials(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'pool');
        try {
            file_put_contents($file, json_encode(['tenant_alpha' => ['username' => 'alpha', 'password' => 'dummy'], 'tenant_beta' => []]));
            config(['database.tenant_pool.accounts_file' => $file]);
            foreach (['gamma', 'alpha', 'beta'] as $id) {
                config(['database.connections.tenant' => ['database' => 'tenant_'.$id, 'driver' => 'mysql', 'username' => 'direct']]);
                if ($id === 'beta') {
                    $this->expectException(RuntimeException::class);
                }
                TenantPool::configure();
                $this->assertSame($id === 'alpha' ? 'alpha' : 'direct', config('database.connections.tenant.username'));
            }
        } finally {
            unlink($file);
        }
    }

    public function test_infrastructure_connections_remain_central(): void
    {
        foreach (['cache.stores.database.connection', 'cache.stores.database.lock_connection', 'session.connection', 'queue.connections.database.connection', 'queue.failed.database', 'queue.batching.database'] as $key) {
            $this->assertSame('central', config($key), $key);
        }
    }

    public function test_monitor_warns_on_pressure_and_new_rejections_only(): void
    {
        config(['database.connection_warning_percent' => 80]);
        $connection = \Mockery::mock(Connection::class);
        DB::shouldReceive('connection')->with('central')->andReturn($connection);
        $connection->shouldReceive('selectOne')->andReturn((object) ['capacity' => 100]);
        $connection->shouldReceive('select')->andReturnUsing(function () {
            static $samples = [[20, 4], [80, 4], [10, 5], [10, 5]];
            [$active,$rejected] = array_shift($samples);

            return [
                (object) ['Variable_name' => 'Threads_connected', 'Value' => $active],
                (object) ['Variable_name' => 'Connection_errors_max_connections', 'Value' => $rejected],
            ];
        });
        foreach ([0, 1, 1, 0] as $expected) {
            $this->artisan('accounting:db-health')->assertExitCode($expected);
        }
    }
}
