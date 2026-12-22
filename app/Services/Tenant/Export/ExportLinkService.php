<?php

namespace App\Services\Tenant\Export;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

class ExportLinkService
{
    private const TTL_MINUTES = 10;

    public function build(Request $request, string $routeName, string $exportType, array $filters, string $format): string
    {
        $token = Str::random(40);
        $expiresAt = now()->addMinutes(self::TTL_MINUTES);

        Cache::put($this->cacheKey($exportType, $token), $filters, $expiresAt);

        return $request->getSchemeAndHttpHost().URL::temporarySignedRoute($routeName, $expiresAt, [
            'context' => $filters['context'] ?? null,
            'actor' => $filters['actor'] ?? null,
            'business' => $filters['business'] ?? null,
            'format' => $format,
            'token' => $token,
        ], false);
    }

    public function parameters(Request $request, string $exportType): array
    {
        $token = (string) $request->query('token', '');

        abort_if($token === '', 403, 'Invalid export link.');

        $filters = Cache::get($this->cacheKey($exportType, $token));

        abort_unless(is_array($filters), 410, 'Export link has expired. Please generate a new one.');

        return $filters;
    }

    private function cacheKey(string $exportType, string $token): string
    {
        return "tenant_export:{$exportType}:{$token}";
    }
}
