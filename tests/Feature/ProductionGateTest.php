<?php

namespace Tests\Feature;

use App\Models\Tenant\Tenant;
use App\Repositories\ReleaseSchemaRepository;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Stancl\Tenancy\Events\MigratingDatabase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Tests\TestCase;

class ProductionGateTest extends TestCase
{
    public function test_production_command_rejects_migration_target_overrides(): void
    {
        $this->app['env'] = 'production';
        $definition = Artisan::all()['tenants:migrate']->getDefinition();
        $start = static function (array $options) use ($definition) {
            $input = new ArrayInput($options, $definition);
            event(new CommandStarting('tenants:migrate', $input, new NullOutput));
        };
        $start(['--database' => 'tenant']);
        $start(['--tenants' => ['alpha']]);
        foreach ([['--database' => 'central'], ['--path' => ['database/migrations']], ['--schema-path' => 'other.sql'], ['--graceful' => true]] as $options) {
            try {
                $start($options);
                $this->fail('Migration override accepted');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('Production tenant migrations', $e->getMessage());
            }
        }
    }

    public function test_preflight_and_tenant_command_reject_the_same_unsafe_defaults(): void
    {
        $this->app['env'] = 'production';
        $defaults = config('tenancy.migration_parameters');
        $definition = Artisan::all()['tenants:migrate']->getDefinition();
        foreach ([['--force' => false], ['--realpath' => 'false'], ['--schema-path' => 'other.sql'], ['--graceful' => true]] as $options) {
            config(['tenancy.migration_parameters' => $options + $defaults]);
            $this->artisan('accounting:release-check --preflight')
                ->expectsOutput('Central and tenant migration isolation')->assertFailed();

            try {
                event(new CommandStarting('tenants:migrate', new ArrayInput([], $definition), new NullOutput));
                $this->fail('Unsafe tenant migration defaults accepted');
            } catch (\RuntimeException $exception) {
                $this->assertStringContainsString('Production tenant migrations', $exception->getMessage());
            }
        }
    }

    public function test_invalid_threshold_cannot_consume_health_baseline(): void
    {
        cache()->put('accounting:db-health:rejected', 7, 600);
        foreach (['80abc', '80.5', true, 0, 101] as $value) {
            config(['database.connection_warning_percent' => $value]);
            $this->artisan('accounting:db-health')->expectsOutput('Invalid MySQL warning threshold.')->assertFailed();
            $this->assertSame(7, cache()->get('accounting:db-health:rejected'));
        }
    }

    public function test_concurrent_health_check_preserves_baseline(): void
    {
        $lock = cache()->lock('accounting:db-health:sample', 60);
        $this->assertTrue($lock->get());
        try {
            cache()->put('accounting:db-health:rejected', 8, 600);
            $this->artisan('accounting:db-health')->expectsOutput('Another MySQL health sample is running.')->assertFailed();
            $this->assertSame(8, cache()->get('accounting:db-health:rejected'));
        } finally {
            $lock->release();
        }
    }

    public function test_registry_must_be_nonempty_and_linked_in_both_directions(): void
    {
        config(['database.connections.central' => ['driver' => 'sqlite', 'database' => ':memory:']]);
        DB::purge('central');
        $db = DB::connection('central');
        $db->statement('CREATE TABLE tenants (id TEXT PRIMARY KEY)');
        $db->statement('CREATE TABLE businesses (tenant_id TEXT)');
        $repo = new ReleaseSchemaRepository;
        foreach ([[], ['alpha'], ['alpha', 'beta']] as $links) {
            $db->table('businesses')->delete();
            foreach ($links as $id) {
                $db->table('businesses')->insert(['tenant_id' => $id]);
            }
            try {
                $repo->verifyRegistry();
                $this->fail('Invalid registry passed');
            } catch (\UnderflowException $error) {
                $this->assertStringContainsString('registry', $error->getMessage());
            }
            if (! $links) {
                $db->table('tenants')->insert(['id' => 'alpha']);
                $db->table('tenants')->insert(['id' => 'beta']);
            } elseif (count($links) === 1) {
                $db->table('tenants')->where('id', 'beta')->delete();
            }
        }
        $db->table('businesses')->where('tenant_id', 'beta')->delete();
        $this->assertSame(1, $repo->verifyRegistry());
    }

    public function test_tenants_cannot_migrate_central_or_share_a_database(): void
    {
        config(['database.connections.central' => ['driver' => 'sqlite', 'database' => ':memory:']]);
        DB::purge('central');
        $db = DB::connection('central');
        $db->statement('CREATE TABLE tenants (id TEXT PRIMARY KEY, data TEXT)');
        $db->statement('CREATE TABLE businesses (tenant_id TEXT)');
        foreach (['alpha', 'beta'] as $id) {
            $db->table('tenants')->insert(['id' => $id]);
            $db->table('businesses')->insert(['tenant_id' => $id]);
        }
        foreach ([':memory:', 'tenant_alpha', ' '] as $name) {
            $db->table('tenants')->where('id', 'beta')->update(['data' => json_encode(['tenancy_db_name' => $name])]);
            try {
                (new ReleaseSchemaRepository)->verifyRegistry();
                $this->fail('Unsafe tenant database accepted');
            } catch (\UnderflowException $e) {
                $this->assertStringContainsString('database names', $e->getMessage());
            }
        }
    }

    public function test_registry_rejects_database_routing_overrides(): void
    {
        config(['database.connections.central' => ['driver' => 'sqlite', 'database' => ':memory:']]);
        DB::purge('central');
        $db = DB::connection('central');
        $db->statement('CREATE TABLE tenants (id TEXT PRIMARY KEY, data TEXT)');
        $db->statement('CREATE TABLE businesses (tenant_id TEXT)');
        $db->table('tenants')->insert(['id' => 'alpha']);
        $db->table('businesses')->insert(['tenant_id' => 'alpha']);
        foreach (['connection', 'url', 'host', 'database', 'write', 'unix_socket'] as $key) {
            $db->table('tenants')->update(['data' => json_encode(['tenancy_db_'.$key => 'other'])]);
            try {
                (new ReleaseSchemaRepository)->verifyRegistry();
                $this->fail('Unexpected database routing was accepted');
            } catch (\UnderflowException $e) {
                $this->assertStringContainsString('routing overrides', $e->getMessage());
            }
        }
    }

    public function test_production_migration_event_checks_actual_write_schema(): void
    {
        $tenant = new Tenant(['id' => 'alpha']);
        $central = \Mockery::mock(Connection::class);
        $central->shouldReceive('getDatabaseName')->andReturn('central');
        $db = \Mockery::mock(Connection::class);
        DB::shouldReceive('connection')->with('central')->andReturn($central);
        DB::shouldReceive('getDefaultConnection')->andReturn('tenant');
        DB::shouldReceive('connection')->with('tenant')->andReturn($db);
        $db->shouldReceive('selectOne')->with('SELECT DATABASE() AS active_schema', [], false)->twice()
            ->andReturn((object) ['active_schema' => 'tenant_alpha'], (object) ['active_schema' => 'tenant_beta']);
        $this->app['env'] = 'production';
        event(new MigratingDatabase($tenant));
        $this->expectException(\UnderflowException::class);
        $this->expectExceptionMessage('active tenant write connection');
        event(new MigratingDatabase($tenant));
    }

    public function test_pressure_gate_uses_actual_utilization_before_rounding(): void
    {
        config(['database.connection_warning_percent' => 80]);
        $db = \Mockery::mock(Connection::class);
        DB::shouldReceive('connection')->with('central')->andReturn($db);
        $db->shouldReceive('selectOne')->andReturn((object) ['capacity' => 25000]);
        $db->shouldReceive('select')->andReturn([
            (object) ['Variable_name' => 'Threads_connected', 'Value' => 19999],
            (object) ['Variable_name' => 'Connection_errors_max_connections', 'Value' => 0],
        ]);
        $this->artisan('accounting:db-health')->assertSuccessful();
    }

    public function test_numeric_redis_baselines_and_invalid_capacity(): void
    {
        cache()->put('accounting:db-health:rejected', '7', 600);
        $db = \Mockery::mock(Connection::class);
        DB::shouldReceive('connection')->with('central')->andReturn($db);
        $db->shouldReceive('select')->twice()->andReturn([
            (object) ['Variable_name' => 'Threads_connected', 'Value' => '10'],
            (object) ['Variable_name' => 'Connection_errors_max_connections', 'Value' => '7'],
        ]);
        $db->shouldReceive('selectOne')->twice()->andReturn((object) ['capacity' => '100'], (object) ['capacity' => '100invalid']);
        $this->artisan('accounting:db-health')->assertSuccessful();
        $this->artisan('accounting:db-health')->expectsOutput('Unable to read central MySQL connection metrics.')->assertFailed();
    }

    public function test_missing_central_migrations_block_tenant_phase(): void
    {
        config(['database.connections.central' => ['driver' => 'sqlite', 'database' => ':memory:']]);
        DB::purge('central');
        DB::connection('central')->statement('CREATE TABLE migrations (migration TEXT)');
        $this->expectException(\UnderflowException::class);
        $this->expectExceptionMessage('central pending migrations');
        (new ReleaseSchemaRepository)->verifyCentral();
    }

    public function test_financial_replay_requires_a_unique_request_key(): void
    {
        config(['database.connections.tenant' => ['driver' => 'sqlite', 'database' => ':memory:']]);
        DB::purge('tenant');
        $db = DB::connection('tenant');
        foreach (['payments', 'invoices', 'cheques'] as $table) {
            $db->statement("CREATE TABLE $table (revision INTEGER)");
        }
        $db->statement('CREATE TABLE financial_requests (request_key TEXT, fingerprint TEXT, response TEXT, created_at TEXT)');
        $db->statement('CREATE INDEX ordinary_key ON financial_requests (request_key)');
        $repo = new ReleaseSchemaRepository;
        try {
            $repo->verifyFinancialSchema();
            $this->fail('Nonunique replay key accepted');
        } catch (\RuntimeException $error) {
            $this->assertSame(\RuntimeException::class, $error::class);
        }
        $db->statement('CREATE UNIQUE INDEX unique_key ON financial_requests (request_key)');
        $repo->verifyFinancialSchema();
    }

    public function test_invalid_health_sample_does_not_reset_the_baseline(): void
    {
        cache()->put('accounting:db-health:rejected', 7, 600);
        $db = \Mockery::mock(Connection::class);
        DB::shouldReceive('connection')->with('central')->andReturn($db);
        $db->shouldReceive('select')->once()->andReturn([
            (object) ['Variable_name' => 'Threads_connected', 'Value' => 'unavailable'],
            (object) ['Variable_name' => 'Connection_errors_max_connections', 'Value' => 9],
        ]);
        $this->artisan('accounting:db-health')->expectsOutput('Unable to read central MySQL connection metrics.')->assertFailed();
        $this->assertSame(7, cache()->get('accounting:db-health:rejected'));
    }

    public function test_preflight_cannot_skip_settings(): void
    {
        $this->artisan('accounting:release-check --preflight --schema-only')->assertFailed();
        $this->artisan('accounting:release-check --preflight --origin=https://tenant.example.test --api-origin=https://api.example.test')
            ->expectsOutput('Expected API origin')
            ->expectsOutput('Required portal and tenant origins')
            ->assertFailed();
        config(['queue.default' => 'database', 'queue.connections.database.retry_after' => 300]);
        $this->artisan('accounting:release-check --preflight')->expectsOutput('Provisioning retry window')->assertFailed();
    }
}
