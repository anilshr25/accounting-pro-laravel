<?php

namespace Tests\Feature;

use App\Repositories\ReleaseSchemaRepository;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ProductionGateTest extends TestCase
{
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
