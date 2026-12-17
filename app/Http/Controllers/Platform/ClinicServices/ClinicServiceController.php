<?php

namespace App\Http\Controllers\Platform\ClinicServices;

use App\Enums\ClinicStatus;
use App\Http\Controllers\Controller;
use App\Models\Clinics\Clinic;
use App\Models\Permissions\Permission;
use App\Models\Services\Service;
use App\Services\ServiceCatalog\ClinicServices;
use App\Support\SafeText;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Inertia\Inertia;
use Inertia\Response;

/** Table 45: services of one clinic. There is no delete. */
class ClinicServiceController extends Controller
{
    private const PAGE = 'platform/tenants/clinics/services/index';

    public function index(Request $request, Clinic $clinic, ClinicServices $services): Response
    {
        $filters = $services->filters($request);
        $open = $clinic->status !== ClinicStatus::Closed;
        $canManage = $open && $request->user()->can(Permission::MANAGE_CLINIC_SERVICES);
        $canManageTranslations = $open && $request->user()->can(Permission::MANAGE_CLINIC_SERVICE_TRANSLATIONS);

        return Inertia::render(self::PAGE, [
            'clinic' => $clinic->only(['id', 'name']),
            'servicesUrl' => route('platform.tenants.clinics.services.index', $clinic, false),
            'filters' => $filters,
            'services' => $services->paginate($clinic, $filters, $canManageTranslations),
            'canManageTranslations' => $canManageTranslations,
            'canViewPrices' => $request->user()->can(Permission::VIEW_CLINIC_SERVICE_PRICES),
            'translationLocales' => $canManageTranslations ? $this->translationLocales($clinic) : [],
            'catalogOptions' => $canManage
                ? Service::query()->orderBy('name')->orderBy('id')->get(['id', 'code', 'name', 'is_active'])
                : [],
            'canManage' => $canManage,
        ]);
    }

    /** The sidebar page: every clinic's services, read only, with a way into each clinic. */
    public function all(Request $request, ClinicServices $services): Response
    {
        $filters = $services->filters($request);

        return Inertia::render(self::PAGE, [
            'clinic' => null,
            'clinicOptions' => Clinic::query()->orderBy('name')->orderBy('id')->get(['id', 'name']),
            'servicesUrl' => route('platform.tenants.clinic-services.index', [], false),
            'filters' => $filters,
            'services' => $services->paginate(null, $filters),
            'canViewPrices' => $request->user()->can(Permission::VIEW_CLINIC_SERVICE_PRICES),
            'canManage' => false,
        ]);
    }

    public function store(Request $request, Clinic $clinic, ClinicServices $services): RedirectResponse
    {
        $input = $this->input($request, ['code' => ['bail', 'required', 'string', 'max:50', SafeText::rule()]]);
        $services->create($request->user(), $clinic, $input['code'], $this->integer($input['service_id']),
            $input['display_name'], $this->integer($input['default_duration_minutes']));

        return back();
    }

    public function update(Request $request, Clinic $clinic, int $clinicService, ClinicServices $services): RedirectResponse
    {
        $input = $this->input($request, ['code' => ['missing']]);
        $services->update($request->user(), $clinic, $clinicService, $this->integer($input['service_id']),
            $input['display_name'], $this->integer($input['default_duration_minutes']));

        return back();
    }

    public function status(Request $request, Clinic $clinic, int $clinicService, ClinicServices $services): RedirectResponse
    {
        $request->validate([
            'is_active' => ['required', 'boolean'], 'code' => ['missing'],
            'display_name' => ['missing'], 'clinic_id' => ['missing'],
        ]);
        $services->setActive($request->user(), $clinic, $clinicService, $request->boolean('is_active'));

        return back();
    }

    /** Every language; only those enabled for the clinic can be written, the others only removed. */
    private function translationLocales(Clinic $clinic): array
    {
        return DB::table('locales as l')
            ->leftJoin('clinic_supported_locales as c', fn ($join) => $join->on('c.locale_code', '=', 'l.code')->where('c.clinic_id', $clinic->id))
            ->orderBy('l.english_name')
            ->get(['l.code', 'l.english_name', 'l.native_name', 'l.text_direction', 'l.is_active', 'c.is_enabled'])
            ->map(fn (object $locale): array => [
                'code' => $locale->code,
                'english_name' => $locale->english_name,
                'native_name' => $locale->native_name,
                'text_direction' => $locale->text_direction,
                'is_active' => $locale->is_active && $locale->is_enabled,
            ])->all();
    }

    private function input(Request $request, array $code): array
    {
        $input = $request->all();
        foreach (['code', 'display_name'] as $field) {
            if (is_string($input[$field] ?? null)) {
                $input[$field] = SafeText::normalize($input[$field]);
            }
        }

        return Validator::make($input, $code + [
            'service_id' => ['present', 'nullable', 'integer'],
            'display_name' => ['bail', 'required', 'string', 'max:180', SafeText::rule()],
            'default_duration_minutes' => ['present', 'nullable', 'integer', 'between:1,1440'],
            'id' => ['missing'],
            'clinic_id' => ['missing'],
            'is_active' => ['missing'],
        ], [], [
            'code' => mb_strtolower(__('Code')), 'service_id' => mb_strtolower(__('Catalog service')),
            'display_name' => mb_strtolower(__('Display name')),
            'default_duration_minutes' => mb_strtolower(__('Default duration (minutes)')),
        ])->validate();
    }

    private function integer(mixed $value): ?int
    {
        return blank($value) ? null : (int) $value;
    }
}
