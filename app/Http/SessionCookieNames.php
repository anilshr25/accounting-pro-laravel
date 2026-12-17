<?php

declare(strict_types=1);

namespace App\Http;

final class SessionCookieNames
{
    private const DEFAULTS = [
        'admin' => 'accounting_admin_session',
        'owner' => 'accounting_owner_session',
        'user' => 'accounting_user_session',
    ];

    public static function valid(mixed $names): bool
    {
        if (! is_array($names) || count($names) !== count(self::DEFAULTS)) {
            return false;
        }

        foreach (self::DEFAULTS as $role => $_) {
            $name = $names[$role] ?? null;
            if (! is_string($name) || ! preg_match('/^[a-zA-Z0-9_-]+$/D', $name)) {
                return false;
            }
        }

        return count(array_unique($names)) === count($names);
    }

    public static function forContext(string $context): string
    {
        $names = config('session.context_cookies');

        // A previous release's cached configuration may lack the entire map.
        return self::valid($names) ? $names[$context] : self::DEFAULTS[$context];
    }
}
