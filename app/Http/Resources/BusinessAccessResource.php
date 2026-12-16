<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class BusinessAccessResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'owner' => $this->resource['owner'],
            'tenant_id' => $this->resource['tenant_id'],
            'permissions' => $this->resource['permissions'],
        ];
    }
}
