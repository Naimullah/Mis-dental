<?php

namespace App\Http\Controllers\Platform\Employees;

use App\Enums\ClinicStatus;
use App\Http\Controllers\Controller;
use App\Models\Clinics\Clinic;
use App\Services\Clinics\HrNameTranslations;
use App\Support\SafeText;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Inertia\Inertia;
use Inertia\Response;

/** Translations of a department name or a position title; the route says which. */
class HrNameTranslationController extends Controller
{
    public function index(Request $request, Clinic $clinic, HrNameTranslations $translations): Response
    {
        [$type, $record] = $this->record($request, $clinic);
        $filters = $translations->filters($request);
        $departmentsUrl = route('platform.tenants.clinics.departments.index', $clinic, false);
        $department = (int) $request->route('department');
        $base = $type === 'department' ? $departmentsUrl : "{$departmentsUrl}/{$department}/positions";

        return Inertia::render('platform/tenants/clinics/departments/translations', [
            'clinic' => $clinic->only(['id', 'name']),
            'type' => $type,
            'original' => $record->label,
            'backUrl' => $base,
            'translationsUrl' => "{$base}/{$record->id}/translations",
            'filters' => $filters,
            'nameTranslationRows' => $translations->paginate($type, $record->id, $filters),
            'nameTranslationLocales' => DB::table('locales as l')
                ->leftJoin('clinic_supported_locales as c', fn ($join) => $join->on('c.locale_code', '=', 'l.code')->where('c.clinic_id', $clinic->id))
                ->orderBy('l.code')->get(['l.code', 'l.english_name', 'l.text_direction', 'l.is_active', 'c.is_enabled'])
                ->map(fn (object $row): array => [
                    'code' => $row->code,
                    'english_name' => $row->english_name,
                    'text_direction' => $row->text_direction,
                    'available' => (bool) $row->is_active && (bool) $row->is_enabled,
                ]),
            'canManage' => $clinic->status !== ClinicStatus::Closed
                && $request->user()->can(HrNameTranslations::TYPES[$type]['manage']),
        ]);
    }

    public function update(Request $request, Clinic $clinic, HrNameTranslations $translations): RedirectResponse
    {
        [$type, $record] = $this->record($request, $clinic);
        $input = $request->all();
        if (is_string($input['display_name'] ?? null)) {
            $input['display_name'] = SafeText::normalize($input['display_name']);
        }
        $data = Validator::make($input, [
            'display_name' => ['bail', 'required', 'string', 'max:160', SafeText::rule()],
            'clinic_id' => ['missing'],
            'locale_code' => ['missing'],
        ], [], ['display_name' => mb_strtolower(__('Display name'))])->validate();
        $translations->save($request->user(), $clinic, $type, $record->id, (string) $request->route('locale'), $data['display_name']);

        return back();
    }

    public function destroy(Request $request, Clinic $clinic, HrNameTranslations $translations): RedirectResponse
    {
        [$type, $record] = $this->record($request, $clinic);
        $translations->remove($request->user(), $clinic, $type, $record->id, (string) $request->route('locale'));

        return back();
    }

    /** @return array{string, object} the kind and its record, scoped to this clinic and department */
    private function record(Request $request, Clinic $clinic): array
    {
        $department = (int) $request->route('department');
        $position = $request->route('position');
        $record = $position === null
            ? DB::table('departments')->where(['clinic_id' => $clinic->id, 'id' => $department])->first(['id', 'name as label'])
            : DB::table('positions')->where(['clinic_id' => $clinic->id, 'department_id' => $department, 'id' => (int) $position])
                ->first(['id', 'title as label']);
        abort_if($record === null, 404);

        return [$position === null ? 'department' : 'position', $record];
    }
}
