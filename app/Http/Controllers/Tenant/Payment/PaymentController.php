<?php

namespace App\Http\Controllers\Tenant\Payment;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\Payment\PaymentRequest;
use App\Http\Resources\Tenant\Payment\PaymentResource;
use App\Services\Tenant\Payment\PaymentService;
use Illuminate\Http\Request;

class PaymentController extends Controller
{
    protected $payment;

    public function __construct(PaymentService $payment)
    {
        $this->payment = $payment;
    }

    public function index(Request $request)
    {
        return $this->payment->paginate($request, 25);
    }

    public function store(PaymentRequest $request)
    {
        $payment = $this->payment->store($request->validated());

        return response(['status' => 'OK', 'data' => new PaymentResource($payment)], 200);
    }

    public function show($id)
    {
        $payment = $this->payment->find($id, true);

        return response(['data' => $payment], 200);
    }

    public function update(PaymentRequest $request, $id)
    {
        $payment = $this->payment->update($id, $request->validated());
        if ($payment) {
            return response(['status' => 'OK'], 200);
        }

        return response(['status' => 'ERROR'], 500);
    }

    public function destroy($id)
    {
        if ($this->payment->delete($id)) {
            return response(['status' => 'OK'], 200);
        }

        return response(['status' => 'ERROR'], 500);
    }
}
