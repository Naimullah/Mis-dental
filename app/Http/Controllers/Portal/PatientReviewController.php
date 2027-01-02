<?php

namespace App\Http\Controllers\Portal;

use App\Enums\PatientReviewStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Patients\PatientReviewRequest;
use App\Services\Patients\PatientReviewService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class PatientReviewController extends Controller
{
    public function __construct(private PatientReviewService $reviews) {}

    /** @return array{int,int,int|null} */
    private function scope(Request $request): array
    {
        return [(int) $request->route('clinic'), (int) $request->route('branch'),
            $request->route('patient') === null ? null : (int) $request->route('patient')];
    }

    public function index(Request $request): Response|JsonResponse
    {
        $filters = $request->validate([
            'q' => 'nullable|integer|min:1', 'status' => ['nullable', Rule::enum(PatientReviewStatus::class)],
            'order' => 'sometimes|in:asc,desc', 'rating' => 'nullable|integer|between:1,5',
            'date' => 'nullable|date_format:Y-m-d', 'locale' => 'nullable|string|max:20|exists:locales,code',
            'page' => 'sometimes|integer|between:1,100000',
        ]);
        [$clinic, $branch, $patient] = $this->scope($request);
        $props = $this->reviews->listing($request->user(), $clinic, $branch, $patient, $filters);
        $props['base'] = '/'.$request->path();

        return $request->expectsJson() && ! $request->inertia()
            ? response()->json($props) : Inertia::render('portal/patient-reviews/index', $props);
    }

    public function detail(Request $request): JsonResponse
    {
        [$clinic, $branch, $patient] = $this->scope($request);

        return response()->json($this->reviews->detail($request->user(), $clinic, $branch, $patient, (int) $request->route('review')));
    }

    public function change(PatientReviewRequest $request): JsonResponse
    {
        [$clinic, $branch, $patient] = $this->scope($request);
        $this->reviews->change($request, $clinic, $branch, $patient,
            $request->route('review') === null ? null : (int) $request->route('review'));

        return response()->json(['saved' => true]);
    }
}
