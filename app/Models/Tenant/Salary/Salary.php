<?php

namespace App\Models\Tenant\Salary;

use App\Models\Tenant\Employee\Employee;
use App\Services\Traits\Auditable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Salary extends Model
{
    use Auditable, HasFactory, SoftDeletes;

    protected $table = 'salaries';

    protected $fillable = [
        'employee_id',
        'month',
        'payment_date',
        'payment_miti',
        'payment_method',
        'amount',
        'bonus_amount',
        'deduction_amount',
        'status',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'bonus_amount' => 'decimal:2',
        'deduction_amount' => 'decimal:2',
        'payment_date' => 'date',
    ];

    public function employee()
    {
        return $this->belongsTo(Employee::class, 'employee_id');
    }

    public function payments()
    {
        return $this->hasMany(SalaryPayment::class);
    }

    public function getNetSalaryAttribute()
    {
        return max(
            0,
            (float) $this->amount
                + (float) $this->bonus_amount
                - (float) $this->deduction_amount
        );
    }

    public function getPaidAmountAttribute()
    {
        return (float) $this->payments()->sum('amount');
    }

    public function getRemainingAmountAttribute()
    {
        return max(0, $this->net_salary - $this->paid_amount);
    }

    public function getIsPaidAttribute()
    {
        return $this->remaining_amount <= 0;
    }

    public function scopePending($query)
    {
        return $query->whereIn('status', ['pending', 'partial']);
    }

    public function scopePaid($query)
    {
        return $query->where('status', 'paid');
    }
}
