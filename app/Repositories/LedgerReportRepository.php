<?php

namespace App\Repositories;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

final class LedgerReportRepository
{
    public function filterDates(Builder $query, Request $request): void
    {
        foreach (['date' => '=', 'date_from' => '>=', 'date_upto' => '<='] as $field => $operator) {
            if (! $request->filled($field)) {
                continue;
            }
            $value = $request->input($field);
            // The date column is DATE. Preserve legacy timestamp handling for other input formats.
            if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) {
                $query->where('date', $operator, $value);
            } else {
                $query->whereDate('date', $operator, $value);
            }
        }
    }
}
