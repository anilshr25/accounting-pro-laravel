<?php

namespace App\Http\Resources\Tenant\Salary;

use Illuminate\Http\Resources\Json\JsonResource;

class SalaryAdvanceResource extends JsonResource
{
    public function toArray($request)
    {
        return [
            'id' => $this->id,
            'employee_id' => $this->employee_id,
            'employee_name' => $this->whenLoaded(
                'employee',
                fn () => trim(($this->employee?->first_name ?? '').' '.($this->employee?->last_name ?? ''))
            ),
            'month' => $this->month,
            'amount' => (float) $this->amount,
            'advance_date' => $this->advance_date?->format('Y-m-d'),
            'advance_miti' => $this->advance_miti,
            'payment_method' => $this->payment_method,
            'reference' => $this->reference,
            'status' => $this->status,
            'remarks' => $this->remarks,
        ];
    }
}
