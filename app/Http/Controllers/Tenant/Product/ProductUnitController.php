<?php

namespace App\Http\Controllers\Tenant\Product;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\Product\ProductUnitRequest;
use App\Services\Tenant\Product\ProductUnitService;
use Illuminate\Http\Request;

class ProductUnitController extends Controller
{
    protected $unit;

    public function __construct(ProductUnitService $unit)
    {
        $this->unit = $unit;
    }

    public function index(Request $request)
    {
        if ($request->boolean('all')) {
            return $this->unit->all();
        }

        return $this->unit->paginate($request, 25);
    }

    public function store(ProductUnitRequest $request)
    {
        if ($this->unit->store($request->validated())) {
            return response(['status' => 'OK'], 200);
        }

        return response(['status' => 'ERROR'], 500);
    }

    public function show($id)
    {
        return response(['data' => $this->unit->find($id, true)], 200);
    }

    public function update(ProductUnitRequest $request, $id)
    {
        if ($this->unit->update($id, $request->validated())) {
            return response(['status' => 'OK'], 200);
        }

        return response(['status' => 'ERROR'], 500);
    }

    public function destroy($id)
    {
        if ($this->unit->delete($id)) {
            return response(['status' => 'OK'], 200);
        }

        return response(['status' => 'ERROR'], 500);
    }
}
