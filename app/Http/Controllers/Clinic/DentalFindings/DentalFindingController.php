<?php

namespace App\Http\Controllers\Clinic\DentalFindings;

use App\Enums\DentalFindingSeverity;
use App\Enums\DentalFindingStatus;
use App\Enums\ExaminationStatus;
use App\Http\Requests\DentalFindings\DentalFindingRequest;
use App\Models\Branches\ClinicBranch;
use App\Models\Examinations\Examination;
use App\Models\Permissions\Permission;
use App\Policies\ExaminationPolicy;
use App\Policies\PatientBranchAccessPolicy;
use App\Services\Access\BranchMembershipAccess;
use App\Services\DentalFindings\DentalFindingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class DentalFindingController
{
    public function __construct(private readonly DentalFindingService $service, private readonly BranchMembershipAccess $access,
        private readonly ExaminationPolicy $examinations, private readonly PatientBranchAccessPolicy $patients) {}

    public function index(Request $request, string $clinic, ClinicBranch $branch): JsonResponse|Response
    {
        $filters = $request->validate([
            'examination_id' => ['integer', 'min:1'], 'patient_id' => ['integer', 'min:1'], 'tooth_id' => ['integer', 'min:1'],
            'finding_code' => ['string', 'max:40', 'regex:/^[A-Z0-9_]+$/'], 'severity' => [Rule::enum(DentalFindingSeverity::class)],
            'status' => [Rule::enum(DentalFindingStatus::class)], 'q' => ['nullable', 'string', 'max:100'],
            'from' => ['date_format:Y-m-d'], 'to' => ['date_format:Y-m-d'],
            'sort' => [Rule::in(['recorded_at', 'tooth_id', 'finding_code', 'severity', 'status'])],
            'dir' => [Rule::in(['asc', 'desc'])], 'page' => ['integer', 'min:1'], 'per_page' => [Rule::in([10, 25, 50, 100])],
        ]);
        $query = $this->service->visible($request->user(), $branch);
        foreach (['examination_id', 'patient_id', 'tooth_id', 'finding_code', 'severity', 'status'] as $field) {
            if (isset($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        if (isset($filters['from'])) {
            $query->where('recorded_at', '>=', $filters['from'].' 00:00:00');
        }
        if (isset($filters['to'])) {
            $query->where('recorded_at', '<=', $filters['to'].' 23:59:59');
        }
        if (($filters['q'] ?? '') !== '') {
            $query->whereHas('patient', fn ($q) => $q->where('clinic_id', $branch->clinic_id)
                ->whereRaw('instr(lower(patient_no),lower(?)) > 0', [$filters['q']]));
        }
        $page = $query->orderBy($filters['sort'] ?? 'recorded_at', $filters['dir'] ?? 'desc')->orderByDesc('id')
            ->paginate($filters['per_page'] ?? 25, ['id', 'examination_id', 'patient_id', 'tooth_id', 'finding_code', 'severity', 'status', 'recorded_at'])
            ->appends($filters);
        $numbers = $this->patients->clinicalPatients($branch)->whereIn('patients.id', $page->getCollection()->pluck('patient_id'))->pluck('patient_no', 'patients.id');
        $surfaces = $this->surfaceCodes($branch, $page->getCollection()->pluck('id')->all());
        foreach ($page as $item) {
            $item->setAttribute('surface_codes', $surfaces[$item->id] ?? []);
            $item->setAttribute('patient_no', $numbers[$item->patient_id] ?? null);
        }

        if ($request->expectsJson() && ! $request->inertia()) {
            return response()->json($page);
        }
        $permissions = $this->access->permissions($request->user(), $branch);
        Inertia::encryptHistory();

        return Inertia::render('clinic/dental-findings/index', [
            'base' => route('clinic.dental_findings.index', [$clinic, $branch], false),
            'branchName' => $branch->name, 'findings' => $page, 'filters' => $filters,
            'teeth' => DB::table('teeth')->orderBy('tooth_code')->get(['id', 'tooth_code', 'tooth_name']),
            'codes' => DB::table('finding_codes')->orderBy('code')->get(['code', 'english_name']),
            'canCreate' => in_array(Permission::CREATE_DENTAL_FINDINGS, $permissions, true),
        ]);
    }

    /** Choices for recording a finding: examinations the user may add to, teeth and reviewed active codes. */
    public function options(Request $request, string $clinic, ClinicBranch $branch): JsonResponse
    {
        $user = $request->user();
        abort_unless(in_array(Permission::CREATE_DENTAL_FINDINGS, $this->access->permissions($user, $branch), true), 403);
        $input = $request->validate(['q' => ['nullable', 'string', 'max:100']]);
        $mine = DB::table('dentists as d')->join('employees as e', 'e.id', '=', 'd.employee_id')
            ->where(['d.clinic_id' => $branch->clinic_id, 'd.professional_status' => 'active', 'e.clinic_id' => $branch->clinic_id,
                'e.user_id' => $user->id, 'e.status' => 'active'])->pluck('d.id');
        $visible = $this->patients->clinicalPatients($branch)->whereIn('patients.status', ['active', 'inactive']);
        $examinations = Examination::forBranch($branch->clinic_id, $branch->id)
            ->whereIn('patient_id', (clone $visible)->whereRaw('instr(lower(patient_no),lower(?)) > 0', [$input['q'] ?? ''])->select('patients.id'))
            ->where(fn ($q) => $q->where('status', ExaminationStatus::Draft->value)->orWhereIn('dentist_id', $mine))
            ->orderByDesc('examined_at')->limit(30)->get(['id', 'patient_id', 'status', 'examined_at']);
        $numbers = (clone $visible)->whereIn('patients.id', $examinations->pluck('patient_id'))->pluck('patient_no', 'patients.id');
        foreach ($examinations as $examination) {
            $examination->setAttribute('patient_no', $numbers[$examination->patient_id] ?? null);
        }

        return response()->json([
            'examinations' => $examinations,
            'teeth' => DB::table('teeth')->orderBy('tooth_code')->get(['id', 'tooth_code', 'dentition_type', 'tooth_name']),
            'codes' => $this->service->usableCodes(),
            'surfaces' => DB::table('tooth_surfaces as s')->leftJoin('tooth_surface_translations as t', fn ($j) => $j
                ->on('t.surface_id', 's.id')->where('t.locale_code', app()->getLocale())->whereNull('t.deleted_at'))
                ->selectRaw('s.id, s.code, COALESCE(t.display_name, s.name) AS name')->orderBy('s.code')->get(),
        ]);
    }

    public function show(Request $request, string $clinic, ClinicBranch $branch, int $finding): JsonResponse
    {
        $row = $this->service->detail($request->user(), $branch, $finding);
        $user = $request->user();
        $permissions = $this->access->permissions($user, $branch);
        $examination = Examination::forBranch($branch->clinic_id, $branch->id)->findOrFail($row->examination_id, ['id', 'status', 'dentist_id']);
        $recorded = $row->status === DentalFindingStatus::Recorded;
        $draft = $examination->status === ExaminationStatus::Draft;
        $examiner = $this->examinations->isExaminer($user, $branch, $examination->dentist_id);
        $patient = $row->patient()->where('clinic_id', $branch->clinic_id)->firstOrFail(['patient_no', 'status']);
        $open = in_array($patient->getRawOriginal('status'), ['active', 'inactive'], true);
        $row->setAttribute('surface_codes', $this->surfaceCodes($branch, [$row->id])[$row->id] ?? []);
        $row->setAttribute('patient_no', $patient->getAttribute('patient_no'));
        $row->setAttribute('examination_status', $examination->status->value);
        $row->setAttribute('abilities', [
            'update' => $open && $recorded && $draft && in_array(Permission::UPDATE_DENTAL_FINDINGS, $permissions, true),
            'withdraw' => $open && $recorded && ($draft || $examiner) && in_array(Permission::WITHDRAW_DENTAL_FINDINGS, $permissions, true),
        ]);

        return response()->json($row->makeVisible(['notes']))->header('Cache-Control', 'private, no-store');
    }

    /**
     * @param  list<int>  $ids  Already authorized findings only.
     * @return array<int, list<string>>
     */
    private function surfaceCodes(ClinicBranch $branch, array $ids): array
    {
        $result = [];
        $links = DB::table('dental_finding_surfaces as f')->join('tooth_surfaces as s', 's.id', 'f.surface_id')
            ->where('f.clinic_id', $branch->clinic_id)->whereIn('f.finding_id', $ids)
            ->orderBy('s.code')->get(['f.finding_id', 's.code']);
        foreach ($links as $link) {
            $result[$link->finding_id][] = $link->code;
        }

        return $result;
    }

    public function write(DentalFindingRequest $request, string $clinic, ClinicBranch $branch, ?int $finding = null): JsonResponse
    {
        $actor = $request->user();
        $data = $request->validated();
        $row = match ($request->action()) {
            'create' => $this->service->create($actor, $branch, $data),
            'update' => $this->service->update($actor, $branch, $finding, $data),
            'withdraw' => $this->service->withdraw($actor, $branch, $finding),
        };

        return response()->json($row->only(['id', 'status']), $finding === null ? 201 : 200);
    }
}
