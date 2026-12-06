<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Services\StylistRequestService;
use App\Support\ApiResponse;
use Illuminate\Http\Request;

class StylistRequestAdminController extends Controller
{
    public function __construct(
        protected StylistRequestService $stylistRequestService
    ) {}

    /**
     * List all stylist requests with pagination and filters.
     */
    public function index(Request $request)
    {
        $filters = $request->only(['search', 'status']);
        $perPage = min(100, max(1, (int) ($request->per_page ?? 20)));

        $requests = $this->stylistRequestService->listFiltered($filters, $perPage);

        $data = $requests->getCollection()->map(
            fn ($req) => $this->stylistRequestService->mapToResponse($req)
        );

        return ApiResponse::ok(
            $data,
            200,
            [
                'current_page' => $requests->currentPage(),
                'per_page' => $requests->perPage(),
                'total' => $requests->total(),
                'last_page' => $requests->lastPage(),
                'from' => $requests->firstItem(),
                'to' => $requests->lastItem(),
            ]
        );
    }

    /**
     * Show a single stylist request.
     */
    public function show($id)
    {
        $stylistRequest = \App\Models\RequestStylist::with('user')->findOrFail($id);

        return ApiResponse::ok(
            $this->stylistRequestService->mapToResponse($stylistRequest)
        );
    }

    /**
     * Approve a stylist request — upgrades user role to ROLE_STYLIST
     * and creates a stylist_profiles entry from request data.
     */
    public function approve(Request $request, $id)
    {
        $result = $this->stylistRequestService->approve($id);

        if (!$result['approved']) {
            return ApiResponse::error($result['error'], $result['code']);
        }

        return ApiResponse::ok(
            $result['data'],
            200,
            [],
            'Stylist request approved successfully'
        );
    }

    /**
     * Reject a stylist request — reverts role if needed and deletes the request.
     */
    public function reject(Request $request, $id)
    {
        // Optional reason for rejection (sent only in email, not stored)
        $reason = $request->validate(['reason' => ['nullable', 'string', 'max:1000']])['reason'] ?? null;

        $this->stylistRequestService->reject($id, $reason);

        return ApiResponse::ok(null, 200, [], 'Stylist request rejected');
    }
}
