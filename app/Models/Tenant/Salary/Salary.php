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
        if ($this->status === 'paid') {
            return $this->net_salary;
        }

        $paid = (float) $this->payments()->sum('amount');

        $unlinkedAdvances = SalaryAdvance::query()
            ->where('employee_id', $this->employee_id)
            ->sum('adjusted_amount')
            - SalaryPayment::query()
                ->whereIn('salary_id', Salary::query()->where('employee_id', $this->employee_id)->pluck('id'))
                ->sum('amount');

        $latestSalaryId = Salary::query()
            ->where('employee_id', $this->employee_id)
            ->orderByDesc('month')
            ->orderByDesc('id')
            ->value('id');

        if ($unlinkedAdvances > 0 && $latestSalaryId === $this->id) {
            $paid += (float) $unlinkedAdvances;
        }

        return min($this->net_salary, $paid);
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
