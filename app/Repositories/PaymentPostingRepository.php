<?php

namespace App\Repositories;

use App\Models\Tenant\Cheque\Cheque;
use App\Models\Tenant\Customer\Customer;
use App\Models\Tenant\Ledger\Ledger;
use App\Models\Tenant\Payment\Payment;
use App\Models\Tenant\Supplier\Supplier;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

final class PaymentPostingRepository
{
    public function lockCheque(int $id): Cheque
    {
        return Cheque::query()->lockForUpdate()->findOrFail($id);
    }

    public function saveCheque(array $data, Model $party, ?Cheque $existing = null): Cheque
    {
        $cheque = $existing ?? new Cheque;
        $cheque->fill($data);
        $cheque->party()->associate($party);
        $cheque->saveOrFail();

        return $cheque;
    }

    public function cancel(Cheque $cheque): void
    {
        $cheque->ledgers()->delete();
        $cheque->is_posted = false;
        $cheque->saveOrFail();
    }

    public function lockPayment(int $id): Payment
    {
        return Payment::query()->lockForUpdate()->findOrFail($id);
    }

    public function lockParty(string $type, int $id): Model
    {
        $model = match ($type) {
            'customer' => Customer::class,
            'supplier' => Supplier::class,
            default => throw new InvalidArgumentException('Unknown payment party'),
        };

        return $model::query()->lockForUpdate()->findOrFail($id);
    }

    public function savePayment(array $data, Model $party, ?Payment $existing = null): Payment
    {
        $payment = $existing ?? new Payment;
        $payment->fill($data);
        $payment->party()->associate($party);
        $payment->saveOrFail();

        return $payment;
    }

    public function latest(Payment|Cheque $payment): ?Ledger
    {
        return Ledger::query()->where('party_type', $payment->party_type)
            ->where('party_id', $payment->party_id)->latest('date')->latest('id')->first();
    }

    public function post(Payment|Cheque $payment, array $values): void
    {
        $entry = $payment->ledgers()->first() ?? new Ledger;
        $entry->fill($values);
        $entry->reference()->associate($payment);
        $entry->saveOrFail();
        $payment->is_posted = true;
        $payment->saveOrFail();
    }

    public function remove(Payment|Cheque $payment): void
    {
        $payment->ledgers()->delete();
        $payment->deleteOrFail();
    }
}
