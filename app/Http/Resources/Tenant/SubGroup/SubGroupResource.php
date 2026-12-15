<?php

namespace App\Http\Resources\Tenant\SubGroup;

use Illuminate\Http\Resources\Json\JsonResource;

class SubGroupResource extends JsonResource
{
    public function toArray($request)
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'group_id' => $this->group_id,
            'group' => $this->whenLoaded('group', fn () => $this->group?->name),
            'products_count' => $this->whenCounted('products'),
        ];
    }
}
