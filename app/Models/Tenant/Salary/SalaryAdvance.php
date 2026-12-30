<?php

namespace App\Models\Tenant\Salary;

use App\Models\Tenant\Employee\Employee;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class SalaryAdvance extends Model
{
    use SoftDeletes;

    protected $table = 'salary_advances';

    protected $fillable = [
        'employee_id',
        'month',
        'amount',
        'adjusted_amount',
        'advance_date',
        'advance_miti',
        'payment_method',
        'reference',
        'status',
        'remarks',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'adjusted_amount' => 'decimal:2',
        'advance_date' => 'date',
    ];

    public function employee()
    {
        return $this->belongsTo(Employee::class, 'employee_id');
    }

    public function getRemainingAmountAttribute()
    {
        return max(
            0,
            (float) $this->amount - (float) $this->adjusted_amount
        );
    }
}
