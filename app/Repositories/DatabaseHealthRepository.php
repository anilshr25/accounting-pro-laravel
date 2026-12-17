<?php

namespace App\Repositories;

use Illuminate\Support\Facades\DB;

final class DatabaseHealthRepository
{
    public function snapshot(): array
    {
        $db = DB::connection('central');
        $stats = $db->select("SHOW GLOBAL STATUS WHERE Variable_name IN ('Threads_connected','Threads_running','Max_used_connections','Connection_errors_max_connections','Aborted_connects','Connections','Uptime')");

        $stats = collect($stats)->pluck('Value', 'Variable_name');
        foreach (['Threads_connected', 'Connection_errors_max_connections'] as $metric) {
            throw_if(filter_var($stats->get($metric), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) === false, \UnexpectedValueException::class);
        }

        return $stats->map(fn ($value) => (int) $value)->all()
            + ['capacity' => (int) $db->selectOne('SELECT @@GLOBAL.max_connections AS capacity')->capacity];
    }
}
