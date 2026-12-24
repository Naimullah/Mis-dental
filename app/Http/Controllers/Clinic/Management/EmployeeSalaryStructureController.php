<?php

namespace App\Http\Controllers\Clinic\Management;

use App\Http\Controllers\Controller;
use App\Http\Requests\SaveEmployeeSalaryStructureRequest;
use App\Models\Clinics\Clinic;
use App\Services\Clinics\EmployeeSalaryStructures;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

final class EmployeeSalaryStructureController extends Controller
{
    public function index(Request $request, Clinic $clinic, EmployeeSalaryStructures $service): Response
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'currency' => ['nullable', 'string', 'regex:/\A[A-Z]{3}\z/'],
            'on' => ['nullable', 'date_format:Y-m-d'],
            'archived' => ['sometimes', 'boolean'],
            'sort' => ['sometimes', Rule::in(['employee_no', 'effective_from', 'effective_to'])],
            'direction' => ['sometimes', Rule::in(['asc', 'desc'])],
        ]) + ['q' => null, 'currency' => null, 'on' => null, 'archived' => 0, 'sort' => 'effective_from', 'direction' => 'desc'];

        $data = $service->listing($request->user(), $clinic, $filters);

        Inertia::encryptHistory();
        $response = Inertia::render('clinic/employee-salary-structures/index', [
            ...$data,
            'clinic' => $clinic->only('id', 'name'),
            'filters' => $filters,
            'url' => route('clinic.salary-structures.index', $clinic, false),
        ])->toResponse($request);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    public function write(SaveEmployeeSalaryStructureRequest $request, Clinic $clinic, EmployeeSalaryStructures $service, ?int $salary = null): RedirectResponse
    {
        $service->write($request->user(), $clinic, $request->operation(), $salary, $request->validated());

        return back();
    }
}
