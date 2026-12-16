<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class BusinessApplicationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id, 'name' => $this->name, 'email' => $this->email,
            'owner_email' => $this->owner_email, 'status' => $this->status,
            'phone' => $this->phone, 'address' => $this->address, 'pan_no' => $this->pan_no,
            'created_at' => $this->created_at,
            'reviewed_at' => $this->reviewed_at, 'rejection_reason' => $this->rejection_reason,
            'closed_at' => $this->closed_at, 'failed_at' => $this->failed_at,
            $this->mergeWhen($request->is('api/admin/*'), [
                'owner_available' => $this->owner_user_id === null || ($this->owner_active && ! $this->owner_deleted_at),
                'failure_code' => $this->failure_code,
                'reviewed_by' => $this->reviewed_by, 'reviewer_email' => $this->resource->reviewer_email ?? null,
                'closed_by' => $this->closed_by, 'closer_email' => $this->resource->closer_email ?? null,
                'archived' => $this->archived_tenant !== null,
            ]),
        ];
    }
}
