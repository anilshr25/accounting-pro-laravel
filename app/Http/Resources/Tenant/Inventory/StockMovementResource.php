<?php

namespace App\Http\Resources\Tenant\Inventory;

use Illuminate\Http\Resources\Json\JsonResource;

class StockMovementResource extends JsonResource
{
    public function toArray($request)
    {
        return [
            'id' => $this->id,
            'product_id' => $this->product_id,
            'product_name' => $this->whenLoaded('product', fn () => $this->product?->product_name),
            'product_code' => $this->whenLoaded('product', fn () => $this->product?->code),
            'unit' => $this->whenLoaded('product', fn () => $this->product?->productUnit?->name),
            'product_type_id' => $this->product_type_id,
            'product_type' => $this->whenLoaded('productType', fn () => $this->productType?->name),
            'action' => $this->reference_type === 'transfer' ? 'transfer' : $this->direction,
            'direction' => $this->direction,
            'quantity' => (float) $this->quantity,
            'reference_type' => $this->reference_type,
            'stock_invoice_number' => $this->stock_invoice_number,
            'date' => $this->date?->format('Y-m-d'),
            'remarks' => $this->remarks,
            'created_at' => $this->created_at,
        ];
    }
}
