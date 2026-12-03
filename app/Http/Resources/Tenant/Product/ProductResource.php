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
            'rate' => (float) $this->rate,
            'rate_with_vat' => $this->rateWithVat(),
            'is_vat_included' => (bool) $this->is_vat_included,
            'vat_percentage' => Product::VAT_PERCENTAGE,
            'quantity' => (float) $this->quantity,
            'base_amount' => $this->baseAmount(),
            'vat_amount' => $this->vatAmount(),
            'amount' => $this->amountWithVat(),
            'type' => $this->type,
            'category' => $this->category,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
