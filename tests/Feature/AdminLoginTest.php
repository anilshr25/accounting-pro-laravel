<?php

namespace Tests\Feature;

use App\Services\LoginVerification;
use Tests\TestCase;

final class AdminLoginTest extends TestCase
{
    public function test_missing_token_is_a_validation_error_on_both_login_routes(): void
    {
        $this->mock(LoginVerification::class)->shouldNotReceive('validCaptcha');
        foreach (['admin', 'auth'] as $prefix) {
            $this->postJson("http://localhost/api/$prefix/login", [])
                ->assertUnprocessable()->assertJsonValidationErrors('token');
        }
    }

    public function test_missing_captcha_configuration_fails_closed_without_a_server_error(): void
    {
        config(['recaptcha.secret_key' => null]);
        $this->assertFalse(app(LoginVerification::class)->validCaptcha('fixture'));
    }

    public function test_rejected_admin_captcha_stops_before_credentials_are_checked(): void
    {
        $this->mock(LoginVerification::class)->shouldReceive('validCaptcha')->once()->with('invalid')->andReturnFalse();
        $this->postJson('http://localhost/api/admin/login', [
            'email' => 'admin@example.test',
            'password' => 'fixture',
            'token' => 'invalid',
        ])->assertUnprocessable()->assertJsonPath('status', 'ERROR');
        $this->assertGuest('admin');
    }
}
