<?php

namespace App\Http\Resources\Tenant\Invoice;

use App\Helpers\IdHelper;
use App\Http\Resources\Tenant\Invoice\Item\InvoiceItemResource;
use Illuminate\Http\Resources\Json\JsonResource;

class InvoiceResource extends JsonResource
{
    public function toArray($request)
    {
        return [
            'revision' => (int) ($this->revision ?? 1),
            // 'id' => IdHelper::encode($this->id),
            // 'customer_id' => IdHelper::encode($this->customer_id),
            'id' => $this->id,
            'customer_id' => $this->customer_id,
            'invoice_miti' => $this->invoice_miti,
            'invoice_date' => $this->invoice_date?->format('Y-m-d'),
            'formatted_invoice_date' => $this->invoice_date?->format('d M Y'),
            'tax' => $this->tax,
            'sub_total' => $this->sub_total,
            'total' => $this->total,
            'payment_type' => $this->payment_type,
            'status' => $this->status,
            'remarks' => $this->remarks,
            'shift' => $this->shift,
            'type' => $this->type,
            'items' => InvoiceItemResource::collection($this->whenLoaded('items')),
        ];
    }
}
