<?php

namespace App\Http\Controllers\Tenant\Cheque;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\Cheque\ChequeRequest;
use App\Services\Tenant\Cheque\ChequeService;
use Illuminate\Http\Request;

class ChequeController extends Controller
{
    protected $cheque;

    public function __construct(ChequeService $cheque)
    {
        $this->cheque = $cheque;
    }

    public function index(Request $request)
    {
        return $this->cheque->paginate($request, 25);
    }

    public function store(ChequeRequest $request)
    {
        $cheque = $this->cheque->store($request->validated());

        return response(['status' => 'OK'], 200);
    }

    public function show($id)
    {
        $cheque = $this->cheque->find($id, true);

        return response(['data' => $cheque], 200);
    }

    public function update(ChequeRequest $request, $id)
    {
        $cheque = $this->cheque->update($id, $request->validated());
        if ($cheque) {
            return response(['status' => 'OK'], 200);
        }

        return response(['status' => 'ERROR'], 500);
    }

    public function destroy($id)
    {
        if ($this->cheque->delete($id)) {
            return response(['status' => 'OK'], 200);
        }

        return response(['status' => 'ERROR'], 500);
    }

    public function chequeClear($id)
    {
        $cheque = $this->cheque->find($id);
        if (! $cheque) {
            return response(['status' => 'ERROR', 'message' => 'Cheque not found'], 404);
        }
        if ($cheque->status === 'cleared') {
            return response(['status' => 'OK', 'message' => 'Cheque already cleared'], 200);
        }
        $updated = $this->cheque->chequeClear($id, ['status' => 'cleared']);
        if ($updated) {
            return response(['status' => 'OK'], 200);
        }

        return response(['status' => 'ERROR'], 500);
    }

    public function chequeCancel(Request $request, $id)
    {
        $cheque = $this->cheque->find($id);
        if (! $cheque) {
            return response(['status' => 'ERROR', 'message' => 'Cheque not found'], 404);
        }
        if ($cheque->status === 'cancelled') {
            return response(['status' => 'OK', 'message' => 'Cheque already cancelled'], 200);
        }
        $data = [
            'status' => 'cancelled',
            'remarks' => $request->remarks ?? null,
        ];
        $updated = $this->cheque->chequeCancel($id, $data);
        if ($updated) {
            return response(['status' => 'OK'], 200);
        }

        return response(['status' => 'ERROR'], 500);
    }
}
