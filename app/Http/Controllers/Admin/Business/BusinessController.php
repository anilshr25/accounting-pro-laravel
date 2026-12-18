<?php

namespace App\Http\Controllers\Admin\Business;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Business\BusinessRequest;
use App\Services\Admin\Business\BusinessService;
use App\Services\BusinessApplicationService;
use Illuminate\Http\Request;

class BusinessController extends Controller
{
    protected $business;

    public function __construct(BusinessService $business)
    {
        $this->business = $business;
    }

    public function index(Request $request)
    {
        return $this->business->paginate($request, 25);
    }

    public function indexOwned(Request $request)
    {
        return $this->business->paginateOwned($request, 25);
    }

    public function accessibleBusinesses(Request $request)
    {
        return $this->business->accessibleBusinesses($request);
    }

    public function store(BusinessRequest $request, BusinessApplicationService $applications)
    {
        $data = $request->validated();
        if ($error = $this->business->validateForCreate($data)) {
            return response(['status' => 'ERROR', 'message' => $error], 422);
        }
        $applications->createFromPortal(auth('admin')->id(), $data);

        return response(['status' => 'OK', 'message' => 'Business is being created.'], 202);
    }

    public function ownedBusiness(Request $request, $id)
    {
        return response(['data' => $this->business->ownedBusiness($request->user()->id, $id)]);
    }

    public function show($id)
    {
        $business = $this->business->find($id, true);

        return response(['data' => $business], 200);
    }

    public function update(BusinessRequest $request, $id)
    {
        $business = $this->business->update($id, $request->validated());
        if ($business) {
            return response(['status' => 'OK'], 200);
        }

        return response(['status' => 'ERROR'], 500);
    }

    public function destroy($id)
    {
        if ($this->business->delete($id)) {
            return response(['status' => 'OK'], 200);
        }

        return response(['status' => 'ERROR'], 500);
    }
}
