<?php

namespace App\Http\Controllers\Clinic\Prescriptions;

use App\Http\Controllers\Controller;
use App\Http\Requests\Prescriptions\PrescriptionItemRequest;
use App\Models\Branches\ClinicBranch;
use App\Services\Prescriptions\PrescriptionItemService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class PrescriptionItemController extends Controller
{
    public function __construct(private readonly PrescriptionItemService $items) {}

    public function index(Request $request, string $clinic, ClinicBranch $branch, int $prescription): JsonResponse
    {
        // Search and pagination operate locally on this single prescription.
        abort_if($request->query->count() !== 0, 422);

        return response()->json($this->items->listing($request->user(), $branch, $prescription))
            ->header('Cache-Control', 'private, no-store');
    }

    public function write(PrescriptionItemRequest $request, string $clinic, ClinicBranch $branch, int $prescription, ?int $item = null): JsonResponse
    {
        $id = $this->items->save($request->user(), $branch, $prescription, $item, $request->validated());

        return response()->json(['id' => $id], $item === null ? 201 : 200)->header('Cache-Control', 'private, no-store');
    }
}
