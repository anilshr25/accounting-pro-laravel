<?php

namespace App\Services\Tenant\Group;

use App\Http\Resources\Tenant\Group\GroupResource;
use App\Models\Tenant\Group\Group;

class GroupService
{
    protected $group;

    public function __construct(Group $group)
    {
        $this->group = $group;
    }

    public function paginate($request, $limit = 25)
    {
        $groups = $this->group
            ->with(['subGroups'])->withCount('subGroups')
            ->when($request->filled('search'), function ($query) use ($request) {
                $query->where('name', 'like', "%{$request->search}%");
            })
            ->orderBy('name')
            ->paginate($request->limit ?? $limit);

        return GroupResource::collection($groups);
    }

    public function store(array $data)
    {
        try {
            return $this->group->create($data);
        } catch (\Exception $ex) {
            return false;
        }
    }

    public function find($id, $resource = false)
    {
        $group = $this->group->with('subGroups')->find($id);

        if (! $group) {
            return null;
        }

        return $resource ? new GroupResource($group) : $group;
    }

    public function update($id, array $data)
    {
        try {
            $group = $this->find($id);

            if (! $group) {
                return false;
            }

            return $group->update($data);
        } catch (\Exception $ex) {
            return false;
        }
    }

    public function delete($id)
    {
        try {
            $group = $this->find($id);

            if (! $group) {
                return false;
            }

            return $group->delete();
        } catch (\Exception $ex) {
            return false;
        }
    }
}
