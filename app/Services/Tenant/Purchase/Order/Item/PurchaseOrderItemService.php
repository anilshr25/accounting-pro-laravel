<?php

namespace App\Services\Tenant\Purchase\Order\Item;

use App\Http\Resources\Tenant\Purchase\Order\Item\PurchaseOrderItemResource;
use App\Models\Tenant\Product\Product;
use App\Models\Tenant\Purchase\Order\Item\PurchaseOrderItem;
use App\Services\Traits\SyncsDocumentStock;
use Illuminate\Support\Facades\DB;

class PurchaseOrderItemService
{
    use SyncsDocumentStock;

    protected $purchase_order_item;

    public function __construct(PurchaseOrderItem $purchase_order_item)
    {
        $this->purchase_order_item = $purchase_order_item;
    }

    public function paginate($request, $limit = 25)
    {
        $purchase_order_item = $this->purchase_order_item
            ->with('product')
            ->when($request->filled('purchase_order_id'), function ($query) use ($request) {
                $query->where('purchase_order_id', $request->purchase_order_id);
            })
            ->paginate($request->limit ?? $limit);

        return PurchaseOrderItemResource::collection($purchase_order_item);
    }

    public function store($data)
    {
        try {
            return DB::transaction(function () use ($data) {
                $data = $this->fillProductDescription($data);
                $item = $this->purchase_order_item->create($data);
                $this->syncProductCostPrice($item);
                $this->syncProductSellPrice($item);
                $this->syncStockForItem($item, 'purchase_order');

                return $item;
            });
        } catch (\Exception $ex) {
            return false;
        }
    }

    public function find($id, $resource = false)
    {
        $purchase_order_item = $this->purchase_order_item->with('product')->find($id);
        if (! $purchase_order_item) {
            return null;
        }

        return $resource ? new PurchaseOrderItemResource($purchase_order_item) : $purchase_order_item;
    }

    public function update($id, $data)
    {
        try {
            return DB::transaction(function () use ($id, $data) {
                $purchase_order_item = $this->find($id);
                if (! $purchase_order_item) {
                    return false;
                }
                $data = $this->fillProductDescription($data, $purchase_order_item);
                $updated = $purchase_order_item->update($data);
                if ($updated) {
                    $this->syncProductCostPrice($purchase_order_item);
                    $this->syncProductSellPrice($purchase_order_item);
                    $this->syncStockForItem($purchase_order_item, 'purchase_order');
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
                $purchase_order_item = $this->find($id);
                if (! $purchase_order_item) {
                    return false;
                }
                $deleted = $purchase_order_item->delete();
                if ($deleted) {
                    $this->syncStockForItem($purchase_order_item, 'purchase_order');
                }

                return $deleted;
            });
        } catch (\Exception $ex) {
            return false;
        }
    }

    protected function syncProductCostPrice($item): void
    {
        if (! $item->product_id || $item->rate === null) {
            return;
        }

        $product = Product::find($item->product_id);

        if (! $product) {
            return;
        }

        $product->setCostPriceFromRate((float) $item->rate);
    }

    protected function syncProductSellPrice($item): void
    {
        if (! $item->product_id || $item->sell_price === null) {
            return;
        }

        $product = Product::find($item->product_id);

        if (! $product) {
            return;
        }

        $product->setSellPrice((float) $item->sell_price);
    }
}
