<?php

namespace App\Http\Controllers\Tenant\Product;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\Product\ProductTypeRequest;
use App\Services\Tenant\Product\ProductTypeService;
use Illuminate\Http\Request;

class ProductTypeController extends Controller
{
    protected $type;

    public function __construct(ProductTypeService $type)
    {
        $this->type = $type;
    }

    public function index(Request $request)
    {
        if ($request->boolean('all')) {
            return $this->type->all();
        }

        return $this->type->paginate($request, 25);
    }

    public function store(ProductTypeRequest $request)
    {
        if ($this->type->store($request->validated())) {
            return response(['status' => 'OK'], 200);
        }

        return response(['status' => 'ERROR'], 500);
    }

    public function show($id)
    {
        return response(['data' => $this->type->find($id, true)], 200);
    }

    public function update(ProductTypeRequest $request, $id)
    {
        if ($this->type->update($id, $request->validated())) {
            return response(['status' => 'OK'], 200);
        }

        return response(['status' => 'ERROR'], 500);
    }

    public function destroy($id)
    {
        if ($this->type->delete($id)) {
            return response(['status' => 'OK'], 200);
        }

        return response(['status' => 'ERROR'], 500);
    }
}
