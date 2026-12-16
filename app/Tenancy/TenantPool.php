<?php

namespace App\Tenancy;

use Illuminate\Support\Facades\DB;
use RuntimeException;

final class TenantPool
{
    // Only HTTP requests use the proxy. Provisioning and migrations need direct DDL access.
    public static function configure(): void
    {
        $pool = config('database.tenant_pool');
        $direct = config('database.connections.tenant');
        if (empty($pool['accounts_file']) || ($direct['driver'] ?? null) !== 'mysql') {
            return;
        }

        $accounts = json_decode(file_get_contents($pool['accounts_file']), true, 8, JSON_THROW_ON_ERROR);
        if (! is_array($accounts) || array_is_list($accounts)) {
            throw new RuntimeException('Invalid tenant pool account map.');
        }
        $schema = $direct['database'];
        if (! array_key_exists($schema, $accounts)) {
            return;
        }
        $account = $accounts[$schema];
        foreach (['username', 'password'] as $key) {
            if (! is_string($account[$key] ?? null) || $account[$key] === '') {
                throw new RuntimeException('Incomplete tenant pool credentials.');
            }
        }
        if (! $pool['host'] || $pool['port'] < 1 || $pool['port'] > 65535) {
            throw new RuntimeException('Invalid tenant pool endpoint.');
        }

        DB::purge('tenant');
        unset($direct['read'], $direct['write'], $direct['url']);
        config(['database.connections.tenant' => array_replace($direct, [
            'host' => $pool['host'],
            'port' => $pool['port'],
            'unix_socket' => '',
            'username' => $account['username'],
            'password' => $account['password'],
        ])]);
    }
}
