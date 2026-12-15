<?php

namespace App\Http\Resources\Tenant\Invoice\Return\Item;

use Illuminate\Http\Resources\Json\JsonResource;

class InvoiceReturnItemResource extends JsonResource
{
    public function toArray($request)
    {
        return [
            'id' => $this->id,
            'invoice_return_id' => $this->invoice_return_id,
            'product_id' => $this->product_id,
            'product_name' => $this->whenLoaded('product', fn () => $this->product?->product_name),
            'description' => $this->description,
            'quantity' => $this->quantity,
            'rate' => $this->rate,
            'amount' => $this->amount,
        ];
    }
}
