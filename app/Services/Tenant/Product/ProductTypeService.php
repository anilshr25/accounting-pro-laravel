<?php

namespace App\Services\Tenant\Product;

use App\Http\Resources\Tenant\Product\ProductTypeResource;
use App\Models\Tenant\Inventory\StockMovement;
use App\Models\Tenant\Product\Product;
use App\Models\Tenant\Product\ProductType;
use App\Models\Tenant\Product\ProductTypeStock;
use App\Services\Tenant\Inventory\StockService;
use Illuminate\Support\Facades\DB;

class ProductTypeService
{
    protected $type;

    public function __construct(ProductType $type)
    {
        $this->type = $type;
    }

    public function paginate($request, $limit = 25)
    {
        $types = $this->type
            ->when($request->filled('search'), function ($query) use ($request) {
                $query->where('name', 'like', "%{$request->search}%");
            })
            ->orderBy('name')
            ->paginate($request->limit ?? $limit);

        return ProductTypeResource::collection($types);
    }

    public function all()
    {
        return ProductTypeResource::collection($this->type->orderBy('name')->get());
    }

    public function store(array $data)
    {
        try {
            return DB::transaction(function () use ($data) {
                $isDefault = (bool) ($data['is_default'] ?? false);

                if ($isDefault) {
                    $this->type->query()->update(['is_default' => false]);
                }

                $type = $this->type->create($data);

                if (! $this->type->query()->where('is_default', true)->exists()) {
                    $type->update(['is_default' => true]);
                }

                $this->assignUnassignedToDefault();

                return $type;
            });
        } catch (\Exception $ex) {
            return false;
        }
    }

    public function find($id, $resource = false)
    {
        $type = $this->type->find($id);

        if (! $type) {
            return null;
        }

        return $resource ? new ProductTypeResource($type) : $type;
    }

    public function update($id, array $data)
    {
        try {
            return DB::transaction(function () use ($id, $data) {
                $type = $this->find($id);

                if (! $type) {
                    return false;
                }

                if (array_key_exists('is_default', $data) && (bool) $data['is_default']) {
                    $this->type->query()->whereKeyNot($id)->update(['is_default' => false]);
                    $data['is_default'] = true;
                }

                $updated = $type->update($data);

                if (! $this->type->query()->where('is_default', true)->exists()) {
                    $type->update(['is_default' => true]);
                }

                if (array_key_exists('name', $data)) {
                    Product::query()
                        ->where('product_type_id', $id)
                        ->update(['type' => $type->name]);
                }

                $this->assignUnassignedToDefault();

                return $updated;
            });
        } catch (\Exception $ex) {
            return false;
        }
    }

    public function delete($id)
    {
        try {
            $type = $this->find($id);

            if (! $type) {
                return false;
            }

            $hasStock = ProductTypeStock::query()
                ->where('product_type_id', $id)
                ->where('quantity', '!=', 0)
                ->exists();

            if ($hasStock) {
                return false;
            }

            Product::query()
                ->where('product_type_id', $id)
                ->update(['product_type_id' => null, 'type' => null]);

            $deleted = $type->delete();

            if ($type->is_default) {
                $next = $this->type->query()->first();
                $next?->update(['is_default' => true]);
            }

            $this->assignUnassignedToDefault();

            return $deleted;
        } catch (\Exception $ex) {
            return false;
        }
    }

    protected function assignUnassignedToDefault(): void
    {
        $default = $this->type->query()->where('is_default', true)->first();

        if (! $default) {
            return;
        }

        $productIds = Product::query()
            ->whereNull('product_type_id')
            ->pluck('id');

        if ($productIds->isNotEmpty()) {
            Product::query()
                ->whereKey($productIds)
                ->update(['product_type_id' => $default->id, 'type' => $default->name]);
        }

        $movementProductIds = StockMovement::query()
            ->whereNull('product_type_id')
            ->pluck('product_id');

        if ($movementProductIds->isNotEmpty()) {
            StockMovement::query()->whereNull('product_type_id')->update(['product_type_id' => $default->id]);
        }

        $affected = $productIds->merge($movementProductIds)->filter()->unique()->values()->all();

        if (! empty($affected)) {
            StockService::recalculate($affected, [$default->id]);
        }
    }
}
