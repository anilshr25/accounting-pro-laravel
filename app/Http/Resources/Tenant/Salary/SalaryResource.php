<?php

namespace App\Http\Resources\Tenant\Salary;

use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;

class SalaryResource extends JsonResource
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
            'bonus_amount' => (float) $this->bonus_amount,
            'deduction_amount' => (float) $this->deduction_amount,
            'net_salary' => $this->net_salary,
            'paid_amount' => $this->paid_amount,
            'remaining_amount' => $this->remaining_amount,
            'payment_date' => $this->payment_date?->format('Y-m-d'),
            'payment_miti' => $this->payment_miti,
            'payment_method' => $this->payment_method,
            'status' => $this->status,
            'payments' => $this->whenLoaded('payments', function () {
                if ($this->payments instanceof LengthAwarePaginator) {
                    $paginated = $this->payments->toArray();

                    return [
                        'data' => SalaryPaymentResource::collection($this->payments->items())->resolve(),
                        'links' => [
                            'first' => $paginated['first_page_url'] ?? null,
                            'last' => $paginated['last_page_url'] ?? null,
                            'prev' => $paginated['prev_page_url'] ?? null,
                            'next' => $paginated['next_page_url'] ?? null,
                        ],
                        'meta' => Arr::except($paginated, [
                            'data',
                            'first_page_url',
                            'last_page_url',
                            'prev_page_url',
                            'next_page_url',
                        ]),
                    ];
                }

                return SalaryPaymentResource::collection($this->payments);
            }),
        ];
    }
}
