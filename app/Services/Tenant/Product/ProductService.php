<?php

namespace App\Services\Tenant\Product;

use App\Http\Resources\Tenant\Product\ProductResource;
use App\Models\Tenant\Product\Product;
use App\Services\Tenant\Inventory\StockService;
use Illuminate\Support\Facades\DB;

class ProductService
{
    protected $product;

    public function __construct(Product $product)
    {
        $this->product = $product;
    }

    public function paginate($request, $limit = 25)
    {
        $products = $this->product
            ->with('subGroup.group')
            ->when($request->filled('search'), function ($query) use ($request) {
                $search = $request->search;
                $query->where(function ($q) use ($search) {
                    $q->orWhere('product_name', 'like', "%{$search}%")
                        ->orWhere('unit', 'like', "%{$search}%")
                        ->orWhere('category', 'like', "%{$search}%")
                        ->orWhere('type', 'like', "%{$search}%")
                        ->orWhere('code', 'like', "%{$search}%");
                    if (is_numeric($search)) {
                        $q->orWhere('sell_price', $search)
                            ->orWhere('cost_price', $search)
                            ->orWhere('quantity', $search);
                    }
                });
            })
            ->when($request->filled('product_name'), function ($query) use ($request) {
                $query->where('product_name', 'like', "%{$request->product_name}%");
            })
            ->when($request->filled('unit'), function ($query) use ($request) {
                $query->where('unit', $request->unit);
            })
            ->when($request->filled('category'), function ($query) use ($request) {
                $query->where('category', $request->category);
            })
            ->when($request->filled('type'), function ($query) use ($request) {
                $query->where('type', $request->type);
            })
            ->when($request->filled('code'), function ($query) use ($request) {
                $query->where('code', $request->code);
            })
            ->when($request->filled('sub_group_id'), function ($query) use ($request) {
                $query->where('sub_group_id', $request->sub_group_id);
            })
            ->orderBy('created_at', 'ASC')
            ->paginate($request->limit ?? $limit);

        return ProductResource::collection($products);
    }

    public function store(array $data)
    {
        try {
            return DB::transaction(function () use ($data) {
                $quantity = $data['quantity'] ?? 0;
                unset($data['quantity']);

                $product = $this->product->create($data);

                if ((float) $quantity > 0) {
                    StockService::setOpeningStock($product, $quantity);
                    $product->refresh();
                }

                return $product;
            });
        } catch (\Exception $ex) {
            return false;
        }
    }

    public function find($id, $resource = false)
    {
        $product = $this->product->with('subGroup.group')->find($id);

        if (! $product) {
            return null;
        }

        return $resource ? new ProductResource($product) : $product;
    }

    public function update($id, array $data)
    {
        try {
            return DB::transaction(function () use ($id, $data) {
                $product = $this->find($id);

                if (! $product) {
                    return false;
                }

                $hasQuantity = array_key_exists('quantity', $data);
                $quantity = $data['quantity'] ?? 0;
                unset($data['quantity']);

                $updated = $product->update($data);

                if ($updated && $hasQuantity) {
                    StockService::setOpeningStock($product, $quantity);
                }

                return $updated;
            });
        } catch (\Exception $ex) {
            return false;
        }
    }

    public function delete($id)
    {
        try {
            $product = $this->find($id);

            if (! $product) {
                return false;
            }

            $product->stockMovements()->delete();

            return $product->delete();
        } catch (\Exception $ex) {
            return false;
        }
    }
}
