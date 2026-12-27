<?php

namespace App\Http\Controllers\Tenant\Salary;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\Salary\SalaryAdvanceAdjustmentRequest;
use App\Http\Requests\Tenant\Salary\SalaryAdvanceRequest;
use App\Http\Requests\Tenant\Salary\SalaryPaymentRequest;
use App\Http\Requests\Tenant\Salary\SalaryRequest;
use App\Http\Resources\Tenant\Salary\SalaryAdvanceResource;
use App\Http\Resources\Tenant\Salary\SalaryPaymentResource;
use App\Services\Tenant\Salary\SalaryService;
use Illuminate\Http\Request;

class SalaryController extends Controller
{
    protected $salary;

    public function __construct(SalaryService $salary)
    {
        $this->salary = $salary;
    }

    public function index(Request $request)
    {
        return $this->salary->paginate($request, 25);
    }

    public function employeeSalaries(Request $request, $employeeId)
    {
        return $this->salary->employeeSalaries($request, $employeeId, 25);
    }

    public function search(Request $request)
    {
        return $this->salary->search($request, 10);
    }

    public function store(SalaryRequest $request)
    {
        $salary = $this->salary->store($request->validated());
        if ($salary) {
            return response(['status' => 'OK'], 200);
        }

        return response(['status' => 'ERROR'], 500);
    }

    public function show(Request $request, $id)
    {
        $salary = $this->salary->find($id, true, $request);

        if (! $salary) {
            return response([
                'status' => 'ERROR',
                'message' => 'Salary not found.',
            ], 404);
        }

        return response(['status' => 'OK', 'data' => $salary], 200);
    }

    public function update(SalaryRequest $request, $id)
    {
        $salary = $this->salary->update($id, $request->validated());
        if ($salary) {
            return response(['status' => 'OK'], 200);
        }

        return response(['status' => 'ERROR'], 500);
    }

    public function destroy($id)
    {
        if ($this->salary->delete($id)) {
            return response(['status' => 'OK'], 200);
        }

        return response(['status' => 'ERROR'], 500);
    }

    public function payment(SalaryPaymentRequest $request, $id)
    {
        $payment = $this->salary->recordPayment(
            $id,
            $request->validated()
        );

        return response([
            'status' => 'OK',
            'message' => 'Salary payment recorded successfully.',
            'data' => new SalaryPaymentResource($payment),
        ], 201);
    }

    public function advance(SalaryAdvanceRequest $request)
    {
        $advance = $this->salary->recordAdvance(
            $request->validated()
        );

        return response([
            'status' => 'OK',
            'message' => 'Advance salary recorded successfully.',
            'data' => $advance,
        ], 201);
    }

    public function showAdvance($id)
    {
        $advance = $this->salary->findAdvance($id);

        if (! $advance) {
            return response([
                'status' => 'ERROR',
                'message' => 'Salary advance not found.',
            ], 404);
        }

        return response([
            'status' => 'OK',
            'data' => $advance,
        ], 200);
    }

    public function updateAdvance(SalaryAdvanceRequest $request, $id)
    {
        $advance = $this->salary->updateAdvance($id, $request->validated());

        return response([
            'status' => 'OK',
            'message' => 'Advance salary updated successfully.',
            'data' => new SalaryAdvanceResource($advance->load('employee')),
        ], 200);
    }

    public function adjustAdvance(
        SalaryAdvanceAdjustmentRequest $request
    ) {
        $data = $request->validated();

        $advance = $this->salary->adjustAdvance(
            $data['advance_id'],
            $data['salary_id'],
            $data['amount']
        );

        return response([
            'status' => 'OK',
            'message' => 'Advance salary adjusted successfully.',
            'data' => new SalaryAdvanceResource($advance->load('employee')),
        ], 200);
    }

    public function advances(Request $request)
    {
        return $this->salary->paginateAdvances($request, 25);
    }
}
