<?php

namespace App\Services;

use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Cache;
use ReCaptcha\ReCaptcha;

class LoginVerification
{
    public function ensurePasswordLoginAllowed(bool $emailVerification, bool $mfa): void
    {
        if ($emailVerification || $mfa) {
            throw new HttpResponseException(response()->json([
                'status' => 'VERIFICATION_REQUIRED',
                'message' => 'Additional verification is required. Contact your administrator.',
            ], 403));
        }
    }

    public function validCaptcha(string $token): bool
    {
        if (! config('recaptcha.enabled', true)) {
            return true;
        }

        $secret = config('recaptcha.secret_key');
        if (! is_string($secret) || trim($secret) === '') {
            return false;
        }

        return (new ReCaptcha($secret))
            ->setExpectedAction('login')
            ->verify($token)->isSuccess();
    }

    // The initial request precedes selection of the owner or staff session cookie.
    private function key(string $token, string $email): string
    {
        return 'login-proof:'.hash('sha256', json_encode([$token, $email], JSON_THROW_ON_ERROR));
    }

    public function issue(string $token, string $email, string $guard, int $id): void
    {
        Cache::put($this->key($token, $email), [$guard, $id], 90);
    }

    public function consume(string $token, string $email): ?array
    {
        $key = $this->key($token, $email);
        $proof = Cache::lock($key.':lock', 5)->get(fn () => Cache::pull($key));

        return is_array($proof) ? $proof : null;
    }
}
