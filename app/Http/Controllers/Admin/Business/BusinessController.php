<?php

namespace App\Http\Controllers\Admin\Business;

use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Business\BusinessRequest;
use App\Jobs\Admin\CreateBusinessJob;
use App\Services\Admin\Business\BusinessService;
use Illuminate\Support\Facades\Log;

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

    public function store(BusinessRequest $request)
    {
        try {
            $data = $request->validated();
            $error = $this->business->validateForCreate($data);

            if ($error) {
                return response([
                    'status' => 'ERROR',
                    'message' => $error,
                ], 422);
            }

            $actingOwner = auth('owner')->user();
            $actingAdmin = auth('admin')->user();

            if ($actingOwner && ! $actingAdmin) {
                $business = $this->business->storePending($data, (int) $actingOwner->id);
                if (! $business) {
                    return response([
                        'status' => 'ERROR',
                        'message' => 'Unable to submit business.',
                    ], 500);
                }
                return response([
                    'status' => 'OK',
                    'message' => 'Business submitted for admin approval.',
                    'data' => $business,
                ], 202);
            }

            $data['acting_admin'] = true;
            CreateBusinessJob::dispatch($data);

            return response([
                'status' => 'OK',
                'message' => 'Business is being created.',
            ], 202);
        } catch (\Throwable $ex) {
            Log::error('Business creation queueing failed', [
                'message' => $ex->getMessage(),
                'trace' => $ex->getTraceAsString(),
            ]);

            return response([
                'status' => 'ERROR',
                'message' => 'Something went wrong while creating the business.',
            ], 500);
        }
    }

    public function approve($id)
    {
        try {
            $business = $this->business->approve($id);
            if (! $business) {
                return response([
                    'status' => 'ERROR',
                    'message' => 'Pending business not found.',
                ], 404);
            }

            return response([
                'status' => 'OK',
                'message' => 'Business approved successfully.',
                'data' => $business,
            ], 200);
        } catch (\Throwable $ex) {
            Log::error('Business approval failed', [
                'id' => $id,
                'message' => $ex->getMessage(),
                'trace' => $ex->getTraceAsString(),
            ]);

            return response([
                'status' => 'ERROR',
                'message' => 'Something went wrong while approving the business.',
            ], 500);
        }
    }

    public function reject($id)
    {
        if ($this->business->reject($id)) {
            return response([
                'status' => 'OK',
                'message' => 'Business rejected.',
            ], 200);
        }

        return response([
            'status' => 'ERROR',
            'message' => 'Pending business not found.',
        ], 404);
    }

    public function show($id)
    {
        $business = $this->business->find($id, true);

        if (! $business) {
            return response(['status' => 'ERROR', 'message' => 'Business not found.'], 404);
        }

        $actingOwner = auth('owner')->user();
        $actingAdmin = auth('admin')->user();
        if ($actingOwner && ! $actingAdmin) {
            $owns = $this->business->ownedBy($id, (int) $actingOwner->id);
            if (! $owns) {
                return response(['status' => 'FORBIDDEN', 'message' => 'You do not have access to this business.'], 403);
            }
        }

        return response(['data' => $business], 200);
    }

    public function update(BusinessRequest $request, $id)
    {
        $business = $this->business->update($id, $request->validated());
        if ($business)
            return response(['status' => 'OK'], 200);
        return response(['status' => 'ERROR'], 500);
    }

    public function destroy($id)
    {
        if ($this->business->delete($id))
            return response(['status' => 'OK'], 200);
        return response(['status' => 'ERROR'], 500);
    }
}
