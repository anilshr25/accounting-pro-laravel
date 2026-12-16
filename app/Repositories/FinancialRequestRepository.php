<?php

namespace App\Repositories;

use Illuminate\Support\Facades\DB;

final class FinancialRequestRepository
{
    // A competing transaction waits on the unique key until the first commits or rolls back.
    public function claim(string $key, string $fingerprint): ?object
    {
        $requests = DB::table('financial_requests');
        if ($requests->insertOrIgnore(['request_key' => $key, 'fingerprint' => $fingerprint, 'created_at' => now()])) {
            return null;
        }

        return $requests->where('request_key', $key)->firstOrFail();
    }

    public function complete(string $key, string $result): void
    {
        DB::table('financial_requests')->where('request_key', $key)->update(['response' => $result]);
    }

    public function advance(string $document, int $id, int $expected): bool
    {
        $table = match ($document) {
            'invoice' => 'invoices','payment' => 'payments','cheque' => 'cheques',
        };

        return DB::table($table)->where('id', $id)->whereNull('deleted_at')
            ->where('revision', $expected)
            ->increment('revision') === 1;
    }

    public function prune(): void
    {
        DB::table('financial_requests')->where('created_at', '<', now()->subDays(7))->orderBy('created_at')->limit(250)->delete();
    }
}
