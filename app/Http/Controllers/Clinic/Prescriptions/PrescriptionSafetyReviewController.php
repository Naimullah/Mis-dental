<?php

namespace App\Http\Controllers\Clinic\Prescriptions;

use App\Http\Controllers\Controller;
use App\Http\Requests\Prescriptions\PrescriptionSafetyReviewRequest;
use App\Models\Branches\ClinicBranch;
use App\Services\Prescriptions\PrescriptionSafetyReviewService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class PrescriptionSafetyReviewController extends Controller
{
    public function __construct(private readonly PrescriptionSafetyReviewService $reviews) {}

    public function index(Request $request, string $clinic, ClinicBranch $branch, int $prescription): JsonResponse
    {
        // Search and pagination operate locally on this single prescription.
        abort_if($request->query->count() !== 0, 422);

        return response()->json($this->reviews->listing($request->user(), $branch, $prescription))
            ->header('Cache-Control', 'private, no-store');
    }

    public function write(PrescriptionSafetyReviewRequest $request, string $clinic, ClinicBranch $branch, int $prescription, ?int $review = null): JsonResponse
    {
        $id = $this->reviews->save($request->user(), $branch, $prescription, $request->action(), $review, $request->validated());

        return response()->json(['id' => $id], $review === null ? 201 : 200)->header('Cache-Control', 'private, no-store');
    }
}
