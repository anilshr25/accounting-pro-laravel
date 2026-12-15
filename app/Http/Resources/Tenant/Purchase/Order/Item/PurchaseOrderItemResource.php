<?php

namespace App\Http\Resources\Tenant\Purchase\Order\Item;

use Illuminate\Http\Resources\Json\JsonResource;

class PurchaseOrderItemResource extends JsonResource
{
    public function toArray($request)
    {
        return [
            'id' => $this->id,
            'purchase_order_id' => $this->purchase_order_id,
            'product_id' => $this->product_id,
            'product_name' => $this->whenLoaded('product', fn () => $this->product?->product_name),
            'code' => $this->whenLoaded('product', fn () => $this->product?->code),
            'description' => $this->description,
            'quantity' => $this->quantity,
            'rate' => $this->rate,
            'sell_price' => $this->sell_price,
            'unit' => $this->whenLoaded('product', fn () => $this->product?->productUnit?->name),
            'amount' => $this->amount,
        ];
    }
}
