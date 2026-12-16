<?php

namespace App\Http\Controllers;

use App\Helpers\TenantAccessService;
use App\Http\Resources\BusinessAccessResource;
use App\Repositories\StaffMembershipRepository;
use Illuminate\Http\Request;

class BusinessAccessController extends Controller
{
    public function __invoke(Request $request, TenantAccessService $access, StaffMembershipRepository $memberships): BusinessAccessResource
    {
        $tenant = $access->selectedTenantId($request);
        abort_unless($tenant, 403, 'Select a business first.');
        $owner = auth('owner')->check();

        return new BusinessAccessResource($memberships->currentAccess(
            auth($owner ? 'owner' : 'user')->id(), $tenant, $owner
        ));
    }
}
