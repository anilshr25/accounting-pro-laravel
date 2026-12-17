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
            $stats->put($metric, self::counter($stats->get($metric)));
        }

        $stats->put('capacity', self::counter($db->selectOne('SELECT @@GLOBAL.max_connections AS capacity')->capacity ?? null));

        return $stats->map(fn ($value) => (int) $value)->all();
    }

    public static function counter(mixed $value): int
    {
        // Redis and PDO can return integer counters as decimal strings.
        throw_unless(is_int($value) || (is_string($value) && ctype_digit($value)), \UnexpectedValueException::class);
        $counter = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        throw_if($counter === false, \UnexpectedValueException::class);

        return $counter;
    }
}
