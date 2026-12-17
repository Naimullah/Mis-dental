<?php

namespace App\Http\Controllers\Platform\Branches;

use App\Enums\BranchStatus;
use App\Enums\ClinicStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\SaveBranchTranslationRequest;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Localization\Locale;
use App\Models\Permissions\Permission;
use App\Services\Clinics\BranchTranslations;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** T02.07 branch translations. Locales are looked up by code here because they are not children of a branch. */
class BranchTranslationController extends Controller
{
    public function index(Request $request, Clinic $clinic, ClinicBranch $branch): Response
    {
        $open = $clinic->status !== ClinicStatus::Closed && $branch->status !== BranchStatus::Closed;
        $translations = $branch->translations()->orderBy('locale_code')->get(['locale_code', 'display_name', 'public_description'])
            ->map(fn ($row): array => $row->only(['locale_code', 'display_name', 'public_description']))->all();
        $used = array_column($translations, 'locale_code');

        return Inertia::render('platform/tenants/clinics/branches/translations/index', [
            'clinic' => $clinic->only(['id', 'name']),
            'branch' => $branch->only(['id', 'name']),
            'branchTranslationsUrl' => route('platform.tenants.clinics.branches.translations.index', [$clinic, $branch], false),
            'translationLocales' => Locale::query()->orderBy('code')->get(['code', 'english_name', 'native_name', 'is_active'])
                ->filter(fn (Locale $locale): bool => $locale->is_active || in_array($locale->code, $used, true))
                ->map(fn (Locale $locale): array => $locale->only(['code', 'english_name', 'native_name', 'is_active']))->values()->all(),
            'branchTranslationRows' => $translations,
            'canManage' => $open && $request->user()->can(Permission::MANAGE_BRANCH_TRANSLATIONS),
        ]);
    }

    public function update(SaveBranchTranslationRequest $request, Clinic $clinic, ClinicBranch $branch, string $locale, BranchTranslations $translations): RedirectResponse
    {
        $translations->save($request->user(), $clinic, $branch, Locale::query()->findOrFail($locale), $request->validated());

        return back();
    }

    public function destroy(Request $request, Clinic $clinic, ClinicBranch $branch, string $locale, BranchTranslations $translations): RedirectResponse
    {
        $translations->remove($request->user(), $clinic, $branch, Locale::query()->findOrFail($locale));

        return back();
    }
}
