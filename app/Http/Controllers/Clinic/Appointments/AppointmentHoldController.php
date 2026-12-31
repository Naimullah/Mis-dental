<?php

namespace App\Http\Controllers\Clinic\Appointments;

use App\Enums\AppointmentHoldStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Appointments\AppointmentHoldRequest;
use App\Models\Branches\ClinicBranch;
use App\Services\Appointments\AppointmentHoldService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class AppointmentHoldController extends Controller
{
    public function __construct(private readonly AppointmentHoldService $holds) {}

    public function index(Request $request, string $clinic, ClinicBranch $branch): JsonResponse|Response
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'status' => [Rule::in(['all', 'archived', ...AppointmentHoldStatus::values()])],
            'sort' => [Rule::in(['starts_at', 'expires_at', 'patient', 'dentist', 'status'])],
            'dir' => [Rule::in(['asc', 'desc'])],
            'per_page' => ['integer', Rule::in([10, 25, 50, 100])],
            'page' => ['integer', 'min:1'],
        ]);

        $actor = $request->user();
        $data = $this->holds->listing($actor, $branch, $filters);
        if ($request->expectsJson() && ! $request->inertia()) {
            return response()->json($data);
        }

        $can = $data['abilities'];

        return Inertia::render('clinic/appointment-holds/index', [
            ...$data,
            'branch' => ['id' => $branch->getKey(), 'name' => $branch->name],
            'base' => route('clinic.appointment_holds.index', [$branch->clinic_id, $branch->getKey()], false),
            'server_now' => now('UTC')->toIso8601String(),
            'options' => $can['create'] || $can['convert'] ? $this->holds->options($actor, $branch, null)
                : ['patients' => [], 'dentists' => [], 'services' => [], 'rooms' => []],
        ]);
    }

    public function options(Request $request, string $clinic, ClinicBranch $branch): JsonResponse
    {
        $filters = $request->validate(['q' => ['nullable', 'string', 'max:100']]);

        return response()->json($this->holds->options($request->user(), $branch, $filters['q'] ?? null));
    }

    public function store(AppointmentHoldRequest $request, string $clinic, ClinicBranch $branch): RedirectResponse
    {
        $this->holds->create($request->user(), $branch, $request->validated());

        return back(303);
    }

    public function convert(AppointmentHoldRequest $request, string $clinic, ClinicBranch $branch, int $hold): RedirectResponse
    {
        $this->holds->convert($request->user(), $branch, $hold, (int) $request->validated('clinic_service_id'));

        return back(303);
    }

    public function release(AppointmentHoldRequest $request, string $clinic, ClinicBranch $branch, int $hold): RedirectResponse
    {
        $this->holds->release($request->user(), $branch, $hold);

        return back(303);
    }

    public function expire(AppointmentHoldRequest $request, string $clinic, ClinicBranch $branch, int $hold): RedirectResponse
    {
        $this->holds->expire($request->user(), $branch, $hold);

        return back(303);
    }

    public function archive(AppointmentHoldRequest $request, string $clinic, ClinicBranch $branch, int $hold): RedirectResponse
    {
        $this->holds->archive($request->user(), $branch, $hold);

        return back(303);
    }

    public function restore(AppointmentHoldRequest $request, string $clinic, ClinicBranch $branch, int $hold): RedirectResponse
    {
        $this->holds->restore($request->user(), $branch, $hold);

        return back(303);
    }
}
