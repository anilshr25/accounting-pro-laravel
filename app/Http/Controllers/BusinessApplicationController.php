<?php

namespace App\Http\Controllers;

use App\Http\Requests\BusinessApplicationRequest;
use App\Http\Requests\ReviewBusinessRequest;
use App\Http\Resources\BusinessApplicationResource;
use App\Repositories\BusinessApplicationRepository;
use App\Services\BusinessApplicationService;

class BusinessApplicationController extends Controller
{
    public function mine(BusinessApplicationRepository $requests)
    {
        $owner = auth('owner')->id();
        $page = BusinessApplicationResource::collection($requests->page($owner, false, request()->boolean('unread')));
        if (request()->boolean('notifications')) {
            $page->additional(['notifications' => $requests->notifications($owner)]);
        }

        return $page;
    }

    public function index(BusinessApplicationRepository $requests)
    {
        return BusinessApplicationResource::collection($requests->page(null, request()->boolean('history')));
    }

    public function store(BusinessApplicationRequest $request, BusinessApplicationService $service)
    {
        $service->submit(auth('owner')->id(), $request->validated());

        return response()->json(['status' => 'OK', 'message' => 'Submitted for portal approval.'], 201);
    }

    public function acknowledge(int $id, string $status, BusinessApplicationRepository $requests)
    {
        $requests->acknowledge(auth('owner')->id(), $id, $status);

        return response()->noContent();
    }

    public function review(ReviewBusinessRequest $request, int $id, string $decision, BusinessApplicationService $service)
    {
        if ($decision === 'close') {
            $service->closeFailure($id, auth('admin')->id());

            return response()->json(['status' => 'OK']);
        }

        $service->decide($id, auth('admin')->id(), $decision === 'approve', $request->validated('reason'));

        return response()->json(['status' => 'OK'], $decision === 'approve' ? 202 : 200);
    }
}
