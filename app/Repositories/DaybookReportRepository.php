<?php

namespace App\Repositories;

use App\Models\Tenant\Balance\Balance;
use App\Models\Tenant\Cheque\Cheque;
use App\Models\Tenant\Credit\Credit;
use App\Models\Tenant\Daybook\Daybook;
use App\Models\Tenant\Invoice\Return\InvoiceReturn;
use App\Models\Tenant\Payment\Payment;

class DaybookReportRepository
{
    public function daily(string $date, int $limit): array
    {
        $payments = Payment::where('date', $date)
            ->whereIn('payment_method', ['cash', 'fonepay', 'cardpay'])
            ->selectRaw('payment_method, sum(amount) as paid')->groupBy('payment_method')->pluck('paid', 'payment_method');
        $balances = Balance::where('date', $date)
            ->selectRaw('sum(opening_balance) as opening, sum(closing_balance) as closing')->first();

        return [
            'openingBalance' => (float) $balances->opening,
            'closingBalance' => $balances->closing === null ? null : (float) $balances->closing,
            'cashSales' => (float) ($payments['cash'] ?? 0),
            'fonepaySales' => (float) ($payments['fonepay'] ?? 0),
            'cardpaySales' => (float) ($payments['cardpay'] ?? 0),
            'creditSales' => (float) Credit::where('date', $date)->sum('amount'),
            'customerCheques' => (float) Cheque::where('date', $date)->sum('amount'),
            'salesReturns' => (float) InvoiceReturn::where('return_date', $date)->sum('total'),
            'entries' => Daybook::where('date', $date)->orderBy('id')->paginate($limit),
        ];
    }
}
