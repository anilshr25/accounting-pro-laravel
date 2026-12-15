<?php

namespace App\Services\Tenant\Product;

use App\Http\Resources\Tenant\Product\ProductCategoryResource;
use App\Models\Tenant\Product\Product;
use App\Models\Tenant\Product\ProductCategory;

class ProductCategoryService
{
    protected $category;

    public function __construct(ProductCategory $category)
    {
        $this->category = $category;
    }

    public function paginate($request, $limit = 25)
    {
        $categories = $this->category
            ->when($request->filled('search'), function ($query) use ($request) {
                $query->where('name', 'like', "%{$request->search}%");
            })
            ->orderBy('name')
            ->paginate($request->limit ?? $limit);

        return ProductCategoryResource::collection($categories);
    }

    public function all()
    {
        return ProductCategoryResource::collection($this->category->orderBy('name')->get());
    }

    public function store(array $data)
    {
        try {
            return $this->category->create($data);
        } catch (\Exception $ex) {
            return false;
        }
    }

    public function find($id, $resource = false)
    {
        $category = $this->category->find($id);

        if (! $category) {
            return null;
        }

        return $resource ? new ProductCategoryResource($category) : $category;
    }

    public function update($id, array $data)
    {
        try {
            $category = $this->find($id);
            if (! $category) {
                return false;
            }

            $updated = $category->update($data);

            if (array_key_exists('name', $data)) {
                Product::query()
                    ->where('product_category_id', $id)
                    ->update(['category' => $category->name]);
            }

            return $updated;
        } catch (\Exception $ex) {
            return false;
        }
    }

    public function delete($id)
    {
        try {
            $category = $this->find($id);
            if (! $category) {
                return false;
            }

            Product::query()
                ->where('product_category_id', $id)
                ->update(['product_category_id' => null, 'category' => null]);

            return $category->delete();
        } catch (\Exception $ex) {
            return false;
        }
    }
}
