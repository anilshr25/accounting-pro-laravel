<?php

namespace Tests\Feature;

use App\Http\Middleware\FinancialWrite;
use App\Http\Middleware\InitializeTenantFromToken;
use App\Models\OwnerUser\OwnerUser;
use Illuminate\Database\DeadlockException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

class FinancialWriteTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach (['payments', 'invoices', 'cheques'] as $table) {
            DB::statement("create table $table (id integer primary key,amount integer, deleted_at text)");
        }
        (require database_path('migrations/tenant/2026_12_16_000004_financial_write_retries.php'))->up();
        DB::table('payments')->insert(['id' => 1, 'amount' => 0]);
        $this->actingAs((new OwnerUser)->forceFill(['id' => 1]), 'owner');
        Route::put('/test/payment/{id}', function (Request $request) {
            DB::table('payments')->increment('amount', $request->integer('amount'));

            return response()->json(['status' => 'OK'], $request->boolean('fail') ? 422 : 200);
        })->middleware(FinancialWrite::class.':payment');
    }

    public function test_duplicate_replays_before_revision_check_and_conflicts_do_not_write(): void
    {
        $url = 'http://tmart.accountingpro.local/test/payment/1';
        $payload = ['amount' => 5, 'revision' => 1];
        $key = ['Idempotency-Key' => 'same'];
        $this->putJson($url, $payload, $key)->assertOk();
        $this->putJson($url, array_reverse($payload, true), $key)->assertOk()->assertHeader('Idempotency-Replayed', 'true');
        $this->putJson($url, ['amount' => 9, 'revision' => 2], $key)->assertConflict();
        $this->putJson($url, $payload, ['Idempotency-Key' => 'second'])->assertConflict();
        $this->assertDatabaseHas('payments', ['amount' => 5, 'revision' => 2]);
        $this->assertDatabaseCount('financial_requests', 1);
        $this->putJson($url, ['amount' => 2, 'revision' => 2], ['Idempotency-Key' => 'second'])->assertOk();
        $this->assertDatabaseHas('payments', ['amount' => 7, 'revision' => 3]);
    }

    public function test_edits_require_a_positive_revision_before_claiming_a_key(): void
    {
        $url = 'http://tmart.accountingpro.local/test/payment/1';
        $this->putJson($url, ['amount' => 5])->assertUnprocessable();
        foreach ([[], ['revision' => null], ['revision' => true], ['revision' => 0], ['revision' => -1], ['revision' => 1.5], ['revision' => [1]]] as $input) {
            $this->putJson($url, $input + ['amount' => 5], ['Idempotency-Key' => 'legacy'])->assertUnprocessable();
        }
        $this->assertDatabaseCount('financial_requests', 0);
        $this->assertDatabaseHas('payments', ['amount' => 0, 'revision' => 1]);
    }

    public function test_delete_and_cheque_actions_require_the_original_revision_and_replay_once(): void
    {
        DB::table('cheques')->insert(['id' => 1, 'amount' => 0]);
        $revision = 1;
        foreach (['clear', 'cancel', 'delete'] as $action) {
            $method = $action === 'delete' ? 'DELETE' : 'POST';
            Route::match([$method], '/test/cheque/{id}/'.$action, function () use ($action) {
                DB::table('cheques')->increment('amount');
                if ($action === 'delete') {
                    DB::table('cheques')->update(['deleted_at' => now()]);
                }

                return response()->json(['status' => 'OK']);
            })->middleware(FinancialWrite::class.':cheque');
            $url = 'http://tmart.accountingpro.local/test/cheque/1/'.$action;
            $headers = ['Idempotency-Key' => $action];
            $this->json($method, $url, [], $headers)->assertUnprocessable();
            $this->json($method, $url, ['revision' => $revision + 1], $headers)->assertConflict();
            $payload = ['revision' => $revision];
            $this->json($method, $url, $payload, $headers)->assertOk();
            $this->json($method, $url, $payload, $headers)->assertOk()->assertHeader('Idempotency-Replayed', 'true');
            $this->json($method, $url, $payload)->assertConflict();
            $this->assertDatabaseHas('cheques', ['amount' => $revision, 'revision' => $revision + 1]);
            $revision++;
        }
    }

    public function test_failure_releases_key_and_reverts_revision_and_amount(): void
    {
        $key = ['Idempotency-Key' => 'failed'];
        $this->putJson('http://tmart.accountingpro.local/test/payment/1', ['revision' => 1, 'amount' => 2, 'fail' => true], $key)->assertStatus(422);
        $this->assertDatabaseCount('financial_requests', 0);
        $this->assertDatabaseHas('payments', ['amount' => 0, 'revision' => 1]);
        $this->putJson('http://tmart.accountingpro.local/test/payment/1', ['revision' => '1', 'amount' => 3], $key)->assertOk();
        $this->assertDatabaseHas('payments', ['amount' => 3, 'revision' => 2]);
    }

    public function test_rendered_deadlock_retries_the_entire_transaction_once(): void
    {
        $attempts = 0;
        Route::put('/test/deadlock/{id}', function () use (&$attempts) {
            DB::table('payments')->increment('amount', 7);
            if (++$attempts === 1) {
                return response()->json(['status' => 'ERROR'], 500)->withException(
                    new DeadlockException('Deadlock found when trying to get lock')
                );
            }

            return response()->json(['status' => 'OK']);
        })->middleware(FinancialWrite::class.':payment');
        $url = 'http://tmart.accountingpro.local/test/deadlock/1';
        $headers = ['Idempotency-Key' => 'recover'];
        $this->putJson($url, ['revision' => 1], $headers)->assertOk();
        $this->putJson($url, ['revision' => 1], $headers)->assertOk()->assertHeader('Idempotency-Replayed', 'true');
        $this->assertSame(2, $attempts);
        $this->assertDatabaseCount('financial_requests', 1);
        $this->assertDatabaseHas('payments', ['amount' => 7, 'revision' => 2]);
    }

    public function test_mobile_retry_cannot_follow_a_token_to_another_business(): void
    {
        $owner = (new OwnerUser)->forceFill(['id' => 1, 'is_active' => true]);
        $token = (new PersonalAccessToken)->forceFill(['selected_tenant_id' => 'new-business']);
        $owner->withAccessToken($token);
        $request = Request::create('/api/mobile/invoice', 'POST');
        $request->headers->set('X-Selected-Business', 'previous-business');
        $request->setUserResolver(fn () => $owner);
        $response = app(InitializeTenantFromToken::class)->handle($request, fn () => $this->fail('Stale request reached the controller'));
        $this->assertSame(409, $response->getStatusCode());
        $this->assertNull(tenant());
    }
}
