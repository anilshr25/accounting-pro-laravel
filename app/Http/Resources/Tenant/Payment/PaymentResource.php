<?php

namespace App\Http\Resources\Tenant\Payment;

use Illuminate\Http\Resources\Json\JsonResource;

class PaymentResource extends JsonResource
{
    public function toArray($request)
    {
        return [
            'revision' => (int) ($this->revision ?? 1),
            'id' => $this->id,
            'party_id' => $this->party_id,
            'party' => $this->party->name ?? null,
            'date' => $this->date?->format('Y-m-d'),
            'formatted_date' => $this->date?->format('d M Y'),
            'miti' => $this->miti,
            'amount' => $this->amount,
            'payment_method' => $this->payment_method,
            'shift' => $this->shift,
            'transaction_id' => $this->transaction_id,
            'remarks' => $this->remarks,
        ];
    }
}
