<?php

namespace App\Http\Resources\Tenant\Group;

use App\Http\Resources\Tenant\SubGroup\SubGroupResource;
use Illuminate\Http\Resources\Json\JsonResource;

class GroupResource extends JsonResource
{
    public function toArray($request)
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'sub_groups_count' => $this->whenCounted('subGroups'),
            'sub_groups' => SubGroupResource::collection($this->whenLoaded('subGroups')),
        ];
    }
}
