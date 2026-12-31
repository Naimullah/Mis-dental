<?php

namespace App\Http\Controllers\Clinic\Patients;

use App\Http\Controllers\Controller;
use App\Http\Requests\Patients\PatientBranchRequestEventRequest;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Patients\PatientBranchRequestEvent;
use App\Services\Patients\PatientBranchRequestService;
use Illuminate\Http\JsonResponse;

final class PatientBranchRequestEventController extends Controller
{
    public function __invoke(PatientBranchRequestEventRequest $request, Clinic $clinic, ClinicBranch $branch,
        int $branchRequest, PatientBranchRequestService $parent): JsonResponse
    {
        // Recheck the parent on every page, even when the caller knows a request ID.
        abort_unless($parent->visible($branch)->whereKey($branchRequest)->exists(), 404);
        $query = PatientBranchRequestEvent::where('clinic_id', $clinic->id)->where('request_id', $branchRequest);
        $partial = ! (clone $query)->where('event_type', 'created')->exists();
        $filters = $request->validated();
        if (isset($filters['event'])) {
            $query->where('event_type', $filters['event']);
        }
        if (isset($filters['status'])) {
            $query->where('to_status', $filters['status']);
        }
        if (isset($filters['from'])) {
            $query->where('occurred_at', '>=', $filters['from'].' 00:00:00');
        }
        if (isset($filters['until'])) {
            $query->where('occurred_at', '<=', $filters['until'].' 23:59:59');
        }
        $page = $query->orderByDesc('occurred_at')->orderByDesc('id')
            ->paginate(4, ['id', 'event_type', 'actor_user_id', 'from_status', 'to_status', 'occurred_at']);

        return response()->json([
            'data' => $page->items(),
            'partial' => $partial,
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
        ]);
    }
}
