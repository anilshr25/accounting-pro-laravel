<?php

namespace Tests\Feature;

use App\Helpers\TenantAccessService;
use App\Http\Controllers\Tenant\Ledger\LedgerController;
use App\Http\Middleware\CheckPermission;
use App\Jobs\Admin\ProvisionApprovedBusiness;
use App\Models\AdminUser\AdminUser;
use App\Models\OwnerUser\OwnerUser;
use App\Models\User\User;
use App\Repositories\StaffMembershipRepository;
use App\Services\BusinessApplicationService;
use App\Services\LoginVerification;
use App\Services\OwnerUser\OwnerUserService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\URL;
use PHPUnit\Framework\Attributes\DataProvider;
use Stancl\Tenancy\Events\TenantCreated;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class BusinessAccessTest extends TestCase
{
    private $db;

    private OwnerUser $owner;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.central' => ['driver' => 'sqlite', 'database' => ':memory:'],
            'tenancy.database.central_connection' => 'central']);
        DB::purge('central');
        $this->db = DB::connection('central');
        foreach ([
            'owner_users (id integer primary key, email text, last_tenant_id text, is_active integer, deleted_at text, updated_at text)',
            'admin_users (id integer primary key, email text)',
            'domains (id integer primary key, tenant_id text)',
            'tenants (id text primary key, data text, created_at text, updated_at text)',
            'businesses (id integer primary key, tenant_id text unique, name text, email text unique, slug text unique, phone text, pan_no text, address text, status text, deleted_at text, created_at text, updated_at text)',
            'business_owners (business_id integer, owner_user_id integer, is_primary integer, created_at text, updated_at text)',
            'users (id integer primary key, name text, email text unique, last_tenant_id text, password text, is_active integer, created_at text, updated_at text)',
            'roles (id integer primary key, tenant_id text, name text, guard_name text, created_at text, updated_at text)',
            'tenant_user (tenant_id text, user_id integer, role_id integer, is_active integer, created_at text, updated_at text, primary key(tenant_id,user_id))',
            'permissions (id integer primary key, name text, type text)',
            'role_permissions (role_id integer, permission_id integer)',
        ] as $schema) {
            $this->db->statement('create table '.$schema);
        }
        (require database_path('migrations/2026_12_16_000001_create_business_applications_table.php'))->up();
        (require database_path('migrations/2026_12_16_000003_extend_business_reviews.php'))->up();
        (require database_path('migrations/2026_12_16_000004_harden_business_access.php'))->up();
        (require database_path('migrations/2026_12_16_000005_business_review_outcomes.php'))->up();
        $this->owner = new OwnerUser(['email' => 'owner@example.test', 'is_active' => true]);
        $this->owner->id = 1;
        $this->db->table('owner_users')->insert($this->owner->getAttributes());
        $this->actingAs($this->owner, 'owner');
        Bus::fake();
        Event::fake([TenantCreated::class]);
    }

    public function test_legacy_import_is_atomic_repeatable_and_owner_scoped(): void
    {
        $this->db->statement('alter table tenants add column owner_user_id integer');
        $this->db->statement('alter table domains add column domain text');
        $this->db->table('owner_users')->insert(['id' => 2, 'email' => 'second@example.test', 'is_active' => true]);
        $rows = [];
        foreach (['demo', 'rcs', 'tmart', 'tbrothers'] as $index => $id) {
            $owner = $index === 0 ? 1 : 2;
            $this->db->table('tenants')->insert(['id' => $id, 'owner_user_id' => $index === 0 ? 1 : null, 'data' => json_encode(['owner_user_id' => $owner, 'tenancy_db_name' => 'existing_'.$id])]);
            $this->db->table('domains')->insert(['tenant_id' => $id, 'domain' => $id.'.test']);
            $rows[] = ['tenant_id' => $id, 'domain' => $id.'.test', 'name' => $id, 'email' => $id.'@example.test', 'status' => 'active', 'owner_user_id' => $owner];
        }
        $before = $this->db->table('tenants')->orderBy('id')->get();
        $file = tempnam(sys_get_temp_dir(), 'legacy');
        try {
            $single = $file.'.single';
            $this->artisan('accounting:link-legacy', ['--domain' => 'missing.test'])->assertFailed();
            $this->artisan('accounting:link-legacy', ['--domain' => 'rcs.test', '--export' => $single])->assertSuccessful();
            $this->assertSame(['rcs'], array_column(json_decode(file_get_contents($single), true), 'tenant_id'));
            unlink($single);
            $export = $file.'.json';
            $this->artisan('accounting:link-legacy', ['--export' => $export])->assertSuccessful();
            $template = json_decode(file_get_contents($export), true);
            $this->assertSame([1, 2, 2, 2], array_column($template, 'owner_user_id'));
            $this->assertSame('inactive', $template[0]['status']);
            $this->artisan('accounting:link-legacy', ['file' => $export, '--apply' => true])->assertFailed();
            $this->artisan('accounting:link-legacy', ['--export' => $export])->assertFailed();
            unlink($export);
            $this->db->statement('drop table business_applications');
            file_put_contents($file, json_encode($rows));
            $this->artisan('accounting:link-legacy', ['file' => $file])->assertSuccessful();
            $this->assertSame(0, $this->db->table('businesses')->count());
            $apply = ['file' => $file, '--apply' => true];
            $this->db->table('tenants')->where('id', 'tbrothers')->update(['owner_user_id' => 1]);
            $this->artisan('accounting:link-legacy', $apply)->assertFailed();
            $this->assertSame(0, $this->db->table('businesses')->count());
            $this->assertSame(0, $this->db->table('business_owners')->count());
            $this->db->table('tenants')->where('id', 'tbrothers')->update(['owner_user_id' => null]);
            $this->artisan('accounting:link-legacy', $apply)->assertSuccessful();
            $this->artisan('accounting:link-legacy', $apply)->expectsOutput('Linked 0 of 4 existing tenants.')->assertSuccessful();
        } finally {
            unlink($file);
        }
        $this->artisan('accounting:link-legacy')->expectsOutput('0 unlinked tenants.')->assertSuccessful();
        (require database_path('migrations/2026_12_16_000001_create_business_applications_table.php'))->up();
        (require database_path('migrations/2026_12_16_000003_extend_business_reviews.php'))->up();
        $this->assertEquals($before, $this->db->table('tenants')->orderBy('id')->get());
        $this->assertSame(4, $this->db->table('business_owners')->count());
        $this->assertSame(['demo'], $this->owner->businesses()->pluck('tenant_id')->all());
        $this->assertEqualsCanonicalizing(['rcs', 'tmart', 'tbrothers'], OwnerUser::findOrFail(2)->businesses()->pluck('tenant_id')->all());
        Event::assertNotDispatched(TenantCreated::class);
        Bus::assertNothingDispatched();
        $this->admin();
        $this->getJson('http://localhost/api/admin/business')->assertOk()->assertJsonCount(4, 'data');
        $this->getJson('http://localhost/api/admin/business-applications')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_shared_legacy_owner_selection_preserves_demo_and_staff(): void
    {
        $this->db->statement('alter table tenants add column owner_user_id integer');
        $this->db->statement('alter table domains add column domain text');
        $rows = [];
        foreach ([1 => 'accounting', 2 => 'rcs', 3 => 'tbrothers', 4 => 'demo'] as $id => $tenant) {
            if ($id !== 1) {
                $this->db->table('owner_users')->insert(['id' => $id, 'email' => $tenant.'@example.test', 'is_active' => true]);
            }
            $domain = $tenant.'-api.example.test';
            $this->db->table('tenants')->insert(['id' => $tenant, 'data' => json_encode(['owner_user_id' => $id, 'tenancy_db_name' => 'existing_'.$tenant])]);
            $this->db->table('domains')->insert(['tenant_id' => $tenant, 'domain' => $domain]);
            $this->db->table('tenant_user')->insert(['tenant_id' => $tenant, 'user_id' => 7, 'role_id' => $id, 'is_active' => $id !== 4]);
            $rows[] = ['tenant_id' => $tenant, 'domain' => $domain, 'owner_user_id' => $id, 'name' => $id === 1 ? 'T Mart' : $tenant, 'email' => 'contact@'.$domain, 'status' => 'active'];
        }
        $staff = $this->db->table('tenant_user')->orderBy('tenant_id')->get();
        $tenants = $this->db->table('tenants')->orderBy('id')->get();
        $file = tempnam(sys_get_temp_dir(), 'share');
        try {
            file_put_contents($file, json_encode($rows));
            $args = ['file' => $file, '--share-domain' => array_slice(array_column($rows, 'domain'), 0, 3)];
            $command = 'accounting:link-legacy';
            $this->artisan($command, $args + ['--shared-owner' => '4'])->assertFailed();
            $this->artisan($command, $args)->expectsQuestion('Which owner ID should manage the selected businesses?', '2')->expectsOutput('Would link 4 of 4 existing tenants.')->assertSuccessful();
            $apply = $args + ['--shared-owner' => '2', '--apply' => true];
            $question = 'Create these business links with only the displayed login owners?';
            $this->artisan($command, $apply)->expectsConfirmation($question, 'no')->assertFailed();
            $this->assertSame(0, $this->db->table('businesses')->count());
            $this->artisan($command, $apply)->expectsConfirmation($question, 'yes')->assertSuccessful();
            $this->artisan($command, $apply)->expectsConfirmation($question, 'yes')->expectsOutput('Linked 0 of 4 existing tenants.')->assertSuccessful();
            $this->artisan($command, $args + ['--shared-owner' => '3'])->assertFailed();
        } finally {
            unlink($file);
        }
        $this->assertEquals($staff, $this->db->table('tenant_user')->orderBy('tenant_id')->get());
        $this->assertEquals($tenants, $this->db->table('tenants')->orderBy('id')->get());
        $this->assertSame(4, $this->db->table('business_owners')->count());
        $this->assertEqualsCanonicalizing(['accounting', 'rcs', 'tbrothers'], OwnerUser::findOrFail(2)->businesses()->pluck('tenant_id')->all());
        $this->assertSame(['demo'], OwnerUser::findOrFail(4)->businesses()->pluck('tenant_id')->all());
        $this->assertSame(0, $this->owner->businesses()->count());
        Event::assertNotDispatched(TenantCreated::class);
        Bus::assertNothingDispatched();
    }

    private function requestBusiness(): void
    {
        $this->postJson('http://localhost/api/owner/business-applications', ['name' => 'Book Store', 'email' => 'books@example.test'])->assertCreated();
        $this->getJson('http://localhost/api/owner/business-applications')->assertOk()->assertJsonPath('data.0.status', 'pending');
        $this->assertSame(0, $this->db->table('tenants')->count());
        Bus::assertNothingDispatched();
    }

    private function admin(): void
    {
        $admin = new AdminUser;
        $admin->id = 7;
        $admin->is_active = true;
        $this->actingAs($admin, 'admin');
    }

    public function test_approval_is_admin_only_and_replay_safe(): void
    {
        $this->requestBusiness();
        $path = 'http://localhost/api/admin/business-applications/1/approve';
        $this->postJson($path)->assertUnauthorized();
        $this->admin();
        $this->getJson('http://localhost/api/admin/business-applications')->assertOk()->assertJsonPath('data.0.owner_email', 'owner@example.test');
        $this->postJson($path)->assertAccepted();
        $this->postJson($path)->assertConflict();
        Bus::assertDispatchedTimes(ProvisionApprovedBusiness::class, 1);
        $service = app(BusinessApplicationService::class);
        $service->provision(1);
        $service->provision(1);
        $this->assertSame(1, $this->db->table('tenants')->count());
        $this->assertSame(1, $this->db->table('businesses')->count());
        $this->assertDatabaseHas('business_owners', ['business_id' => 1, 'owner_user_id' => 1, 'is_primary' => 1], 'central');
        $this->assertDatabaseHas('business_applications', ['status' => 'approved', 'reviewed_by' => 7], 'central');
    }

    public function test_duplicate_request_and_rejection_create_no_database(): void
    {
        $this->requestBusiness();
        $this->postJson('http://localhost/api/owner/business-applications', ['name' => 'Book Store', 'email' => 'other@example.test'])->assertUnprocessable();
        $this->admin();
        $this->postJson('http://localhost/api/admin/business-applications/1/reject', ['reason' => 'Correct the registration details'])->assertOk();
        $this->postJson('http://localhost/api/admin/business-applications/1/approve')->assertConflict();
        $this->assertSame(0, $this->db->table('tenants')->count());
        Bus::assertNothingDispatched();
    }

    public function test_memberships_are_atomic_and_removal_preserves_other_access(): void
    {
        foreach (['a', 'b'] as $i => $id) {
            $this->db->table('tenants')->insert(['id' => $id]);
            $this->db->table('businesses')->insert(['id' => $i + 1, 'tenant_id' => $id, 'status' => 'active']);
            $this->db->table('business_owners')->insert(['owner_user_id' => 1, 'business_id' => $i + 1]);
        }
        $this->withSession(['tenant_id' => 'a']);
        $payload = ['email' => 'staff@example.test', 'name' => 'Staff', 'password' => 'test-password',
            'memberships' => [['tenant_id' => 'a', 'role' => 'Manager'], ['tenant_id' => 'c', 'role' => 'Viewer']]];
        $this->postJson('http://localhost/api/owner/user', $payload)->assertForbidden();
        $this->assertSame(0, $this->db->table('users')->count());
        $payload['memberships'][1]['tenant_id'] = 'b';
        $this->postJson('http://localhost/api/owner/user', $payload)->assertOk();
        $this->assertSame(2, $this->db->table('tenant_user')->count());
        $this->db->table('permissions')->insert(['id' => 1, 'name' => 'invoice', 'type' => 'view']);
        $version = $this->getJson('http://localhost/api/owner/user/1')->assertOk()->json('data.access_version');
        $this->putJson('http://localhost/api/owner/user/1', ['tenant_id' => 'a', 'name' => 'Staff', 'role' => 'Manager', 'access_version' => $version, 'permission_ids' => [1]])->assertOk();
        $this->assertDatabaseMissing('role_permissions', ['role_id' => 1], 'central');
        $this->assertSame(1, $this->db->table('role_permissions')->count());
        $this->getJson('http://localhost/api/owner/user/1/businesses')->assertOk()->assertJsonCount(2, 'data.memberships.data');
        $this->db->table('business_owners')->where('business_id', 2)->update(['owner_user_id' => 2]);
        $this->getJson('http://localhost/api/owner/user/1/businesses')->assertOk()->assertJsonCount(1, 'data.memberships.data');
        $this->deleteJson('http://localhost/api/owner/user/1')->assertOk();
        $this->assertDatabaseMissing('tenant_user', ['tenant_id' => 'a'], 'central');
        $this->assertDatabaseHas('tenant_user', ['user_id' => 1, 'tenant_id' => 'b', 'is_active' => 1], 'central');
        $this->assertSame(1, $this->db->table('users')->count());
        $this->postJson('http://localhost/api/owner/user', ['existing' => true, 'email' => $payload['email'], 'memberships' => [$payload['memberships'][0]]])->assertOk();
        $this->assertSame(1, $this->db->table('users')->count());
    }

    public function test_inactive_owner_cannot_receive_a_provisioned_business(): void
    {
        $this->requestBusiness();
        $this->admin();
        $this->postJson('http://localhost/api/admin/business-applications/1/approve')->assertAccepted();
        $this->db->table('owner_users')->update(['is_active' => 0]);
        try {
            app(BusinessApplicationService::class)->provision(1);
            $this->fail('Inactive owner was accepted');
        } catch (ModelNotFoundException) {
            $this->assertDatabaseHas('business_applications', ['status' => 'failed'], 'central');
            $this->assertSame(0, $this->db->table('tenants')->count());
            $this->assertSame(0, $this->db->table('business_owners')->count());
            $this->postJson('http://localhost/api/admin/business-applications/1/close')->assertOk();
            $this->assertDatabaseHas('business_applications', ['status' => 'closed', 'reserved_slug' => null], 'central');
        }
    }

    public function test_staff_can_only_select_active_memberships_and_never_review_requests(): void
    {
        auth('owner')->logout();
        $user = new User(['name' => 'Staff', 'is_active' => true]);
        $user->id = 8;
        $this->actingAs($user, 'user');
        foreach (['active', 'inactive', 'deleted', 'revoked', 'other'] as $index => $id) {
            $this->db->table('tenants')->insert(['id' => $id]);
            $this->db->table('businesses')->insert(['id' => $index + 1, 'name' => $id, 'tenant_id' => $id,
                'status' => $id === 'inactive' ? 'inactive' : 'active', 'deleted_at' => $id === 'deleted' ? now() : null]);
            if ($id !== 'other') {
                $this->db->table('tenant_user')->insert(['user_id' => 8, 'tenant_id' => $id, 'is_active' => $id !== 'revoked', 'role_id' => 4]);
            }
        }
        $this->getJson('http://localhost/api/auth/business')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'active');
        $this->postJson('http://localhost/api/owner/business-applications')->assertUnauthorized();
        $this->postJson('http://localhost/api/admin/business-applications/1/approve')->assertUnauthorized();
        $url = 'http://localhost/api/auth/select-business';
        $this->postJson($url, ['tenant_id' => 'active'])->assertOk()->assertSessionHas('tenant_id', 'active');
        foreach (['inactive', 'deleted', 'revoked', 'other'] as $id) {
            $this->postJson($url, ['tenant_id' => $id])->assertForbidden();
        }
        $this->db->table('tenant_user')->where('tenant_id', 'active')->update(['is_active' => false]);
        $this->postJson($url, ['tenant_id' => 'active'])->assertForbidden();
        $this->getJson('http://localhost/api/auth/business')->assertJsonCount(0, 'data');
    }

    public function test_permission_check_is_one_query_and_never_reuses_another_business_role(): void
    {
        $this->db->table('permissions')->insert(['id' => 1, 'name' => 'sales', 'type' => 'create']);
        $this->db->table('roles')->insert(['id' => 7, 'tenant_id' => 'a', 'name' => 'Manager', 'guard_name' => 'web']);
        $this->db->table('role_permissions')->insert(['role_id' => 7, 'permission_id' => 1]);
        foreach (['a', 'b'] as $tenant) {
            $this->db->table('businesses')->insert(['tenant_id' => $tenant, 'status' => 'active']);
            $this->db->table('tenant_user')->insert(['user_id' => 3, 'tenant_id' => $tenant, 'role_id' => 7, 'is_active' => true]);
        }
        $repository = app(StaffMembershipRepository::class);
        $this->db->enableQueryLog();
        $this->assertTrue($repository->permits(3, 'a', 'sales', 'create'));
        $this->assertCount(1, $this->db->getQueryLog());
        $this->assertFalse($repository->permits(3, 'b', 'sales', 'create'));
        $this->assertFalse($repository->permits(3, 'a', 'sales', 'delete'));
        $this->db->table('tenant_user')->where('tenant_id', 'a')->update(['is_active' => false]);
        $this->assertFalse($repository->permits(3, 'a', 'sales', 'create'));
    }

    public function test_web_and_mobile_apply_the_same_business_permissions(): void
    {
        $routes = app('router')->getRoutes();
        $protected = [
            'GET dashboard' => 'report,view',
            'GET dashboard/graph' => 'report,view',
            'GET ledger' => 'ledger,view',
            'GET ledger/export/pdf' => 'ledger,view',
            'POST ledger/adjustment' => 'ledger,adjust',
            'GET payroll' => 'payroll,view',
        ];
        foreach (['sales', 'bank-loan', 'credit', 'purchase', 'cheque', 'payment'] as $report) {
            $protected["GET $report-report"] = 'report,view';
        }
        foreach (['daybook', 'attendance'] as $module) {
            $protected["GET $module"] = "$module,view";
            $protected["GET $module/1"] = "$module,view";
            $protected["POST $module"] = "$module,create";
            $protected["PUT $module/1"] = "$module,update";
            $protected["DELETE $module/1"] = "$module,delete";
        }
        foreach (['api/', 'api/mobile/'] as $prefix) {
            foreach ($protected as $endpoint => $permission) {
                [$method,$path] = explode(' ', $endpoint);
                $route = $routes->match(Request::create('http://localhost/'.$prefix.$path, $method));
                $this->assertContains('permission.type:'.$permission, $route->middleware(), $prefix.$path);
            }
        }
    }

    public function test_login_does_not_inherit_the_previous_selection(): void
    {
        auth('owner')->logout();
        $this->db->table('users')->insert(['id' => 3, 'email' => 'member@example.test', 'name' => 'Staff',
            'password' => bcrypt('test-only-password'), 'is_active' => 1]);
        $this->withSession(['tenant_id' => 'old', 'business_id' => 8, 'role_id' => 2, 'user_id' => 9, 'user_type' => 'owner']);
        $this->partialMock(LoginVerification::class)
            ->shouldReceive('validCaptcha')->once()->andReturnTrue();
        $this->postJson('http://localhost/api/auth/verification-enabled', [
            'email' => 'member@example.test', 'password' => 'test-only-password', 'token' => 'test',
        ])->assertOk()->assertJsonPath('status', 'OK');
        $response = $this->withHeader('X-Session-Context', 'user')->postJson('http://localhost/api/auth/login', [
            'email' => 'member@example.test', 'password' => 'test-only-password', 'token' => 'test',
        ]);
        $response->assertOk()->assertJsonPath('data.user_type', 'user');
        foreach (['tenant_id', 'business_id', 'role_id', 'user_id', 'user_type'] as $key) {
            $response->assertSessionMissing($key);
        }
        $this->getJson('http://localhost/api/auth/verify')->assertOk()->assertJsonPath('data.id', 3);
    }

    public function test_login_requires_an_unexpired_single_use_proof_for_the_account(): void
    {
        auth('owner')->logout();
        $credentials = ['email' => 'member@example.test', 'password' => 'test-only-password', 'token' => 'test'];
        $login = 'http://localhost/api/auth/login';
        $this->postJson($login, $credentials)->assertForbidden();
        $verification = app(LoginVerification::class);
        $verification->issue('test', $credentials['email'], 'user', 3);
        $this->assertNull($verification->consume('test', 'other@example.test'));
        $this->assertSame(['user', 3], $verification->consume('test', $credentials['email']));
        $this->postJson($login, $credentials)->assertForbidden();
        $verification->issue('test', $credentials['email'], 'user', 3);
        $this->travel(91)->seconds();
        $this->postJson($login, $credentials)->assertForbidden();
    }

    public function test_mobile_preflight_and_login_reject_inactive_staff(): void
    {
        auth('owner')->logout();
        $credentials = ['email' => 'disabled@example.test', 'password' => 'test-only-password'];
        $this->db->table('users')->insert(['id' => 3, 'email' => $credentials['email'], 'name' => 'Inactive',
            'password' => bcrypt($credentials['password']), 'is_active' => 0]);
        foreach (['check/verification-enabled', 'login'] as $route) {
            $this->postJson('http://localhost/api/mobile/'.$route, $credentials)
                ->assertForbidden()->assertJsonPath('status', 'INACTIVE')->assertJsonMissingPath('data');
        }
    }

    public function test_mobile_login_checks_both_second_factors_before_changing_tokens(): void
    {
        auth('owner')->logout();
        $this->db->statement('ALTER TABLE owner_users ADD COLUMN password text');
        $password = bcrypt('test-only-password');
        $this->db->table('owner_users')->update(['password' => $password]);
        $this->db->table('users')->insert(['id' => 3, 'email' => 'staff@example.test', 'name' => 'Staff',
            'password' => $password, 'is_active' => 1]);

        foreach (['owner_users' => 'owner@example.test', 'users' => 'staff@example.test'] as $table => $email) {
            foreach (['is_mfa_enabled', 'is_email_authentication_enabled'] as $flag) {
                $this->db->statement("ALTER TABLE $table ADD COLUMN $flag integer DEFAULT 0");
                $this->db->table($table)->update([$flag => 1]);
                $this->postJson('http://localhost/api/mobile/login', [
                    'email' => $email, 'password' => 'test-only-password',
                ])->assertForbidden()->assertJsonPath('status', 'VERIFICATION_REQUIRED')->assertJsonMissingPath('data.token');
                $this->db->table($table)->update([$flag => 0]);
            }
        }
    }

    public function test_second_factor_required_after_preflight_blocks_login(): void
    {
        auth('owner')->logout();
        $this->db->statement('ALTER TABLE users ADD COLUMN is_mfa_enabled integer DEFAULT 0');
        $this->db->statement('ALTER TABLE users ADD COLUMN is_email_authentication_enabled integer DEFAULT 0');
        $credentials = ['email' => 'staff@example.test', 'password' => 'test-only-password', 'token' => 'test'];
        $this->db->table('users')->insert(['id' => 3, 'email' => $credentials['email'], 'name' => 'Staff',
            'password' => bcrypt($credentials['password']), 'is_active' => 1]);
        foreach (['is_mfa_enabled', 'is_email_authentication_enabled'] as $flag) {
            app(LoginVerification::class)->issue('test', $credentials['email'], 'user', 3);
            $this->db->table('users')->update([$flag => 1]);
            $this->postJson('http://localhost/api/auth/login', $credentials)
                ->assertForbidden()->assertJsonPath('status', 'VERIFICATION_REQUIRED');
            $this->assertGuest('user');
            $this->db->table('users')->update([$flag => 0]);
        }
    }

    public function test_stale_permission_form_cannot_reverse_a_role_change(): void
    {
        $this->db->table('tenants')->insert(['id' => 'a']);
        $this->db->table('businesses')->insert(['id' => 1, 'tenant_id' => 'a', 'status' => 'active']);
        $this->db->table('business_owners')->insert(['owner_user_id' => 1, 'business_id' => 1]);
        $this->withSession(['tenant_id' => 'a']);
        $this->postJson('http://localhost/api/owner/user', ['email' => 'staff@example.test', 'name' => 'Staff',
            'password' => 'test-only-password', 'tenant_id' => 'a', 'role' => 'Manager'])->assertOk();
        $url = 'http://localhost/api/owner/user/1';
        $version = $this->getJson($url)->assertOk()->json('data.access_version');
        $this->putJson($url, ['tenant_id' => 'a', 'name' => 'Staff', 'role' => 'Viewer', 'access_version' => $version])->assertOk();
        $this->putJson($url, ['tenant_id' => 'a', 'name' => 'Staff', 'role' => 'Manager'])->assertConflict();
        $this->putJson($url, ['tenant_id' => 'a', 'name' => 'Staff', 'role' => 'Manager', 'access_version' => $version])->assertConflict();
        $this->putJson($url, ['tenant_id' => 'a', 'name' => 'Staff', 'role' => 'Manager', 'expected_role' => 'Manager', 'permission_ids' => []])->assertConflict();
        $this->getJson($url)->assertOk()->assertJsonPath('data.role', 'Viewer');
        $this->withHeader('X-Selected-Business', 'b')->deleteJson($url)->assertConflict();
        $this->assertSame(1, $this->db->table('tenant_user')->count());
    }

    public function test_rejected_request_releases_reservations_and_is_private_to_owner(): void
    {
        $this->requestBusiness();
        $other = new OwnerUser(['email' => 'second@example.test', 'is_active' => true]);
        $other->id = 2;
        $this->db->table('owner_users')->insert($other->getAttributes());
        $this->actingAs($other, 'owner');
        $this->getJson('http://localhost/api/owner/business-applications')->assertJsonCount(0, 'data');
        $this->admin();
        $this->postJson('http://localhost/api/admin/business-applications/1/reject', ['reason' => 'Correct the registration details'])->assertOk();
        $this->actingAs($this->owner, 'owner');
        $this->postJson('http://localhost/api/owner/business-applications', ['name' => 'Book Store', 'email' => 'books@example.test'])->assertCreated();
        $this->assertSame(0, $this->db->table('tenants')->count());
    }

    public function test_dispatch_failure_can_be_reviewed_again(): void
    {
        $this->requestBusiness();
        $service = app(BusinessApplicationService::class);
        Bus::shouldReceive('dispatch')->once()->andThrow(new \RuntimeException('Queue unavailable'));
        try {
            $service->decide(1, 7, true);
            $this->fail('Expected a queue failure');
        } catch (\RuntimeException $e) {
            $this->assertSame('Queue unavailable', $e->getMessage());
        }
        $this->assertDatabaseHas('business_applications', ['status' => 'pending', 'tenant_id' => null, 'reviewed_by' => null], 'central');
        $service->decide(1, 7, false, 'Incomplete documents');
        $this->assertDatabaseHas('business_applications', ['status' => 'rejected'], 'central');
    }

    public function test_inactive_sessions_cannot_list_or_review_business_requests(): void
    {
        $this->requestBusiness();
        $this->owner->is_active = false;
        $this->getJson('http://localhost/api/owner/business-applications')->assertForbidden();
        $this->getJson('http://localhost/api/auth/business')->assertForbidden();
        $this->admin();
        auth('admin')->user()->is_active = false;
        $this->postJson('http://localhost/api/admin/business-applications/1/approve')->assertForbidden();
        $this->assertDatabaseHas('business_applications', ['status' => 'pending'], 'central');
        Bus::assertNothingDispatched();
    }

    public function test_review_portal_reservation(): void
    {
        DB::setDefaultConnection('central');
        $this->requestBusiness();
        $this->admin();
        $r = $this->postJson('http://localhost/api/admin/business', ['name' => 'Book Store', 'email' => 'books@example.test']);
        $r->assertUnprocessable();
    }

    public function test_review_stale_profile(): void
    {
        DB::setDefaultConnection('central');

        $this->requestBusiness();
        $service = app(BusinessApplicationService::class);
        $service->decide(1, 7, true);
        $service->provision(1);
        $this->assertSame(1, $this->db->table('business_owners')->count());
        $owners = app(OwnerUserService::class);
        $this->assertNotFalse($owners->update(1, ['email' => 'owner@example.test']));
        try {
            $owners->update(1, ['business_ids' => [], 'expected_business_ids' => [], 'email' => 'owner@example.test']);
            $this->fail('Stale owner edit accepted');
        } catch (HttpException $e) {
            $this->assertSame(409, $e->getStatusCode());
        }
        $this->assertSame('approved', $this->db->table('business_applications')->value('status'));
        $this->assertSame(1, $this->db->table('business_owners')->count());
    }

    public function test_review_failure_cleanup(): void
    {
        DB::setDefaultConnection('central');
        $this->requestBusiness();
        $s = app(BusinessApplicationService::class);
        $s->decide(1, 7, true);
        $this->db->statement("CREATE TRIGGER fail_business BEFORE INSERT ON businesses BEGIN SELECT RAISE(ABORT, 'test failure'); END");
        try {
            $s->provision(1);
        } catch (QueryException $e) {
            $this->assertStringContainsString('test failure', $e->getMessage());
        }
        $this->assertSame('failed', $this->db->table('business_applications')->value('status'));
        $s->closeFailure(1, 8);
        $this->assertSame(0, $this->db->table('businesses')->count());
        $this->assertSame(0, $this->db->table('tenants')->count());
        $row = $this->db->table('business_applications')->first();
        $this->assertSame($row->tenant_id, json_decode($row->archived_tenant)->id);
        $this->assertSame(7, $row->reviewed_by);
        $this->assertSame(8, $row->closed_by);
        $s->submit(1, ['name' => 'Book Store', 'email' => 'books@example.test']);
    }

    public function test_review_same_role_stale_save(): void
    {
        DB::setDefaultConnection('central');
        $this->db->table('tenants')->insert(['id' => 'a']);
        $this->db->table('businesses')->insert(['id' => 1, 'tenant_id' => 'a', 'status' => 'active']);
        $this->db->table('business_owners')->insert(['owner_user_id' => 1, 'business_id' => 1]);
        $this->db->table('permissions')->insert(['id' => 1, 'name' => 'customer', 'type' => 'view']);
        $this->withSession(['tenant_id' => 'a']);
        $base = ['tenant_id' => 'a', 'name' => 'Staff', 'role' => 'Clerk'];
        $this->postJson('http://localhost/api/owner/user', $base + ['email' => 'staff@example.test', 'password' => 'test-only-password', 'permission_ids' => [1]])->assertOk();
        $url = 'http://localhost/api/owner/user/1';
        $before = $this->getJson($url)->assertOk()->json('data');
        $this->assertCount(1, $before['permissions']);
        $this->putJson($url, $base + ['expected_role' => 'Clerk', 'access_version' => $before['access_version'], 'permission_ids' => []])->assertOk();
        $this->getJson($url)->assertJsonCount(0, 'data.permissions');
        $result = $this->putJson($url, $base + ['expected_role' => $before['role'], 'access_version' => $before['access_version'], 'permission_ids' => array_column($before['permissions'], 'id')]);
        $result->assertConflict();
        $this->assertFalse(app(StaffMembershipRepository::class)->permits(1, 'a', 'customer', 'view'), 'Previously removed permission was restored, HTTP '.$result->status());
    }

    public function test_review_portal_options(): void
    {
        DB::setDefaultConnection('central');
        $this->admin();
        foreach (range(1, 26) as $id) {
            $this->db->table('tenants')->insert(['id' => (string) $id]);
            $this->db->table('businesses')->insert(['id' => $id, 'name' => "Business $id", 'tenant_id' => (string) $id, 'status' => 'active']);
        }
        $this->getJson('http://localhost/api/admin/business')->assertOk()->assertJsonPath('meta.total', 26)->assertJsonCount(25, 'data')->assertJsonPath('meta.last_page', 2);
        $this->getJson('http://localhost/api/admin/business?page=2')->assertOk()->assertJsonPath('data.0.name', 'Business 1');
        $this->getJson('http://localhost/api/admin/business?name=Business%2026')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Business 26');
    }

    public function test_rejection_audit_and_owner_inbox_are_private(): void
    {
        $this->requestBusiness();
        $this->admin();
        $this->db->table('admin_users')->insert(['id' => 7, 'email' => 'reviewer@example.test']);
        $review = 'http://localhost/api/admin/business-applications';
        $this->postJson("$review/1/reject", ['reason' => '  '])->assertUnprocessable();
        $this->postJson("$review/1/reject", ['reason' => 'Correct the address'])->assertOk();
        $this->getJson($review)->assertJsonCount(0, 'data');
        $this->getJson("$review?history=1")->assertJsonPath('data.0.reviewer_email', 'reviewer@example.test')
            ->assertJsonPath('data.0.rejection_reason', 'Correct the address');
        auth('admin')->logout();
        $this->actingAs($this->owner, 'owner');
        $mine = 'http://localhost/api/owner/business-applications';
        $this->getJson("$mine?notifications=true")->assertJsonPath('notifications.0.rejection_reason', 'Correct the address')->assertJsonMissingPath('notifications.0.reviewer_email');
        $this->postJson("$mine/1/read/approved")->assertNoContent();
        $this->getJson("$mine?unread=1")->assertJsonPath('data.0.rejection_reason', 'Correct the address')->assertJsonMissingPath('data.0.reviewer_email');
        $this->postJson("$mine/1/read/rejected")->assertNoContent();
        $this->getJson("$mine?unread=1")->assertJsonCount(0, 'data');
        $this->getJson($mine)->assertJsonCount(1, 'data');
    }

    public function test_portal_creation_reserves_both_keys_and_never_assigns_an_owner(): void
    {
        DB::setDefaultConnection('central');
        $this->admin();
        $this->postJson('http://localhost/api/admin/business', ['name' => 'Direct', 'email' => 'direct@example.test', 'status' => 'inactive'])->assertAccepted();
        $this->actingAs($this->owner, 'owner');
        foreach ([['Direct', 'other@example.test'], ['Another', 'direct@example.test']] as [$name,$email]) {
            $this->postJson('http://localhost/api/owner/business-applications', compact('name', 'email'))->assertUnprocessable();
        }
        app(BusinessApplicationService::class)->provision(1);
        $this->assertSame('inactive', $this->db->table('businesses')->value('status'));
        $this->assertSame(0, $this->db->table('business_owners')->count());
        $this->getJson('http://localhost/api/owner/business-applications')->assertJsonCount(0, 'data');
    }

    public function test_owner_can_assign_and_remove_without_resetting_existing_primary_flag(): void
    {
        foreach ([1, 2] as $id) {
            $this->db->table('tenants')->insert(['id' => (string) $id]);
            $this->db->table('businesses')->insert(['id' => $id, 'tenant_id' => (string) $id, 'status' => 'active']);
        }
        $this->db->table('business_owners')->insert(['business_id' => 1, 'owner_user_id' => 1, 'is_primary' => true]);
        $service = app(OwnerUserService::class);
        $this->assertNotFalse($service->update(1, ['business_ids' => ['2', '1'], 'expected_business_ids' => ['1']]));
        $this->assertSame(2, $this->db->table('business_owners')->count());
        $this->assertDatabaseHas('business_owners', ['business_id' => 1, 'is_primary' => true], 'central');
        $this->db->table('owner_users')->insert(['id' => 2, 'email' => 'other@example.test', 'is_active' => true]);
        $this->db->table('business_owners')->insert(['business_id' => 2, 'owner_user_id' => 2, 'is_primary' => false]);
        $this->assertNotFalse($service->update(1, ['business_ids' => [1], 'expected_business_ids' => [2, 1]]));
        $this->assertDatabaseHas('business_owners', ['business_id' => 2, 'owner_user_id' => 2, 'is_primary' => true], 'central');
        $this->assertSame([1], $this->db->table('business_owners')->where('owner_user_id', 1)->pluck('business_id')->all());
    }

    public function test_portal_edit_cannot_consume_a_pending_reservation(): void
    {
        $this->requestBusiness();
        $this->admin();
        $this->db->table('businesses')->insert(['id' => 1, 'tenant_id' => 'a', 'name' => 'Other', 'slug' => 'other', 'email' => 'other@example.test']);
        $url = 'http://localhost/api/admin/business/1';
        $this->putJson($url, ['name' => 'Book Store', 'email' => 'other@example.test'])->assertUnprocessable()->assertJsonValidationErrors('slug');
        $this->putJson($url, ['name' => 'Other', 'email' => 'books@example.test'])->assertUnprocessable()->assertJsonValidationErrors('email');
    }

    public function test_close_does_not_detach_a_tenant_in_use(): void
    {
        $this->requestBusiness();
        $this->admin();
        $this->db->table('business_applications')->update(['status' => 'failed', 'tenant_id' => 'linked']);
        $this->db->table('tenants')->insert(['id' => 'linked']);
        $this->db->table('businesses')->insert(['tenant_id' => 'linked', 'name' => 'Existing']);
        $this->postJson('http://localhost/api/admin/business-applications/1/close')->assertConflict();
        $this->assertDatabaseHas('tenants', ['id' => 'linked'], 'central');
        $this->assertDatabaseHas('business_applications', ['status' => 'failed', 'reserved_slug' => 'book-store'], 'central');
    }

    public function test_suspension_survives_repeated_assignment(): void
    {
        DB::setDefaultConnection('central');
        $this->db->table('tenants')->insert(['id' => 'a']);
        $this->db->table('businesses')->insert(['id' => 1, 'tenant_id' => 'a', 'status' => 'active']);
        $this->db->table('business_owners')->insert(['owner_user_id' => 1, 'business_id' => 1]);
        $this->withSession(['tenant_id' => 'a']);
        $base = ['tenant_id' => 'a', 'name' => 'Staff', 'role' => 'Clerk'];
        $this->postJson('http://localhost/api/owner/user', $base + ['email' => 'staff@example.test', 'password' => 'test-only-password'])->assertOk();
        $url = 'http://localhost/api/owner/user/1';
        $before = $this->getJson($url)->assertOk()->json('data');
        $this->putJson($url, $base + ['access_version' => $before['access_version'], 'is_active' => false])->assertOk();
        $this->getJson($url)->assertJsonPath('data.is_active', false);
        $r = $this->postJson("$url/business", ['tenant_id' => 'a', 'role_id' => 1]);
        $r->assertConflict();
        $this->assertFalse((bool) $this->db->table('tenant_user')->value('is_active'), 'After repeated assignment HTTP '.$r->status());
        $this->putJson($url, $base + ['access_version' => $before['access_version'], 'is_active' => true])->assertConflict();
        $fresh = $this->getJson($url)->assertOk()->json('data.access_version');
        $this->putJson($url, $base + ['access_version' => $fresh, 'is_active' => true])->assertOk();
        $this->getJson($url)->assertJsonPath('data.is_active', true);
    }

    public function test_portal_only_provisions_fresh_tenants_and_preserves_legacy_records(): void
    {
        DB::setDefaultConnection('central');
        $this->admin();
        $this->db->table('tenants')->insert(['id' => 'a']);
        $payload = ['name' => 'New Shop', 'email' => 'new@example.test'];
        $url = 'http://localhost/api/admin/business';
        foreach (['tenant_id' => 'a', 'existing_tenant' => true, 'domain' => 'old.test', 'tenant' => ['id' => 'a'], 'tenancy_db_name' => 'old'] as $field => $value) {
            $this->postJson($url, $payload + [$field => $value])->assertUnprocessable()->assertJsonValidationErrors($field);
        }
        Bus::assertNothingDispatched();
        $this->postJson($url, $payload)->assertAccepted();
        $row = $this->db->table('business_applications')->first();
        $this->assertNotSame('a', $row->tenant_id);
        $this->assertFalse((bool) $row->existing_tenant);
        Bus::assertDispatchedTimes(ProvisionApprovedBusiness::class, 1);
        app(BusinessApplicationService::class)->provision($row->id);
        $this->assertDatabaseHas('businesses', ['tenant_id' => $row->tenant_id, 'name' => 'New Shop'], 'central');
        $this->assertDatabaseMissing('businesses', ['tenant_id' => 'a'], 'central');
        $this->assertSame(2, $this->db->table('tenants')->count());
        Event::assertDispatchedTimes(TenantCreated::class, 1);
        $this->putJson($url.'/1', $payload + ['tenant' => ['id' => 'a'], 'status' => 'inactive'])->assertOk();
        $this->assertDatabaseHas('businesses', ['tenant_id' => $row->tenant_id, 'status' => 'inactive'], 'central');
    }

    public function test_historical_existing_tenant_request_can_still_be_closed_safely(): void
    {
        DB::setDefaultConnection('central');
        $this->admin();
        $this->db->table('tenants')->insert(['id' => 'a']);
        $this->postJson('http://localhost/api/admin/business', ['name' => 'Existing', 'email' => 'existing@example.test'])->assertAccepted();
        $this->db->table('business_applications')->update(['tenant_id' => 'a', 'existing_tenant' => true]);
        (new ProvisionApprovedBusiness(1))->failed(new \RuntimeException('simulated worker failure'));
        $this->postJson('http://localhost/api/admin/business-applications/1/close')->assertOk();
        $this->assertDatabaseHas('business_applications', ['status' => 'closed', 'reserved_slug' => null, 'reserved_email' => null], 'central');
        $this->assertDatabaseHas('tenants', ['id' => 'a'], 'central');
    }

    public function test_first_owner_assigned_to_portal_business_is_primary(): void
    {
        DB::setDefaultConnection('central');
        $this->db->table('tenants')->insert(['id' => 'a']);
        $this->db->table('businesses')->insert(['id' => 1, 'tenant_id' => 'a', 'status' => 'active']);
        $this->assertNotFalse(app(OwnerUserService::class)->update(1, ['business_ids' => [1], 'expected_business_ids' => []]));
        $this->assertSame(1, $this->db->table('business_owners')->count());
        $this->assertSame(1, $this->db->table('business_owners')->where('is_primary', true)->count());
    }

    public function test_approval_notice_after_detach(): void
    {
        DB::setDefaultConnection('central');
        $this->requestBusiness();
        $service = app(BusinessApplicationService::class);
        $service->decide(1, 7, true);
        $service->provision(1);
        $this->db->table('owner_users')->insert(['id' => 2, 'email' => 'second@example.test', 'is_active' => true]);
        app(OwnerUserService::class)->update(2, ['business_ids' => [1], 'expected_business_ids' => []]);
        $this->assertNotFalse(app(OwnerUserService::class)->update(1, ['business_ids' => [], 'expected_business_ids' => [1]]));
        $this->getJson('http://localhost/api/auth/business')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('http://localhost/api/owner/business-applications?notifications=true')->assertOk()->assertJsonPath('data.0.status', 'approved')->assertJsonCount(0, 'notifications');
    }

    public function test_last_owner_cannot_be_deleted_or_detached_and_successor_is_promoted(): void
    {
        $this->requestBusiness();
        $service = app(BusinessApplicationService::class);
        $service->decide(1, 7, true);
        $service->provision(1);
        $this->admin();
        $owners = app(OwnerUserService::class);
        $url = 'http://localhost/api/admin/owner-user/1';
        $this->deleteJson($url)->assertConflict();
        try {
            $owners->update(1, ['business_ids' => [], 'expected_business_ids' => [1]]);
            $this->fail('Removed sole owner');
        } catch (HttpException $e) {
            $this->assertSame(409, $e->getStatusCode());
        }
        $this->assertDatabaseHas('business_owners', ['owner_user_id' => 1, 'is_primary' => true], 'central');
        $this->db->table('owner_users')->insert(['id' => 2, 'email' => 'second@example.test', 'is_active' => true]);
        $owners->update(2, ['business_ids' => [1], 'expected_business_ids' => []]);
        $this->assertDatabaseHas('business_owners', ['owner_user_id' => 2, 'is_primary' => false], 'central');
        $this->deleteJson($url)->assertOk();
        $this->assertDatabaseHas('business_owners', ['owner_user_id' => 2, 'is_primary' => true], 'central');
        $this->assertSame(1, $this->db->table('business_owners')->count());
    }

    public function test_audit_keeps_original_reviewer_and_closer_emails(): void
    {
        $this->requestBusiness();
        $this->admin();
        $this->db->table('admin_users')->insert([['id' => 7, 'email' => 'original@example.test'], ['id' => 8, 'email' => 'closer@example.test']]);
        $s = app(BusinessApplicationService::class);
        $s->decide(1, 7, true);
        (new ProvisionApprovedBusiness(1))->failed(new \RuntimeException('test failure'));
        $s->closeFailure(1, 8);
        $this->db->table('admin_users')->where('id', 7)->update(['email' => 'new@example.test']);
        $this->db->table('admin_users')->where('id', 8)->delete();
        $this->getJson('http://localhost/api/admin/business-applications?history=true')->assertOk()
            ->assertJsonPath('data.0.reviewer_email', 'original@example.test')->assertJsonPath('data.0.closer_email', 'closer@example.test');
    }

    public function test_stalled_job_recovery_ignores_delayed_workers_and_duplicate_scans(): void
    {
        $this->requestBusiness();
        $s = app(BusinessApplicationService::class);
        $s->decide(1, 7, true);
        $s->recoverStalled();
        Bus::assertDispatchedTimes(ProvisionApprovedBusiness::class, 1);
        (new ProvisionApprovedBusiness(1))->failed(new MaxAttemptsExceededException('worker interrupted'));
        $this->travel(16)->minutes();
        $this->artisan('business:recover-stalled')->assertSuccessful();
        $s->recoverStalled();
        Bus::assertDispatchedTimes(ProvisionApprovedBusiness::class, 2);
        $old = new ProvisionApprovedBusiness(1);
        $old->handle($s);
        $old->failed(new \RuntimeException('late delivery'));
        $this->assertDatabaseHas('business_applications', ['status' => 'queued', 'recovery_count' => 1], 'central');
        $this->assertSame(0, $this->db->table('tenants')->count());
        (new ProvisionApprovedBusiness(1, 1))->handle($s);
        $old->handle($s);
        $this->assertSame(1, $this->db->table('businesses')->count());
    }

    public function test_processing_with_existing_partial_database_stops_for_review(): void
    {
        $this->requestBusiness();
        $s = app(BusinessApplicationService::class);
        $s->decide(1, 7, true);
        $this->db->table('business_applications')->update(['status' => 'processing']);
        $this->db->table('tenants')->insert(['id' => $this->db->table('business_applications')->value('tenant_id')]);
        $this->travel(16)->minutes();
        $s->recoverStalled();
        Bus::assertDispatchedTimes(ProvisionApprovedBusiness::class, 1);
        $this->assertDatabaseHas('business_applications', ['status' => 'failed', 'reserved_slug' => 'book-store'], 'central');
        $this->assertSame(1, $this->db->table('tenants')->count());
        $this->assertSame(0, $this->db->table('businesses')->count());
    }

    public function test_recovery_is_bounded_and_legacy_command_removed(): void
    {
        $this->assertArrayNotHasKey('owneruser:approve-and-create-tenant', Artisan::all());
        $this->requestBusiness();
        $s = app(BusinessApplicationService::class);
        $s->decide(1, 7, true);
        foreach (range(1, 4) as $attempt) {
            $this->travel(16)->minutes();
            $s->recoverStalled();
        }
        Bus::assertDispatchedTimes(ProvisionApprovedBusiness::class, 3);
        $this->assertDatabaseHas('business_applications', ['status' => 'failed', 'failure_code' => 'recovery_exhausted', 'recovery_count' => 2], 'central');
    }

    public function test_pending_requests_cancel_on_deletion_and_reservations_can_be_reused(): void
    {
        $this->requestBusiness();
        $this->admin();
        $this->deleteJson('http://localhost/api/admin/owner-user/1')->assertOk();
        $reviews = 'http://localhost/api/admin/business-applications';
        $this->getJson($reviews)->assertJsonCount(0, 'data');
        $this->getJson("$reviews?history=1")->assertJsonPath('data.0.status', 'cancelled')->assertJsonPath('data.0.closed_by', 7);
        $this->postJson("$reviews/1/approve")->assertConflict();
        Bus::assertNothingDispatched();
        $this->db->table('owner_users')->insert(['id' => 2, 'email' => 'new@example.test', 'is_active' => 1]);
        app(BusinessApplicationService::class)->submit(2, ['name' => 'Book Store', 'email' => 'books@example.test']);
        $this->assertDatabaseHas('business_applications', ['owner_user_id' => 2, 'status' => 'pending'], 'central');
    }

    public function test_unavailable_owner_cannot_be_approved_or_submit_again(): void
    {
        $this->requestBusiness();
        $this->admin();
        $reviews = 'http://localhost/api/admin/business-applications';
        foreach ([['is_active' => 0], ['is_active' => 1, 'deleted_at' => now()]] as $changes) {
            $this->db->table('owner_users')->update($changes);
            $this->getJson($reviews)->assertOk()->assertJsonPath('data.0.owner_available', false);
            $this->postJson("$reviews/1/approve")->assertConflict();
        }
        Bus::assertNothingDispatched();
        $this->assertDatabaseHas('business_applications', ['status' => 'pending', 'reviewed_at' => null], 'central');
        $this->expectException(HttpException::class);
        app(BusinessApplicationService::class)->submit(1, ['name' => 'Another', 'email' => 'another@example.test']);
    }

    public function test_setup_blocks_owner_deletion_until_the_worker_finishes(): void
    {
        $this->requestBusiness();
        $this->admin();
        app(BusinessApplicationService::class)->decide(1, 7, true);
        foreach (['queued', 'processing'] as $state) {
            $this->db->table('business_applications')->update(['status' => $state]);
            $this->deleteJson('http://localhost/api/admin/owner-user/1')->assertConflict();
        }
        $this->assertDatabaseHas('owner_users', ['id' => 1, 'deleted_at' => null], 'central');
    }

    public function test_inactive_successor_cannot_replace_the_only_active_owner(): void
    {
        $this->requestBusiness();
        $s = app(BusinessApplicationService::class);
        $s->decide(1, 7, true);
        $s->provision(1);
        $this->admin();
        $this->db->table('owner_users')->insert(['id' => 2, 'email' => 'other@example.test', 'is_active' => 0]);
        $this->db->table('business_owners')->insert(['business_id' => 1, 'owner_user_id' => 2, 'is_primary' => false]);
        $owners = app(OwnerUserService::class);
        $this->deleteJson('http://localhost/api/admin/owner-user/1')->assertConflict();
        foreach ([['is_active' => false], ['business_ids' => [], 'expected_business_ids' => [1]]] as $changes) {
            try {
                $owners->update(1, $changes);
                $this->fail('Last active owner lost');
            } catch (HttpException $e) {
                $this->assertSame(409, $e->getStatusCode());
            }
        }
        $this->db->table('owner_users')->where('id', 2)->update(['is_active' => true]);
        $owners->update(1, ['is_active' => false]);
        $this->assertDatabaseHas('owner_users', ['id' => 1, 'is_active' => false], 'central');
        $this->assertDatabaseHas('business_owners', ['owner_user_id' => 2, 'is_primary' => true], 'central');
        $this->assertDatabaseHas('business_owners', ['owner_user_id' => 1, 'is_primary' => false], 'central');
    }

    public function test_reactivation_repairs_an_inactive_legacy_primary(): void
    {
        $this->db->table('owner_users')->update(['is_active' => false]);
        $this->db->table('owner_users')->insert(['id' => 2, 'email' => 'other@example.test', 'is_active' => false]);
        $this->db->table('businesses')->insert(['id' => 1, 'tenant_id' => 'legacy', 'status' => 'active']);
        foreach ([1, 2] as $id) {
            $this->db->table('business_owners')->insert(['owner_user_id' => $id, 'business_id' => 1, 'is_primary' => $id === 2]);
        }
        $owners = app(OwnerUserService::class);
        $owners->update(1, ['is_active' => true]);
        $owners->update(2, ['is_active' => true]);
        $this->assertDatabaseHas('business_owners', ['owner_user_id' => 1, 'is_primary' => true], 'central');
        $this->assertDatabaseHas('business_owners', ['owner_user_id' => 2, 'is_primary' => false], 'central');
    }

    public function test_only_portal_receives_safe_failure_codes(): void
    {
        $this->requestBusiness();
        $service = app(BusinessApplicationService::class);
        $service->decide(1, 7, true);
        $this->db->table('business_applications')->update(['status' => 'processing', 'updated_at' => now()->subHour()]);
        $this->db->table('tenants')->insert(['id' => $this->db->table('business_applications')->value('tenant_id')]);
        $service->recoverStalled();
        $this->getJson('http://localhost/api/owner/business-applications')->assertOk()->assertJsonMissingPath('data.0.failure_code');
        $this->admin();
        $this->getJson('http://localhost/api/admin/business-applications')->assertOk()->assertJsonPath('data.0.failure_code', 'partial_tenant');
    }

    public function test_selected_access_only_exposes_live_business_permissions(): void
    {
        $url = 'http://localhost/api/auth/business-access';
        $this->getJson($url)->assertForbidden();
        foreach (['a', 'b'] as $index => $tenant) {
            $id = $index + 1;
            $this->db->table('businesses')->insert(['id' => $id, 'tenant_id' => $tenant, 'status' => 'active']);
            $this->db->table('roles')->insert(['id' => $id, 'tenant_id' => $tenant]);
            $this->db->table('tenant_user')->insert(['tenant_id' => $tenant, 'user_id' => 1, 'role_id' => $id, 'is_active' => true]);
            $this->db->table('permissions')->insert(['id' => $id, 'name' => $index ? 'ledger' : 'daybook', 'type' => 'view']);
            $this->db->table('role_permissions')->insert(['role_id' => $id, 'permission_id' => $id]);
        }
        $this->db->table('business_owners')->insert(['owner_user_id' => 1, 'business_id' => 1]);
        $this->withSession(['tenant_id' => 'a'])->getJson($url)->assertOk()->assertJsonPath('data.owner', true);
        $this->withSession(['tenant_id' => 'b'])->getJson($url)->assertForbidden();
        auth('owner')->logout();
        $user = new User(['is_active' => true]);
        $user->id = 1;
        $this->actingAs($user, 'user');
        $this->withSession(['tenant_id' => 'a'])->getJson($url)->assertOk()->assertJsonPath('data.permissions', ['daybook.view'])->assertJsonPath('data.owner', false);
        $this->withSession(['tenant_id' => 'b'])->getJson($url)->assertOk()->assertJsonPath('data.permissions', ['ledger.view']);
        $this->withHeader('X-Selected-Business', 'a')->getJson($url)->assertConflict();
        $this->db->table('role_permissions')->where('role_id', 2)->delete();
        $this->withHeader('X-Selected-Business', 'b')->getJson($url)->assertOk()->assertJsonPath('data.permissions', []);
        $this->db->table('tenant_user')->where('tenant_id', 'b')->update(['role_id' => 1]);
        $this->getJson($url)->assertForbidden();
        $this->db->table('tenant_user')->where('tenant_id', 'b')->update(['role_id' => 2, 'is_active' => false]);
        $this->getJson($url)->assertForbidden();
    }

    public static function sharedAccounts(): array
    {
        return [
            'Demo owner' => ['owner', 1, ['demo']],
            'Multi-business owner' => ['owner', 2, ['rcs', 'tmart', 'tbrothers']],
            'Shared staff' => ['user', 1, ['demo', 'tmart']],
            'Restricted staff' => ['user', 2, ['rcs']],
        ];
    }

    #[DataProvider('sharedAccounts')]
    public function test_shared_login_scopes_businesses_and_permissions(string $context, int $id, array $allowed): void
    {
        auth('owner')->logout();
        $this->db->statement('alter table owner_users add column password text');
        $password = 'test-only-password';
        foreach ([1, 2] as $account) {
            $this->db->table('owner_users')->updateOrInsert(['id' => $account], ['email' => "owner$account@example.test", 'password' => bcrypt($password), 'is_active' => 1]);
            $this->db->table('users')->insert(['id' => $account, 'name' => 'Staff', 'email' => "user$account@example.test", 'password' => bcrypt($password), 'is_active' => 1]);
        }
        $businesses = ['demo' => 'Demo', 'rcs' => 'RCS', 'tmart' => 'T Mart', 'tbrothers' => 'T Brothers', 'disabled' => 'Disabled'];
        foreach ($businesses as $key => $name) {
            $this->db->table('tenants')->insert(['id' => $key]);
            $business = $this->db->table('businesses')->insertGetId(['tenant_id' => $key, 'name' => $name, 'status' => $key === 'disabled' ? 'inactive' : 'active']);
            $this->db->table('business_owners')->insert(['business_id' => $business, 'owner_user_id' => $key === 'demo' ? 1 : 2, 'is_primary' => 1]);
            $this->db->table('roles')->insert(['id' => $business, 'tenant_id' => $key]);
            $this->db->table('permissions')->insert(['id' => $business, 'name' => $key === 'demo' ? 'ledger' : 'daybook', 'type' => 'view']);
            $this->db->table('role_permissions')->insert(['permission_id' => $business, 'role_id' => $business]);
            $this->db->table('tenant_user')->insert(['user_id' => $key === 'rcs' ? 2 : 1, 'tenant_id' => $key, 'role_id' => $business, 'is_active' => $key !== 'tbrothers']);
        }
        $this->partialMock(LoginVerification::class)->shouldReceive('validCaptcha')->once()->andReturnTrue();
        $base = 'https://tenant-api.example.test/api/auth/';
        $credentials = ['email' => "$context$id@example.test", 'password' => $password, 'token' => 'test'];
        $this->postJson($base.'verification-enabled', $credentials)->assertOk()->assertJsonPath('data.user_type', $context);
        $login = $this->withHeader('X-Session-Context', $context)->postJson($base.'login', $credentials)->assertOk();
        $this->assertEqualsCanonicalizing($allowed, array_column($login->json('data.businesses'), 'tenant_id'));
        $list = $this->getJson($base.'business')->assertOk()->json('data');
        $this->assertEqualsCanonicalizing($allowed, array_column(array_column($list, 'tenant'), 'id'));
        foreach ($list as $item) {
            $this->assertArrayNotHasKey('database', $item['tenant']);
        }
        foreach ($allowed as $key) {
            $this->postJson($base.'select-business', ['tenant_id' => $key])->assertOk()->assertSessionHas('tenant_id', $key);
            $access = $this->getJson($base.'business-access')->assertOk()->assertJsonPath('data.owner', $context === 'owner');
            if ($context === 'user') {
                $access->assertJsonPath('data.permissions', [$key === 'demo' ? 'ledger.view' : 'daybook.view']);
            }
        }
        foreach (array_diff(array_keys($businesses), $allowed) as $key) {
            $this->postJson($base.'select-business', ['tenant_id' => $key])->assertForbidden()->assertSessionHas('tenant_id', end($allowed));
        }
        $this->assertSame(0, $this->db->table('domains')->count());
    }

    public function test_session_permission_cannot_be_elevated_with_an_owner_token(): void
    {
        auth('owner')->logout();
        $staff = new User(['is_active' => true]);
        $staff->id = 3;
        $this->actingAs($staff, 'user');
        $this->actingAs($this->owner, 'sanctum');
        $request = Request::create('/api/ledger');
        $request->setLaravelSession(session()->driver());
        $request->session()->put('tenant_id', 'demo');
        $this->assertSame('demo', app(TenantAccessService::class)->selectedTenantId($request));
        $result = app(CheckPermission::class)->handle($request, fn () => response('allowed'), 'ledger', 'view');
        $this->assertSame(403, $result->getStatusCode());
    }

    public function test_ledger_links_reject_a_different_business_actor_or_modified_signature(): void
    {
        URL::forceRootUrl('http://localhost');
        $request = Request::create('/api/ledger/export/pdf', 'GET', ['party_id' => 3, 'party_type' => 'customer']);
        $request->setLaravelSession(session()->driver());
        $request->session()->put('tenant_id', 'demo');
        $url = app(LedgerController::class)->exportPdf($request)->getData()->url;
        $this->assertTrue(URL::hasValidSignature(Request::create($url)));
        $this->withSession(['tenant_id' => 'rcs'])->getJson($url)->assertForbidden();
        $this->withSession(['tenant_id' => 'demo'])->getJson($url.'&extra=1')->assertForbidden();
        $other = clone $this->owner;
        $other->id = 2;
        $this->actingAs($other, 'owner')->getJson($url)->assertForbidden();
        $this->assertContains('permission.type:ledger,view', app('router')->getRoutes()->getByName('ledger.pdf')->middleware());
    }

    public function test_staff_login_cannot_keep_an_owner_guard_or_use_its_cookie(): void
    {
        $credentials = ['email' => 'member@example.test', 'password' => 'test-only-password', 'token' => 'test'];
        $this->db->table('users')->insert(['id' => 3, 'email' => $credentials['email'], 'password' => bcrypt($credentials['password']), 'is_active' => 1]);
        $login = 'http://localhost/api/auth/login';
        $verification = app(LoginVerification::class);
        $verification->issue('test', $credentials['email'], 'user', 3);
        $this->withHeader('X-Session-Context', 'owner')->postJson($login, $credentials)->assertForbidden();
        $this->assertAuthenticatedAs($this->owner, 'owner');
        $verification->issue('test', $credentials['email'], 'user', 3);
        $this->withHeader('X-Session-Context', 'user')->postJson($login, $credentials)->assertOk();
        $this->assertGuest('owner');
        $this->assertAuthenticated('user');
    }

    public function test_editing_a_relinked_business_keeps_it_inactive_until_explicit_portal_activation(): void
    {
        $this->db->table('tenants')->insert(['id' => 'tmart']);
        $this->db->table('businesses')->insert(['id' => 1, 'tenant_id' => 'tmart', 'name' => 'T Mart', 'status' => 'inactive']);
        $this->db->table('business_owners')->insert(['business_id' => 1, 'owner_user_id' => 1, 'is_primary' => 1]);
        $details = ['name' => 'T Mart', 'email' => 'mart@example.test'];
        $update = 'http://localhost/api/admin/business/1';
        $select = 'http://localhost/api/auth/select-business';
        $this->putJson($update, $details + ['status' => 'active'])->assertUnauthorized();
        $this->admin();
        $this->putJson($update, $details)->assertOk();
        $this->assertDatabaseHas('businesses', ['tenant_id' => 'tmart', 'status' => 'inactive'], 'central');
        $this->actingAs($this->owner, 'owner')->postJson($select, ['tenant_id' => 'tmart'])->assertForbidden();
        $this->admin();
        $this->putJson($update, $details + ['status' => 'active'])->assertOk();
        $this->actingAs($this->owner, 'owner')->postJson($select, ['tenant_id' => 'tmart'])->assertOk();
    }
}
