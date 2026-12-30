<?php

namespace App\Repositories;

use App\Models\Tenant\Balance\Balance;
use App\Models\Tenant\Cheque\Cheque;
use App\Models\Tenant\Credit\Credit;
use App\Models\Tenant\Daybook\Daybook;
use App\Models\Tenant\Invoice\Return\InvoiceReturn;
use App\Models\Tenant\Payment\Payment;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

class DaybookReportRepository
{
    private const PAYMENT_METHODS = ['cash', 'fonepay', 'cardpay'];

    public function daily(string $date, int $limit, int $page = 1): array
    {
        $payments = Payment::where('date', $date)
            ->whereIn('payment_method', self::PAYMENT_METHODS)
            ->selectRaw('payment_method, sum(amount) as paid')->groupBy('payment_method')->pluck('paid', 'payment_method');
        $balances = Balance::where('date', $date)
            ->selectRaw('sum(opening_balance) as opening, sum(closing_balance) as closing')->first();
        $entries = $this->entries($date);

        return [
            'openingBalance' => (float) $balances->opening,
            'closingBalance' => $balances->closing === null ? null : (float) $balances->closing,
            'cashSales' => (float) ($payments['cash'] ?? 0),
            'fonepaySales' => (float) ($payments['fonepay'] ?? 0),
            'cardpaySales' => (float) ($payments['cardpay'] ?? 0),
            'creditSales' => (float) Credit::where('date', $date)->sum('amount'),
            'customerCheques' => (float) Cheque::where('date', $date)->sum('amount'),
            'salesReturns' => (float) InvoiceReturn::where('return_date', $date)->sum('total'),
            'entries' => new LengthAwarePaginator(
                $entries->forPage($page, $limit)->values(),
                $entries->count(),
                $limit,
                $page,
                ['path' => LengthAwarePaginator::resolveCurrentPath()]
            ),
        ];
    }

    private function entries(string $date): Collection
    {
        $entries = collect();

        Daybook::where('date', $date)->orderBy('id')->get()->each(
            fn (Daybook $daybook) => $entries->push($this->entry(
                $daybook->id,
                $daybook->date,
                $daybook->name,
                (float) $daybook->amount,
                $daybook->type,
                (float) $daybook->total_amount,
                $daybook->remarks,
            ))
        );

        Payment::with('party')->where('date', $date)
            ->whereIn('payment_method', self::PAYMENT_METHODS)
            ->orderBy('id')->get()->each(
                fn (Payment $payment) => $entries->push($this->entry(
                    $payment->id,
                    $payment->date,
                    $payment->party?->name ?? ucfirst((string) $payment->payment_method),
                    (float) $payment->amount,
                    $payment->payment_method,
                    (float) $payment->amount,
                    $payment->remarks,
                ))
            );

        Credit::with('customer')->where('date', $date)->orderBy('id')->get()->each(
            fn (Credit $credit) => $entries->push($this->entry(
                $credit->id,
                $credit->date,
                $credit->customer?->name ?? 'Credit',
                (float) $credit->amount,
                'credit',
                (float) $credit->amount,
                $credit->description,
            ))
        );

        Cheque::with('party')->where('date', $date)->orderBy('id')->get()->each(
            fn (Cheque $cheque) => $entries->push($this->entry(
                $cheque->id,
                $cheque->date,
                $cheque->party?->name ?? ($cheque->cheque_number ? 'Cheque '.$cheque->cheque_number : 'Cheque'),
                (float) $cheque->amount,
                'cheque',
                (float) $cheque->amount,
                $cheque->remarks,
            ))
        );

        InvoiceReturn::with('customer')->where('return_date', $date)->orderBy('id')->get()->each(
            fn (InvoiceReturn $return) => $entries->push($this->entry(
                $return->id,
                $return->return_date,
                $return->customer?->name ?? 'Sales Return',
                (float) $return->total,
                'sales_return',
                (float) $return->total,
                $return->remarks,
            ))
        );

        return $entries;
    }

    private function entry(
        int $id,
        mixed $date,
        ?string $name,
        float $amount,
        ?string $type,
        float $totalAmount,
        ?string $remarks,
    ): object {
        return (object) [
            'id' => $id,
            'date' => $date,
            'name' => $name,
            'amount' => $amount,
            'type' => $type,
            'total_amount' => $totalAmount,
            'remarks' => $remarks,
        ];
    }
}
