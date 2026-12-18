<?php

namespace App\Services\Tenant\Ledger;

use App\Models\Tenant\Cheque\Cheque;
use App\Models\Tenant\Payment\Payment;
use App\Repositories\PaymentPostingRepository;

final class PartyPostingService
{
    public function __construct(private readonly PaymentPostingRepository $posting, private readonly LedgerService $ledger) {}

    // Both payment and cheque writers hold the party lock for the entire transaction.
    public function append(Payment|Cheque $payment): void
    {
        $party = $payment->party;
        $latest = $this->posting->latest($payment);
        $append = ! $latest || ($latest->balance !== null && $latest->date <= $payment->date);
        $opening = $payment->party_type === 'customer' ? $party->credit_balance : $party->opening_balance;
        $this->post($payment, $latest->balance ?? $opening ?? 0);
        if (! $append) {
            $this->rebuild($payment->party_type, $payment->party_id, $payment->date?->toDateString());
        }
    }

    public function post(Payment|Cheque $payment, $base): void
    {
        $customer = $payment->party_type === 'customer';
        $this->posting->post($payment, [
            'date' => $payment->date,
            'miti' => $payment->miti,
            'party_type' => $payment->party_type,
            'party_id' => $payment->party_id,
            'debit' => $customer ? $payment->amount : 0,
            'credit' => $customer ? 0 : $payment->amount,
            'balance' => (round($base * 100) - round($payment->amount * 100)) / 100,
            'remarks' => $payment instanceof Cheque ? 'Cheque' : 'Payment',
        ]);
    }

    public function rebuild(string $type, int $id, ?string $date): void
    {
        if ($this->ledger->adjustBalances($type, $id, $date) === false) {
            throw new \RuntimeException('Payment balance recalculation failed');
        }
    }
}
