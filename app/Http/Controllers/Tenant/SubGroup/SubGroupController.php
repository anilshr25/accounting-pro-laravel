<?php

namespace App\Http\Controllers\Tenant\SubGroup;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\SubGroup\SubGroupRequest;
use App\Services\Tenant\SubGroup\SubGroupService;
use Illuminate\Http\Request;

class SubGroupController extends Controller
{
    protected $subGroup;

    public function __construct(SubGroupService $subGroup)
    {
        $this->subGroup = $subGroup;
    }

    public function index(Request $request)
    {
        return $this->subGroup->paginate($request, 25);
    }

    public function store(SubGroupRequest $request)
    {
        $subGroup = $this->subGroup->store($request->validated());

        if ($subGroup) {
            return response(['status' => 'OK'], 200);
        }

        return response(['status' => 'ERROR'], 500);
    }

    public function show($id)
    {
        $subGroup = $this->subGroup->find($id, true);

        return response(['data' => $subGroup], 200);
    }

    public function update(SubGroupRequest $request, $id)
    {
        $subGroup = $this->subGroup->update($id, $request->validated());

        if ($subGroup) {
            return response(['status' => 'OK'], 200);
        }

        return response(['status' => 'ERROR'], 500);
    }

    public function destroy($id)
    {
        if ($this->subGroup->delete($id)) {
            return response(['status' => 'OK'], 200);
        }

        return response(['status' => 'ERROR'], 500);
    }
}
