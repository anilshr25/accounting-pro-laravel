<?php

namespace App\Http\Resources\Tenant\Product;

use Illuminate\Http\Resources\Json\JsonResource;

class ProductTypeStockResource extends JsonResource
{
    public function toArray($request)
    {
        return [
            'id' => $this->id,
            'product_type_id' => $this->product_type_id,
            'type_name' => $this->whenLoaded('productType', fn () => $this->productType?->name),
            'quantity' => (float) $this->quantity,
        ];
    }
}
