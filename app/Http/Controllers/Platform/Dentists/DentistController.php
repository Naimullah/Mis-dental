<?php

namespace App\Http\Controllers\Platform\Dentists;

use App\Enums\ClinicStatus;
use App\Http\Controllers\Controller;
use App\Models\Clinics\Clinic;
use App\Models\Permissions\Permission;
use App\Services\Clinics\Dentists;
use App\Services\Clinics\DentistServiceCompetencies;
use App\Services\Clinics\DentistSpecialties;
use App\Support\SafeText;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** T05.05 dentists. There is no delete: a dentist becomes inactive. */
class DentistController extends Controller
{
    /** The sidebar page: every clinic's dentists, read only. */
    public function all(Request $request, Dentists $dentists): Response
    {
        return $this->page($request, $dentists, null);
    }

    public function index(Request $request, Clinic $clinic, Dentists $dentists): Response
    {
        return $this->page($request, $dentists, $clinic);
    }

    public function store(Request $request, Clinic $clinic, Dentists $dentists): RedirectResponse
    {
        $dentists->save($request->user(), $clinic, null, $this->input($request, true));

        return back();
    }

    public function update(Request $request, Clinic $clinic, int $dentist, Dentists $dentists): RedirectResponse
    {
        $dentists->save($request->user(), $clinic, $dentist, $this->input($request, false));

        return back();
    }

    private function input(Request $request, bool $registering): array
    {
        $input = $request->all();
        if (is_string($input['professional_registration_no'] ?? null)) {
            $input['professional_registration_no'] = SafeText::normalize($input['professional_registration_no']);
        }

        return Validator::make($input, [
            'employee_id' => $registering ? ['required', 'integer'] : ['missing'],
            'professional_registration_no' => ['bail', 'required', 'string', 'max:64', SafeText::rule()],
            'license_country_code' => ['bail', 'required', 'string', 'size:2', Rule::exists('countries', 'iso2')],
            'license_type_id' => ['required', 'integer'],
            'license_valid_until' => ['nullable', 'date_format:Y-m-d'],
            'professional_status' => ['required', Rule::in(Dentists::STATUSES)],
            'id' => ['missing'],
            'clinic_id' => ['missing'],
            'created_at' => ['missing'],
        ], [], ['employee_id' => mb_strtolower(__('Employee')), 'professional_registration_no' => mb_strtolower(__('Registration number')), 'license_country_code' => mb_strtolower(__('Country')), 'license_type_id' => mb_strtolower(__('License type')), 'license_valid_until' => mb_strtolower(__('License valid until')), 'professional_status' => mb_strtolower(__('Professional status'))])->validate();
    }

    private function page(Request $request, Dentists $dentists, ?Clinic $clinic): Response
    {
        $specialties = app(DentistSpecialties::class);
        $competencies = app(DentistServiceCompetencies::class);
        $filters = $dentists->filters($request);
        $canManage = $clinic !== null && $clinic->status !== ClinicStatus::Closed && $request->user()->can(Permission::MANAGE_DENTISTS);

        $rows = $dentists->paginate($clinic, $filters);
        $viewSpecialties = $request->user()->can(Permission::VIEW_DENTIST_SPECIALTIES);

        $viewCompetencies = $request->user()->can(Permission::VIEW_DENTIST_SERVICE_COMPETENCIES);
        $ids = array_map(fn (array $row): int => (int) $row['id'], $rows->items());

        return Inertia::render('platform/tenants/clinics/dentists/index', [
            'clinic' => $clinic?->only(['id', 'name']),
            'clinicOptions' => $clinic === null ? Clinic::query()->orderBy('name')->orderBy('id')->get(['id', 'name']) : [],
            'dentistsUrl' => $clinic === null
                ? route('platform.tenants.dentists.index', [], false)
                : route('platform.tenants.clinics.dentists.index', $clinic, false),
            'filters' => $filters,
            'dentists' => $rows,
            // Specialties are sent only to users who may see them.
            'canViewSpecialties' => $viewSpecialties,
            'canManageSpecialties' => $clinic !== null && $clinic->status !== ClinicStatus::Closed
                && $request->user()->can(Permission::MANAGE_DENTIST_SPECIALTIES),
            'specialtyOptions' => $viewSpecialties ? DB::table('specialties')->orderBy('name')->get(['id', 'name', 'is_active']) : [],
            'dentistSpecialties' => $viewSpecialties
                ? (object) $specialties->current($clinic, $ids)
                : (object) [],
            'canViewCompetencies' => $viewCompetencies,
            'canManageCompetencies' => $clinic !== null && $clinic->status !== ClinicStatus::Closed
                && $request->user()->can(Permission::MANAGE_DENTIST_SERVICE_COMPETENCIES),
            // The checkboxes belong to one clinic; across clinics only the counts are shown.
            'serviceOptions' => $viewCompetencies && $clinic !== null
                ? DB::table('clinic_services')->where('clinic_id', $clinic->id)->orderBy('display_name')->orderBy('id')->get(['id', 'code', 'display_name', 'is_active'])
                : [],
            'dentistCompetencies' => $viewCompetencies && $clinic !== null
                ? (object) $competencies->current($clinic, $ids)
                : (object) [],
            // Current employees of this clinic who are not yet registered.
            'employees' => $canManage
                ? DB::table('employees')->where('clinic_id', $clinic->id)->where('status', '<>', 'terminated')
                    ->whereNotIn('id', DB::table('dentists')->select('employee_id'))
                    ->orderBy('last_name')->get(['id', 'employee_no', 'first_name', 'last_name'])
                : [],
            'countries' => DB::table('countries')->orderBy('english_name')->get(['iso2', 'english_name']),
            'licenseTypes' => DB::table('license_types')->where('applies_to', 'practitioner')->orderBy('name')
                ->get(['id', 'country_code', 'name', 'is_active']),
            'canManage' => $canManage,
            'canViewAssignments' => $request->user()->can(Permission::VIEW_DENTIST_ASSIGNMENTS),
        ]);
    }
}
