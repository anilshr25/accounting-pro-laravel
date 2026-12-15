<?php

namespace App\Http\Controllers\Tenant\Group;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\Group\GroupRequest;
use App\Services\Tenant\Group\GroupService;
use Illuminate\Http\Request;

class GroupController extends Controller
{
    protected $group;

    public function __construct(GroupService $group)
    {
        $this->group = $group;
    }

    public function index(Request $request)
    {
        return $this->group->paginate($request, 25);
    }

    public function store(GroupRequest $request)
    {
        $group = $this->group->store($request->validated());

        if ($group) {
            return response(['status' => 'OK'], 200);
        }

        return response(['status' => 'ERROR'], 500);
    }

    public function show($id)
    {
        $group = $this->group->find($id, true);

        return response(['data' => $group], 200);
    }

    public function update(GroupRequest $request, $id)
    {
        $group = $this->group->update($id, $request->validated());

        if ($group) {
            return response(['status' => 'OK'], 200);
        }

        return response(['status' => 'ERROR'], 500);
    }

    public function destroy($id)
    {
        if ($this->group->delete($id)) {
            return response(['status' => 'OK'], 200);
        }

        return response(['status' => 'ERROR'], 500);
    }
}
