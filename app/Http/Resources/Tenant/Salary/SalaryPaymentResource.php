<?php

namespace App\Http\Resources\Tenant\Salary;

use Illuminate\Http\Resources\Json\JsonResource;

class SalaryPaymentResource extends JsonResource
{
    public function toArray($request)
    {
        return [
            'id' => $this->id,
            'salary_id' => $this->salary_id,
            'amount' => (float) $this->amount,
            'payment_date' => $this->payment_date?->format('Y-m-d'),
            'payment_miti' => $this->payment_miti,
            'remarks' => $this->remarks,
            'created_at' => $this->created_at,
        ];
    }
}
