<?php

namespace App\Http\Controllers\Clinic\Patients;

use App\Enums\PatientAccessAction;
use App\Enums\PatientAccessResult;
use App\Enums\PatientStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Patients\StorePatientRequest;
use App\Http\Requests\Patients\UpdatePatientRequest;
use App\Models\Branches\ClinicBranch;
use App\Models\Genders\Gender;
use App\Models\Localization\Locale;
use App\Models\Patients\Patient;
use App\Models\Permissions\Permission;
use App\Policies\PatientBranchAccessPolicy;
use App\Services\Access\BranchMembershipAccess;
use App\Services\Patients\PatientAccessJournal;
use App\Services\Patients\PatientAllergyList;
use App\Services\Patients\PatientCommunicationMethodList;
use App\Services\Patients\PatientContactList;
use App\Services\Patients\PatientDuplicateReviewService;
use App\Services\Patients\PatientMedicalConditionService;
use App\Services\Patients\PatientNavigation;
use App\Services\Patients\PatientService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

final class PatientController extends Controller
{
    private const SUMMARY = ['id', 'patient_no', 'status', 'created_at'];

    private const NAMES = ['first_name', 'last_name'];

    private const DETAILS = [
        'first_name', 'last_name', 'father_name', 'gender_code', 'birth_date',
        'birth_date_precision', 'occupation', 'blood_group', 'preferred_locale_code',
    ];

    public function __construct(
        private readonly BranchMembershipAccess $access,
        private readonly PatientBranchAccessPolicy $grantPolicy,
        private readonly PatientAccessJournal $journal,
        private readonly PatientCommunicationMethodList $contacts,
        private readonly PatientContactList $patientContacts,
        private readonly PatientMedicalConditionService $conditions,
        private readonly PatientAllergyList $patientAllergies,
    ) {}

    public function branches(Request $request, PatientNavigation $navigation): Response|RedirectResponse
    {
        $picker = $navigation->picker($request);
        if (count($picker['branches']) === 1) {
            return redirect($picker['branches'][0]['url']);
        }

        return Inertia::render('clinic/patients/branches', $picker);
    }

    public function index(Request $request, string $clinic, ClinicBranch $branch): Response
    {
        Inertia::encryptHistory();
        $permissions = $this->access->permissions($request->user(), $branch);
        $context = $this->context($request, $branch, $permissions);
        $canReview = $context['canViewSensitive'] && in_array(Permission::VIEW_PATIENT_DUPLICATE_REVIEWS, $permissions, true);
        $section = app(PatientNavigation::class)->section($request, $permissions);
        $filters = $request->validate([
            'pending_reviews' => ['nullable', 'boolean'],
            'q' => ['nullable', 'string', 'max:180'],
            'status' => ['nullable', Rule::enum(PatientStatus::class)],
            'sort' => ['nullable', Rule::in(['patient_no', 'status', 'created_at'])],
            'direction' => ['nullable', Rule::in(['asc', 'desc'])],
        ]);
        $query = $this->patients($branch);
        if ($section) {
            $filters['section'] = $section;
        }
        if ($filters['pending_reviews'] ?? false) {
            abort_unless($canReview, 403);
            $visible = $this->patients($branch)->select('patients.id');
            $query->whereExists(DB::table('patient_duplicate_reviews as r')->selectRaw('1')
                ->whereColumn('r.clinic_id','patients.clinic_id')
                ->whereColumn('r.candidate_patient_id','patients.id')->whereNull('r.result')
                ->whereIn('r.matched_patient_id',$visible));
        }
        $search = trim($filters['q'] ?? '');
        if ($search !== '') {
            $term = '%'.strtr(PatientService::searchName($search), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $nameFunction = 'lower';
            $connection = $query->getConnection();
            if ($context['canViewSensitive'] && $connection instanceof SQLiteConnection) {
                $connection->getReadPdo()->sqliteCreateFunction(
                    'patient_search_name',
                    fn (?string $value): ?string => $value === null ? null : PatientService::searchName($value),
                    1,
                );
                $nameFunction = 'patient_search_name';
            }
            $query->where(function (Builder $where) use ($term, $context, $nameFunction): void {
                $where->whereRaw("lower(patient_no) LIKE ? ESCAPE '!'", [$term]);
                if ($context['canViewSensitive']) {
                    $where->orWhereRaw("{$nameFunction}(first_name) LIKE ? ESCAPE '!'", [$term])
                        ->orWhereRaw("{$nameFunction}(last_name) LIKE ? ESCAPE '!'", [$term])
                        ->orWhereRaw("{$nameFunction}(father_name) LIKE ? ESCAPE '!'", [$term]);
                }
            });
        }
        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        $columns = $context['canViewSensitive'] ? [...self::SUMMARY, ...self::NAMES] : self::SUMMARY;

        return Inertia::render('clinic/patients/index', [
            ...$context,
            'canReview' => $canReview,
            'moderationUrl' => in_array(Permission::MODERATE_PATIENT_REVIEWS, $permissions, true)
                && $branch->status === \App\Enums\BranchStatus::Active
                ? route('clinic.patient-reviews.index', ['clinic' => $branch->clinic_id, 'branch' => $branch->id], false) : null,
            'sectionTitle' => PatientNavigation::title($section),
            'filters' => $filters,
            'patients' => $query->orderBy($filters['sort'] ?? 'created_at', $filters['direction'] ?? 'desc')
                ->orderBy('id')->paginate(20, $columns)->appends($filters)
                ->through(fn (Patient $patient) => $this->project($patient, $columns)),
        ]);
    }

    public function reviewNotes(Request $request, string $clinic, ClinicBranch $branch, int $patient, int $record, PatientDuplicateReviewService $reviews): JsonResponse
    {
        $notes = $reviews->notes($request->user(), $branch, $patient, $record);
        abort_unless($this->journalled($branch, $patient, PatientAccessAction::PatientViewed), 503);

        return response()->json(['notes' => $notes])->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $request, string $clinic, ClinicBranch $branch, int $patient): Response|RedirectResponse
    {
        Inertia::encryptHistory();
        $permissions = $this->access->permissions($request->user(), $branch);
        $context = $this->context($request, $branch, $permissions);
        $columns = $context['canViewSensitive'] ? [...self::SUMMARY, ...self::DETAILS] : self::SUMMARY;
        $record = $this->patients($branch)->findOrFail($patient, [...$columns, 'registered_at_branch_id']);
        $section = app(PatientNavigation::class)->section($request, $permissions);
        $home = (int) $record->getRawOriginal('registered_at_branch_id') === (int) $branch->id;
        if (! $this->journalled($branch, $patient, PatientAccessAction::PatientViewed)) {
            return $this->notRecorded($branch);
        }

        $canViewAllergies = in_array(Permission::VIEW_PATIENT_ALLERGIES, $permissions, true);

        return Inertia::render('clinic/patients/show', [
            ...$context,
            'section' => $section,
            'toothEventsUrl' => $context['canViewSensitive'] && in_array(Permission::VIEW_PATIENT_TOOTH_EVENTS, $permissions, true)
                ? route('clinic.patients.tooth-events.index', [$clinic, $branch, $patient], false) : null,
            'clinicalDocumentsUrl' => $context['canViewSensitive'] && in_array(Permission::VIEW_CLINICAL_PATIENT_DOCUMENTS, $permissions, true)
                ? route('clinic.patients.clinical-documents.index', [$clinic, $branch, $patient], false) : null,
            'medicationsUrl' => in_array(Permission::VIEW_PATIENT_MEDICATIONS, $permissions, true) && in_array(Permission::VIEW_SENSITIVE_PATIENT_DATA, $permissions, true)
                ? route('clinic.patients.patient-medications.index', [$clinic, $branch, $patient], false) : null,
            'medicalHistory' => $this->conditions->profile($branch, $patient, $permissions),
            'registry' => $context['canViewSensitive']
                ? app(\App\Services\Patients\PatientRegistry::class)->profile($branch, $patient, $request->user()) : null,
            'canViewAllergies' => $canViewAllergies,
            'canCreateAllergies' => $canViewAllergies && in_array(Permission::CREATE_PATIENT_ALLERGIES, $permissions, true),
            'canUpdateAllergies' => $canViewAllergies && in_array(Permission::UPDATE_PATIENT_ALLERGIES, $permissions, true),
            ...($canViewAllergies ? $this->patientAllergies->page($request, $branch, $patient) : []),
            ...($context['canViewSensitive'] ? $this->contacts->page($request, $branch, $patient) : []),
            ...($context['canViewSensitive'] ? $this->patientContacts->page($request, $branch, $patient) : []),
            'patient' => $this->project($record, $columns),
            'isHomeBranch' => $home,
            'branchAccessUrl' => $home && $this->grantPolicy->viewAny($request->user(), $branch)
                ? route('clinic.patient-branch-access.index', [$clinic, $branch, $patient], false) : null,
        ]);
    }

    public function create(Request $request, string $clinic, ClinicBranch $branch): Response
    {
        return $this->editor($request, $branch);
    }

    public function edit(Request $request, string $clinic, ClinicBranch $branch, int $patient): Response|RedirectResponse
    {
        $record = $this->patients($branch)->findOrFail($patient, [...self::SUMMARY, ...self::DETAILS]);
        abort_if(in_array($record->status, [PatientStatus::Deceased, PatientStatus::Merged], true), 403);

        if (! $this->journalled($branch, $patient, PatientAccessAction::PatientEditorOpened)) {
            return $this->notRecorded($branch);
        }

        return $this->editor($request, $branch, $record);
    }

    public function store(StorePatientRequest $request, string $clinic, ClinicBranch $branch, PatientService $patients): RedirectResponse
    {
        ['patient' => $patient, 'likelyDuplicate' => $likelyDuplicate] = $patients->register($request->user(), $branch, $request->validated());
        if ($likelyDuplicate) {
            Inertia::flash('toast', ['type' => 'warning', 'message' => __('A patient with the same name already exists in this branch. Review before taking further action.')]);
        }

        return $this->profile($branch, $patient->getKey());
    }

    public function update(UpdatePatientRequest $request, string $clinic, ClinicBranch $branch, int $patient, PatientService $patients): RedirectResponse
    {
        // The change, its journal event and the signed record are committed together or not at all.
        DB::transaction(function () use ($request, $branch, $patient, $patients): void {
            $patients->update($request->user(), $branch, $patient, $request->validated());
            if (! $this->journalled($branch, $patient, PatientAccessAction::PatientDemographicsUpdated)) {
                throw ValidationException::withMessages(['request' => $this->notRecordedMessage()]);
            }
        }, 3);

        return $this->profile($branch, $patient);
    }

    public function deactivate(Request $request, string $clinic, ClinicBranch $branch, int $patient, PatientService $patients): RedirectResponse
    {
        $patients->deactivate($request->user(), $branch, $patient);

        return $this->profile($branch, $patient);
    }

    public function reactivate(Request $request, string $clinic, ClinicBranch $branch, int $patient, PatientService $patients): RedirectResponse
    {
        $patients->reactivate($request->user(), $branch, $patient);

        return $this->profile($branch, $patient);
    }

    public function markDeceased(Request $request, string $clinic, ClinicBranch $branch, int $patient, PatientService $patients): RedirectResponse
    {
        $patients->markDeceased($request->user(), $branch, $patient);

        return $this->profile($branch, $patient);
    }

    /** False when an allowed access could not be recorded: the caller then discloses and changes nothing. */
    private function journalled(ClinicBranch $branch, int $patient, PatientAccessAction $action): bool
    {
        try {
            $this->journal->record((int) $branch->clinic_id, (int) $branch->id, $patient, $action, PatientAccessResult::Allowed);

            return true;
        } catch (Throwable $exception) {
            Log::error('An allowed patient access could not be recorded.', [
                'clinic_id' => (int) $branch->clinic_id,
                'action' => $action->value,
                'exception' => $exception::class,
            ]);

            return false;
        }
    }

    /** Back to the registry, which is not journalled, so a lasting failure cannot loop. */
    private function notRecorded(ClinicBranch $branch): RedirectResponse
    {
        return to_route('clinic.patients.index', [$branch->clinic_id, $branch->getKey()])
            ->withErrors(['request' => $this->notRecordedMessage()]);
    }

    private function notRecordedMessage(): string
    {
        return __('Patient access could not be recorded, so the request was not completed. Try again.');
    }

    private function editor(Request $request, ClinicBranch $branch, ?Patient $patient = null): Response
    {
        Inertia::encryptHistory();

        return Inertia::render('clinic/patients/editor', [
            ...$this->context($request, $branch),
            'patient' => $patient ? $this->project($patient, [...self::SUMMARY, ...self::DETAILS]) : null,
            'genders' => Gender::query()->where('is_active', true)->orderBy('english_name')->get(['code', 'english_name']),
            'preferredLocales' => Locale::query()->where('is_active', true)->orderBy('english_name')->get(['code', 'english_name', 'native_name']),
        ]);
    }

    /** @return array{base: string, branchName: string, canCreate: bool, canUpdate: bool, canViewSensitive: bool} */
    private function context(Request $request, ClinicBranch $branch, ?array $permissions = null): array
    {
        $permissions ??= $this->access->permissions($request->user(), $branch);

        return [
            'base' => route('clinic.patients.index', [$branch->clinic_id, $branch->getKey()], false),
            'branchName' => $branch->name,
            'canCreate' => in_array(Permission::CREATE_PATIENTS, $permissions, true),
            'canUpdate' => in_array(Permission::UPDATE_PATIENTS, $permissions, true),
            'canViewSensitive' => in_array(Permission::VIEW_SENSITIVE_PATIENT_DATA, $permissions, true),
        ];
    }

    /** @return Builder<Patient> */
    private function patients(ClinicBranch $branch): Builder
    {
        return $this->grantPolicy->clinicalPatients($branch);
    }

    /**
     * @param  list<string>  $columns
     * @return array<string, mixed>
     */
    private function project(Patient $patient, array $columns): array
    {
        return Arr::only($patient->makeVisible($columns)->attributesToArray(), $columns);
    }

    private function profile(ClinicBranch $branch, int $patient): RedirectResponse
    {
        return to_route('clinic.patients.show', [$branch->clinic_id, $branch->getKey(), $patient]);
    }
}
