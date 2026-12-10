<?php

namespace App\Http\Resources\Tenant\Product;

use App\Models\Tenant\Product\Product;
use Illuminate\Http\Resources\Json\JsonResource;

class ProductResource extends JsonResource
{
    public function toArray($request)
    {
        return [
            'id' => $this->id,
            'code' => str_pad($this->code, 2, '0', STR_PAD_LEFT),
            'product_name' => $this->product_name,
            'unit' => $this->unit,
            'product_unit_id' => $this->product_unit_id,
            'sell_price' => (float) $this->sell_price,
            'cost_price' => (float) $this->cost_price,
            'is_vat_included' => (bool) $this->is_vat_included,
            'vat_percentage' => (float) ($this->vat_percentage ?? Product::DEFAULT_VAT_PERCENTAGE),
            'quantity' => (float) $this->quantity,
            'type' => $this->type,
            'product_type_id' => $this->product_type_id,
            'category' => $this->category,
            'product_category_id' => $this->product_category_id,
            'type_stocks' => ProductTypeStockResource::collection($this->whenLoaded('typeStocks')),
            'sub_group_id' => $this->sub_group_id,
            'sub_group' => $this->whenLoaded('subGroup', fn () => $this->subGroup?->name),
            'group_id' => $this->whenLoaded('subGroup', fn () => $this->subGroup?->group_id),
            'group' => $this->whenLoaded('subGroup', fn () => $this->subGroup?->group?->name),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
