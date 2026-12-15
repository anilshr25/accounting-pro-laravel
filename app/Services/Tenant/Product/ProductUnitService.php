<?php

namespace App\Services\Tenant\Product;

use App\Http\Resources\Tenant\Product\ProductUnitResource;
use App\Models\Tenant\Product\Product;
use App\Models\Tenant\Product\ProductUnit;

class ProductUnitService
{
    protected $unit;

    public function __construct(ProductUnit $unit)
    {
        $this->unit = $unit;
    }

    public function paginate($request, $limit = 25)
    {
        $units = $this->unit
            ->when($request->filled('search'), function ($query) use ($request) {
                $query->where('name', 'like', "%{$request->search}%");
            })
            ->orderBy('name')
            ->paginate($request->limit ?? $limit);

        return ProductUnitResource::collection($units);
    }

    public function all()
    {
        return ProductUnitResource::collection($this->unit->orderBy('name')->get());
    }

    public function store(array $data)
    {
        try {
            return $this->unit->create($data);
        } catch (\Exception $ex) {
            return false;
        }
    }

    public function find($id, $resource = false)
    {
        $unit = $this->unit->find($id);

        if (! $unit) {
            return null;
        }

        return $resource ? new ProductUnitResource($unit) : $unit;
    }

    public function update($id, array $data)
    {
        try {
            $unit = $this->find($id);
            if (! $unit) {
                return false;
            }

            $updated = $unit->update($data);

            if (array_key_exists('name', $data)) {
                Product::query()
                    ->where('product_unit_id', $id)
                    ->update(['unit' => $unit->name]);
            }

            return $updated;
        } catch (\Exception $ex) {
            return false;
        }
    }

    public function delete($id)
    {
        try {
            $unit = $this->find($id);
            if (! $unit) {
                return false;
            }

            Product::query()
                ->where('product_unit_id', $id)
                ->update(['product_unit_id' => null, 'unit' => null]);

            return $unit->delete();
        } catch (\Exception $ex) {
            return false;
        }
    }
}
