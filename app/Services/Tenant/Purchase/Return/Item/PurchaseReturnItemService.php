<?php

namespace App\Services\Tenant\Purchase\Return\Item;

use App\Http\Resources\Tenant\Purchase\Return\Item\PurchaseReturnItemResource;
use App\Models\Tenant\Purchase\Return\Item\PurchaseReturnItem;
use App\Services\Traits\SyncsDocumentStock;
use Illuminate\Support\Facades\DB;

class PurchaseReturnItemService
{
    use SyncsDocumentStock;

    protected $purchase_return_item;

    public function __construct(PurchaseReturnItem $purchase_return_item)
    {
        $this->purchase_return_item = $purchase_return_item;
    }

    public function paginate($request, $limit = 25)
    {
        $purchase_return_item = $this->purchase_return_item
            ->with('product')
            ->when($request->filled('purchase_return_id'), function ($query) use ($request) {
                $query->where('purchase_return_id', $request->purchase_return_id);
            })
            ->paginate($request->limit ?? $limit);

        return PurchaseReturnItemResource::collection($purchase_return_item);
    }

    public function store($data)
    {
        try {
            return DB::transaction(function () use ($data) {
                $data = $this->fillProductDescription($data);
                $item = $this->purchase_return_item->create($data);
                $this->syncStockForItem($item, 'purchase_return');

                return $item;
            });
        } catch (\Exception $ex) {
            return false;
        }
    }

    public function find($id, $resource = false)
    {
        $purchase_return_item = $this->purchase_return_item->with('product')->find($id);
        if (! $purchase_return_item) {
            return null;
        }

        return $resource ? new PurchaseReturnItemResource($purchase_return_item) : $purchase_return_item;
    }

    public function update($id, $data)
    {
        try {
            return DB::transaction(function () use ($id, $data) {
                $purchase_return_item = $this->find($id);
                if (! $purchase_return_item) {
                    return false;
                }
                $data = $this->fillProductDescription($data, $purchase_return_item);
                $updated = $purchase_return_item->update($data);
                if ($updated) {
                    $this->syncStockForItem($purchase_return_item, 'purchase_return');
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
            return DB::transaction(function () use ($id) {
                $purchase_return_item = $this->find($id);
                if (! $purchase_return_item) {
                    return false;
                }
                $deleted = $purchase_return_item->delete();
                if ($deleted) {
                    $this->syncStockForItem($purchase_return_item, 'purchase_return');
                }

                return $deleted;
            });
        } catch (\Exception $ex) {
            return false;
        }
    }
}
