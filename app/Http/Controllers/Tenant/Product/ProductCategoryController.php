<?php

namespace App\Http\Controllers\Tenant\Product;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\Product\ProductCategoryRequest;
use App\Services\Tenant\Product\ProductCategoryService;
use Illuminate\Http\Request;

class ProductCategoryController extends Controller
{
    protected $category;

    public function __construct(ProductCategoryService $category)
    {
        $this->category = $category;
    }

    public function index(Request $request)
    {
        if ($request->boolean('all')) {
            return $this->category->all();
        }

        return $this->category->paginate($request, 25);
    }

    public function store(ProductCategoryRequest $request)
    {
        if ($this->category->store($request->validated())) {
            return response(['status' => 'OK'], 200);
        }

        return response(['status' => 'ERROR'], 500);
    }

    public function show($id)
    {
        return response(['data' => $this->category->find($id, true)], 200);
    }

    public function update(ProductCategoryRequest $request, $id)
    {
        if ($this->category->update($id, $request->validated())) {
            return response(['status' => 'OK'], 200);
        }

        return response(['status' => 'ERROR'], 500);
    }

    public function destroy($id)
    {
        if ($this->category->delete($id)) {
            return response(['status' => 'OK'], 200);
        }

        return response(['status' => 'ERROR'], 500);
    }
}
