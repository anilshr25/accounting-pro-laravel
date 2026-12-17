<?php

namespace App\Tenancy;

use Illuminate\Support\Facades\Cache;
use Stancl\Tenancy\Contracts\TenancyBootstrapper;
use Stancl\Tenancy\Contracts\Tenant;

// Laravel's database store has no tag support. Keep its tables central and scope keys and locks.
final class DatabaseCacheBootstrapper implements TenancyBootstrapper
{
    private ?string $prefix = null;

    public function bootstrap(Tenant $tenant): void
    {
        $this->prefix = config('cache.prefix', '');
        $this->apply($this->prefix.'tenant:'.$tenant->getTenantKey().':');
    }

    public function revert(): void
    {
        if ($this->prefix !== null) {
            $this->apply($this->prefix);
            $this->prefix = null;
        }
    }

    private function apply(string $prefix): void
    {
        config(['cache.prefix' => $prefix]);
        app('cache')->forgetDriver('database');
        app()->forgetInstance('cache.store');
        Cache::clearResolvedInstance('cache');
    }
}
