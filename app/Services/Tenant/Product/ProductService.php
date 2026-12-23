<?php

namespace App\Services\Tenant\Product;

use App\Http\Resources\Tenant\Product\ProductResource;
use App\Models\Tenant\Product\Product;
use App\Models\Tenant\Product\ProductCategory;
use App\Models\Tenant\Product\ProductType;
use App\Models\Tenant\Product\ProductUnit;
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
            ->with(['subGroup.group', 'typeStocks.productType'])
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
            ->when($request->filled('product_type_id'), function ($query) use ($request) {
                $query->where('product_type_id', $request->product_type_id);
            })
            ->when($request->filled('product_unit_id'), function ($query) use ($request) {
                $query->where('product_unit_id', $request->product_unit_id);
            })
            ->when($request->filled('product_category_id'), function ($query) use ($request) {
                $query->where('product_category_id', $request->product_category_id);
            })
            ->when($request->filled('stock_status'), function ($query) use ($request) {
                $status = $request->stock_status;
                if (in_array($status, ['in_stock', 'in'], true)) {
                    $query->where('quantity', '>', 0);
                } elseif (in_array($status, ['out_of_stock', 'out'], true)) {
                    $query->where(function ($q) {
                        $q->where('quantity', '<=', 0)->orWhereNull('quantity');
                    });
                }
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

                if (empty($data['product_type_id'])) {
                    $data['product_type_id'] = ProductType::query()->where('is_default', true)->value('id');
                }
                if (! array_key_exists('vat_percentage', $data) || $data['vat_percentage'] === null || $data['vat_percentage'] === '') {
                    $data['vat_percentage'] = Product::DEFAULT_VAT_PERCENTAGE;
                }
                if (! array_key_exists('cost_price', $data) || $data['cost_price'] === null || $data['cost_price'] === '') {
                    $data['cost_price'] = 0;
                }
                if (array_key_exists('sell_price', $data) && $data['sell_price'] === '') {
                    $data['sell_price'] = null;
                }

                $data = $this->hydrateLookupNames($data);
                $product = $this->product->create($data);

                if ($product->product_type_id) {
                    StockService::setOpeningStock($product, (float) $quantity, $product->product_type_id);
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
        $product = $this->product->with(['subGroup.group', 'typeStocks.productType'])->find($id);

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

                if (array_key_exists('vat_percentage', $data) && ($data['vat_percentage'] === null || $data['vat_percentage'] === '')) {
                    $data['vat_percentage'] = Product::DEFAULT_VAT_PERCENTAGE;
                }
                if (array_key_exists('cost_price', $data) && $data['cost_price'] === '') {
                    $data['cost_price'] = 0;
                }
                if (array_key_exists('sell_price', $data) && $data['sell_price'] === '') {
                    $data['sell_price'] = null;
                }

                $data = $this->hydrateLookupNames($data);
                $updated = $product->update($data);

                if ($updated) {
                    $product->refresh();

                    if ($hasQuantity) {
                        StockService::setOpeningStock($product, $quantity, $product->product_type_id);
                    } elseif ($product->product_type_id) {
                        StockService::recalculate([$product->id], [$product->product_type_id]);
                    }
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
            $product->typeStocks()->delete();

            return $product->delete();
        } catch (\Exception $ex) {
            return false;
        }
    }

    protected function hydrateLookupNames(array $data): array
    {
        if (! empty($data['product_type_id'])) {
            $data['type'] = ProductType::query()->whereKey($data['product_type_id'])->value('name') ?? ($data['type'] ?? null);
        }
        if (! empty($data['product_unit_id'])) {
            $data['unit'] = ProductUnit::query()->whereKey($data['product_unit_id'])->value('name') ?? ($data['unit'] ?? null);
        }
        if (! empty($data['product_category_id'])) {
            $data['category'] = ProductCategory::query()->whereKey($data['product_category_id'])->value('name') ?? ($data['category'] ?? null);
        }

        return $data;
    }
}
