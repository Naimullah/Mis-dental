<?php

namespace App\Http\Controllers\Clinic\Patients;

use App\Http\Controllers\Controller;
use App\Http\Requests\Patients\PatientAllergyRequest;
use App\Models\Branches\ClinicBranch;
use App\Services\Patients\PatientAllergyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class PatientAllergyController extends Controller
{
    public function __construct(private readonly PatientAllergyService $allergies) {}

    public function index(Request $request, string $clinic, ClinicBranch $branch, int $patient): JsonResponse
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:180'],
            'status' => ['nullable', Rule::in(['active', 'inactive', 'entered_in_error'])],
            'page' => ['integer', 'min:1'],
        ]);
        $query = $this->allergies->visible($request->user(), $branch, $patient);
        if (($filters['status'] ?? null) !== null) {
            $query->where('status', $filters['status']);
        }
        $term = trim($filters['q'] ?? '');
        if ($term !== '') {
            $like = '%'.strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->whereRaw("(substance_name LIKE ? ESCAPE '!' OR reaction LIKE ? ESCAPE '!')", [$like, $like]);
        }
        $page = $query->orderByRaw("CASE status WHEN 'active' THEN 0 WHEN 'inactive' THEN 1 ELSE 2 END")
            ->orderBy('substance_name')->orderBy('id')->paginate(25)->appends($filters);
        $page->getCollection()->each->makeVisible(['substance_name', 'reaction']);

        return response()->json($page)->header('Cache-Control', 'private, no-store');
    }

    public function store(PatientAllergyRequest $request, string $clinic, ClinicBranch $branch, int $patient): RedirectResponse
    {
        $this->allergies->create($request->user(), $branch, $patient, $request->validated());

        return back(303);
    }

    public function update(PatientAllergyRequest $request, string $clinic, ClinicBranch $branch, int $patient, int $allergy): RedirectResponse
    {
        $this->allergies->update($request->user(), $branch, $patient, $allergy, $request->validated());

        return back(303);
    }

    public function activate(Request $request, string $clinic, ClinicBranch $branch, int $patient, int $allergy): RedirectResponse
    {
        $this->allergies->activate($request->user(), $branch, $patient, $allergy);

        return back(303);
    }

    public function deactivate(Request $request, string $clinic, ClinicBranch $branch, int $patient, int $allergy): RedirectResponse
    {
        $this->allergies->deactivate($request->user(), $branch, $patient, $allergy);

        return back(303);
    }

    public function markEnteredInError(Request $request, string $clinic, ClinicBranch $branch, int $patient, int $allergy): RedirectResponse
    {
        $this->allergies->markEnteredInError($request->user(), $branch, $patient, $allergy);

        return back(303);
    }

    public function review(Request $request, string $clinic, ClinicBranch $branch, int $patient, int $allergy): RedirectResponse
    {
        $this->allergies->review($request->user(), $branch, $patient, $allergy);

        return back(303);
    }
}
