<?php

namespace App\Models\Tenant\Salary;

use Illuminate\Database\Eloquent\Model;

class SalaryPayment extends Model
{
    protected $fillable = [
        'salary_id',
        'amount',
        'payment_type',
        'payment_date',
        'payment_method',
        'reference',
        'remarks',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'payment_date' => 'date',
    ];

    public function salary()
    {
        return $this->belongsTo(Salary::class);
    }
}
