<?php

namespace Tests\Feature;

use App\Http\Middleware\CheckBrowserOrigin;
use App\Http\Middleware\SetSessionCookie;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ReleaseSettingsTest extends TestCase
{
    public function test_release_check_rejects_test_settings(): void
    {
        $this->artisan('accounting:release-check')
            ->expectsOutput('Production mode and debug disabled')
            ->assertFailed();
    }

    public function test_stale_session_settings_keep_contexts_separate_and_block_release(): void
    {
        foreach ([null, ['admin' => null], ['admin' => 'a', 'owner' => 'a', 'user' => 'u'], ['admin' => 'bad name', 'owner' => 'o', 'user' => 'u']] as $names) {
            config(['session.context_cookies' => $names, 'session.secure' => true, 'session.http_only' => true]);
            foreach (['admin', 'owner', 'user'] as $role) {
                $request = Request::create('/api/auth/verify');
                $request->headers->set('X-Session-Context', $role);
                (new SetSessionCookie)->handle($request, fn () => response('ok'));
                $this->assertSame("accounting_{$role}_session", config('session.cookie'));
            }
            $this->artisan('accounting:release-check --preflight')
                ->expectsOutput('Secure isolated sessions')->assertFailed();
        }
    }

    public function test_each_session_uses_its_cached_cookie_name(): void
    {
        foreach (['admin', 'owner', 'user'] as $role) {
            config(["session.context_cookies.$role" => "custom_$role"]);
            $request = Request::create('/api/login', 'POST');
            $request->headers->set('X-Session-Context', $role);
            (new SetSessionCookie)->handle($request, fn () => response('ok'));
            $this->assertSame("custom_$role", config('session.cookie'));
        }
    }

    public function test_production_api_rejects_untrusted_browser_writes_but_accepts_native_requests(): void
    {
        $this->app['env'] = 'production';
        config(['cors.allowed_origins' => ['https://portal.example.test']]);
        foreach ([['https://portal.example.test', true, 200], ['https://other.example.test', true, 403], ['null', false, 403], [null, true, 403], [null, false, 200]] as [$origin,$cookies,$expected]) {
            $request = Request::create('/api/login', 'POST', [], $cookies ? ['session' => 'test'] : []);
            if ($origin !== null) {
                $request->headers->set('Origin', $origin);
            }
            try {
                $status = (new CheckBrowserOrigin)->handle($request, fn () => response('ok'))->getStatusCode();
            } catch (HttpException $e) {
                $status = $e->getStatusCode();
            }
            $this->assertSame($expected, $status);
        }
    }
}
