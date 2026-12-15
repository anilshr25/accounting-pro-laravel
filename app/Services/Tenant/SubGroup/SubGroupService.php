<?php

namespace App\Services\Tenant\SubGroup;

use App\Http\Resources\Tenant\SubGroup\SubGroupResource;
use App\Models\Tenant\SubGroup\SubGroup;

class SubGroupService
{
    protected $subGroup;

    public function __construct(SubGroup $subGroup)
    {
        $this->subGroup = $subGroup;
    }

    public function paginate($request, $limit = 25)
    {
        $subGroups = $this->subGroup
            ->with('group')
            ->withCount('products')
            ->when($request->filled('search'), function ($query) use ($request) {
                $query->where('name', 'like', "%{$request->search}%");
            })
            ->when($request->filled('group_id'), function ($query) use ($request) {
                $query->where('group_id', $request->group_id);
            })
            ->orderBy('name')
            ->paginate($request->limit ?? $limit);

        return SubGroupResource::collection($subGroups);
    }

    public function store(array $data)
    {
        try {
            return $this->subGroup->create($data);
        } catch (\Exception $ex) {
            return false;
        }
    }

    public function find($id, $resource = false)
    {
        $subGroup = $this->subGroup->with('group')->find($id);

        if (! $subGroup) {
            return null;
        }

        return $resource ? new SubGroupResource($subGroup) : $subGroup;
    }

    public function update($id, array $data)
    {
        try {
            $subGroup = $this->find($id);

            if (! $subGroup) {
                return false;
            }

            return $subGroup->update($data);
        } catch (\Exception $ex) {
            return false;
        }
    }

    public function delete($id)
    {
        try {
            $subGroup = $this->find($id);

            if (! $subGroup) {
                return false;
            }

            return $subGroup->delete();
        } catch (\Exception $ex) {
            return false;
        }
    }
}
