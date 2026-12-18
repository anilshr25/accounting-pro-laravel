<?php

namespace App\Http\Resources\Admin\Business;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class BusinessResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,

            'name' => $this->name,
            'email' => $this->email,
            'phone' => $this->phone,
            'pan_no' => $this->pan_no,
            'address' => $this->address,
            'status' => $this->status,
            'tenant' => [
                'id' => $this->tenant?->id,
                'database' => $this->when($request->is('api/admin/*'), fn () => $this->tenant?->tenancy_db_name),
            ],
            'owners' => $this->whenLoaded('owners', function () {
                return $this->owners->map(function ($owner) {
                    return [
                        'id' => $owner->id,
                        'name' => trim(($owner->first_name ?? '') . ' ' . ($owner->last_name ?? '')),
                        'email' => $owner->email,
                        'is_primary' => (bool) ($owner->pivot->is_primary ?? false),
                    ];
                })->values();
            }),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
