<?php

namespace App\Services\Tenant\Salary;

use App\Http\Resources\Tenant\Salary\SalaryAdvanceResource;
use App\Http\Resources\Tenant\Salary\SalaryResource;
use App\Models\Tenant\Salary\Salary;
use App\Models\Tenant\Salary\SalaryAdvance;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SalaryService
{
    protected $salary;

    public function __construct(Salary $salary)
    {
        $this->salary = $salary;
    }

    public function paginate($request, $limit = 25)
    {
        $salary = $this->salary
            ->with('employee')
            ->when($request->filled('employee_id'), function ($query) use ($request) {
                $query->where('employee_id', $request->employee_id);
            })
            ->when($request->filled('month'), function ($query) use ($request) {
                $query->where('month', $request->month);
            })
            ->when($request->filled('payment_miti'), function ($query) use ($request) {
                $query->where('payment_miti', 'like', "%{$request->payment_miti}%");
            })
            ->when($request->filled('status'), function ($query) use ($request) {
                $query->where('status', $request->status);
            })
            ->when($request->filled('payment_method'), function ($query) use ($request) {
                $query->where('payment_method', $request->payment_method);
            })
            ->latest()
            ->paginate($request->limit ?? $limit);

        return SalaryResource::collection($salary);
    }

    public function employeeSalaries($request, $employeeId, $limit = 25)
    {
        $paymentLimit = max(1, min(100, $request->integer('limit', $limit)));
        $paymentPage = max(1, $request->integer('page', 1));

        $salaries = $this->salary
            ->with('employee')
            ->where('employee_id', $employeeId)
            ->when($request->filled('month'), function ($query) use ($request) {
                $query->where('month', $request->month);
            })
            ->when($request->filled('payment_miti'), function ($query) use ($request) {
                $query->where('payment_miti', 'like', "%{$request->payment_miti}%");
            })
            ->when($request->filled('status'), function ($query) use ($request) {
                $query->where('status', $request->status);
            })
            ->when($request->filled('payment_method'), function ($query) use ($request) {
                $query->where('payment_method', $request->payment_method);
            })
            ->latest()
            ->get();

        $salaries->each(function ($salary) use ($paymentLimit, $paymentPage) {
            $payments = $salary->payments()
                ->orderBy('id')
                ->paginate($paymentLimit, ['*'], 'page', $paymentPage)
                ->withQueryString();

            $salary->setRelation('payments', $payments);
        });

        return SalaryResource::collection($salaries);
    }

    public function search($request, $limit = 10)
    {
        $salary = $this->salary
            ->with(['employee', 'payments'])
            ->when($request->filled('employee_id'), function ($query) use ($request) {
                $query->where('employee_id', $request->employee_id);
            })
            ->when($request->filled('month'), function ($query) use ($request) {
                $query->where('month', 'like', "%{$request->month}%");
            })
            ->when($request->filled('payment_miti'), function ($query) use ($request) {
                $query->where('payment_miti', 'like', "%{$request->payment_miti}%");
            })
            ->orderBy('id', 'DESC')
            ->limit($limit)
            ->get();

        return SalaryResource::collection($salary);
    }

    public function store($data)
    {
        try {
            return DB::transaction(function () use ($data) {

                $salary = $this->salary->create($data);

                if ($salary->status !== 'paid') {
                    $this->autoAdjustAdvances($salary);
                }

                $salary = $salary->fresh();

                $this->generateNextMonthSalary($salary);

                return $salary;
            });
        } catch (\Exception $ex) {
            throw $ex;
        }
    }

    public function find($id, $resource = false, $request = null)
    {
        $query = $this->salary->with('employee');

        if (! ($resource && $request)) {
            $query->with('payments');
        }

        $salary = $query->find($id);

        if (! $salary) {
            return null;
        }

        if ($resource && $request) {
            $limit = max(1, min(100, $request->integer('limit', 25)));
            $page = max(1, $request->integer('page', 1));

            $payments = $salary->payments()
                ->orderBy('id')
                ->paginate($limit, ['*'], 'page', $page)
                ->withQueryString();

            $salary->setRelation('payments', $payments);
        }

        return $resource ? new SalaryResource($salary) : $salary;
    }

    public function update($id, $data)
    {
        try {
            $salary = $this->find($id);
            if (! $salary) {
                return false;
            }

            return DB::transaction(function () use ($salary, $data) {

                $salary->update($data);

                $salary = $salary->fresh();

                if ($salary->status !== 'paid') {
                    $this->autoAdjustAdvances($salary);
                    $salary = $salary->fresh();
                    $this->updateSalaryStatus($salary);
                }

                return $salary->fresh();
            });
        } catch (\Exception $ex) {
            return false;
        }
    }

    public function delete($id)
    {
        try {
            $salary = $this->find($id);
            if (! $salary) {
                return false;
            }

            return $salary->delete();
        } catch (\Exception $ex) {
            return false;
        }
    }

    public function calculateSalary($salary)
    {
        return max(
            0,
            (float) $salary->amount
                + (float) $salary->bonus_amount
                - (float) $salary->deduction_amount
        );
    }

    public function recordPayment($salaryId, array $data)
    {
        return DB::transaction(function () use ($salaryId, $data) {

            $salary = Salary::whereKey($salaryId)
                ->lockForUpdate()
                ->firstOrFail();

            $remaining = (float) $salary->remaining_amount;

            if ($remaining <= 0) {
                throw ValidationException::withMessages([
                    'salary' => ['Salary is already paid.'],
                ]);
            }

            $payment = $salary->payments()->create([
                'amount' => $remaining,
                'payment_date' => $data['payment_date'] ?? $salary->payment_date?->toDateString() ?? now()->toDateString(),
                'payment_miti' => $data['payment_miti'] ?? $salary->payment_miti,
                'remarks' => 'Salary payment',
            ]);

            $this->updateSalaryStatus($salary);

            return $payment->fresh();
        });
    }

    public function recordAdvance(array $data)
    {
        return DB::transaction(function () use ($data) {

            $advanceDate = isset($data['advance_date']) && $data['advance_date']
                ? Carbon::parse($data['advance_date'])
                : now();

            $advance = SalaryAdvance::create([
                'employee_id' => $data['employee_id'],
                'month' => $data['month'] ?? $advanceDate->format('Y-m'),
                'amount' => $data['amount'],
                'adjusted_amount' => 0,
                'advance_date' => $advanceDate->toDateString(),
                'advance_miti' => $data['advance_miti'] ?? null,
                'payment_method' => $data['payment_method'] ?? null,
                'reference' => $data['reference'] ?? null,
                'status' => 'pending',
                'remarks' => $data['remarks'] ?? null,
            ]);

            $this->adjustAdvanceAgainstOpenSalary($advance);

            return $advance->fresh();
        });
    }

    protected function generateNextMonthSalary(Salary $salary): void
    {
        if (empty($salary->month) || empty($salary->employee_id)) {
            return;
        }

        try {
            $nextMonth = Carbon::createFromFormat('Y-m', $salary->month)
                ->startOfMonth()
                ->addMonthNoOverflow();
        } catch (\Throwable $ex) {
            return;
        }

        $baseDate = $salary->payment_date ? $salary->payment_date->copy() : now();
        $nextPaymentDate = $baseDate->copy()->setDate(
            $nextMonth->year,
            $nextMonth->month,
            min($baseDate->day, $nextMonth->daysInMonth)
        );

        Salary::query()->firstOrCreate(
            [
                'employee_id' => $salary->employee_id,
                'month' => $nextMonth->format('Y-m'),
            ],
            [
                'amount' => $salary->amount,
                'bonus_amount' => 0,
                'deduction_amount' => 0,
                'payment_date' => $nextPaymentDate->toDateString(),
                'payment_method' => $salary->payment_method,
                'status' => 'pending',
            ]
        );
    }

    protected function adjustAdvanceAgainstOpenSalary(SalaryAdvance $advance): void
    {
        $salary = Salary::query()
            ->where('employee_id', $advance->employee_id)
            ->whereIn('status', ['pending', 'partial'])
            ->orderBy('month')
            ->orderBy('id')
            ->lockForUpdate()
            ->first();

        if (! $salary) {
            return;
        }

        $salaryRemaining = $this->calculateSalary($salary)
            - (float) $salary->payments()->sum('amount');

        $advanceRemaining = (float) $advance->amount
            - (float) $advance->adjusted_amount;

        $amount = min($advanceRemaining, $salaryRemaining);

        if ($amount <= 0) {
            return;
        }

        $this->adjustAdvance($advance->id, $salary->id, $amount);
    }

    protected function updateSalaryStatus($salary)
    {
        $netSalary = $this->calculateSalary($salary);

        $paidAmount = (float) $salary->payments()->sum('amount');

        $status = 'pending';

        if ($paidAmount >= $netSalary && $netSalary > 0) {
            $status = 'paid';
        } elseif ($paidAmount > 0) {
            $status = 'partial';
        }

        $salary->update(['status' => $status]);

        return $salary;
    }

    public function findAdvance($id)
    {
        $advance = SalaryAdvance::query()
            ->with('employee')
            ->find($id);

        if (! $advance) {
            return null;
        }

        return new SalaryAdvanceResource($advance);
    }

    public function updateAdvance($id, array $data)
    {
        return DB::transaction(function () use ($id, $data) {

            $advance = SalaryAdvance::whereKey($id)
                ->lockForUpdate()
                ->firstOrFail();

            if (array_key_exists('amount', $data)) {
                $amount = (float) $data['amount'];
                $adjustedAmount = (float) $advance->adjusted_amount;

                if ($amount < $adjustedAmount) {
                    throw ValidationException::withMessages([
                        'amount' => [
                            'Amount cannot be less than the already adjusted amount.',
                        ],
                    ]);
                }
            }

            $advance->update($data);

            $adjustedAmount = (float) $advance->adjusted_amount;
            $amount = (float) $advance->amount;

            $advance->status = $adjustedAmount >= $amount
                ? 'adjusted'
                : ($adjustedAmount > 0 ? 'partial' : 'pending');

            $advance->save();

            return $advance->fresh();
        });
    }

    public function adjustAdvance($advanceId, $salaryId, $amount)
    {
        return DB::transaction(function () use ($advanceId, $salaryId, $amount) {

            $advance = SalaryAdvance::whereKey($advanceId)
                ->lockForUpdate()
                ->firstOrFail();

            $salary = Salary::whereKey($salaryId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($advance->employee_id != $salary->employee_id) {
                throw ValidationException::withMessages([
                    'salary_id' => ['Advance and salary employee do not match.'],
                ]);
            }

            $amount = (float) $amount;

            $advanceRemaining = (float) $advance->amount
                - (float) $advance->adjusted_amount;

            $salaryRemaining = $this->calculateSalary($salary)
                - (float) $salary->payments()->sum('amount');

            if (
                $amount <= 0 ||
                $amount > $advanceRemaining ||
                $amount > $salaryRemaining
            ) {

                throw ValidationException::withMessages([
                    'amount' => ['Invalid advance adjustment amount.'],
                ]);
            }

            $salary->payments()->create([
                'amount' => $amount,
                'payment_date' => $advance->advance_date?->toDateString() ?? now()->toDateString(),
                'payment_miti' => $advance->advance_miti,
                'remarks' => 'Advance salary adjustment',
            ]);

            $advance->adjusted_amount =
                (float) $advance->adjusted_amount + $amount;

            $advance->status =
                $advance->adjusted_amount >= $advance->amount
                ? 'adjusted'
                : 'partial';

            $advance->save();

            $this->updateSalaryStatus($salary);

            return $advance->fresh();
        });
    }

    public function paginateAdvances($request, $limit = 25)
    {
        $advances = SalaryAdvance::with('employee')
            ->when($request->filled('employee_id'), function ($query) use ($request) {
                $query->where('employee_id', $request->employee_id);
            })
            ->when($request->filled('status'), function ($query) use ($request) {
                $query->where('status', $request->status);
            })
            ->when($request->filled('advance_miti'), function ($query) use ($request) {
                $query->where('advance_miti', 'like', "%{$request->advance_miti}%");
            })
            ->when($request->filled('date_from'), function ($query) use ($request) {
                $query->whereDate('advance_date', '>=', $request->date_from);
            })
            ->when($request->filled('date_upto'), function ($query) use ($request) {
                $query->whereDate('advance_date', '<=', $request->date_upto);
            })
            ->latest('advance_date')
            ->latest('id')
            ->paginate($request->limit ?? $limit);

        return SalaryAdvanceResource::collection($advances);
    }

    public function autoAdjustAdvances($salary)
    {
        return DB::transaction(function () use ($salary) {

            $salary = Salary::whereKey($salary->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($salary->status === 'paid') {
                return $salary->fresh();
            }

            $salaryRemaining = $this->calculateSalary($salary)
                - (float) $salary->payments()->sum('amount');

            if ($salaryRemaining <= 0) {
                return $salary->fresh();
            }

            $advances = SalaryAdvance::where('employee_id', $salary->employee_id)
                ->whereIn('status', ['pending', 'partial'])
                ->whereDate('advance_date', '<=', now())
                ->orderBy('advance_date')
                ->lockForUpdate()
                ->get();

            foreach ($advances as $advance) {

                if ($salaryRemaining <= 0) {
                    break;
                }

                $advanceRemaining = (float) $advance->amount
                    - (float) $advance->adjusted_amount;

                if ($advanceRemaining <= 0) {
                    continue;
                }

                $adjustmentAmount = min(
                    $advanceRemaining,
                    $salaryRemaining
                );

                $this->adjustAdvance(
                    $advance->id,
                    $salary->id,
                    $adjustmentAmount
                );

                $salaryRemaining -= $adjustmentAmount;
            }

            return $salary->fresh();
        });
    }
}
