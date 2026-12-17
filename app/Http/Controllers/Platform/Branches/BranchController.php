<?php

namespace App\Http\Controllers\Platform\Branches;

use App\Enums\BranchStatus;
use App\Enums\ClinicLegalEntityStatus;
use App\Http\Controllers\Controller;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Countries\Country;
use App\Models\Currencies\Currency;
use App\Models\Localization\Locale;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Clinics\BranchQuery;
use App\Services\Clinics\BranchService;
use DateTimeZone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Branches of one clinic (platform administration). */
class BranchController extends Controller
{
    public function __construct(
        private readonly BranchService $branches,
        private readonly BranchQuery $query,
    ) {}

    public function index(Request $request, Clinic $clinic): Response
    {
        $filters = $this->query->filters($request);

        return Inertia::render('platform/tenants/clinics/branches/index', [
            'clinic' => ['id' => $clinic->id, 'code' => $clinic->code, 'name' => $clinic->name, 'status' => $clinic->status->value],
            'branches' => $this->query->build($clinic->id, $filters, app()->getLocale())->with('legalEntity:id,legal_name')
                ->paginate($filters['per_page'])->withQueryString()
                ->through(fn (ClinicBranch $branch): array => [
                    'id' => $branch->id,
                    'code' => $branch->code,
                    'name' => $branch->name,
                    'localized_name' => $branch->localized_name,
                    'public_description' => $branch->public_description,
                    'legal_entity_id' => $branch->legal_entity_id,
                    'legal_entity_name' => $branch->legalEntity?->legal_name,
                    'country_iso2' => $branch->country_iso2,
                    'time_zone' => $branch->time_zone,
                    'currency_code' => $branch->currency_code,
                    'default_locale_code' => $branch->default_locale_code,
                    'status' => $branch->status->value,
                    'allowed_statuses' => array_map(fn (BranchStatus $next): string => $next->value, $branch->status->allowedNext()),
                    'is_main_branch' => $branch->is_main_branch,
                    'opened_on' => $branch->opened_on?->toDateString(),
                    'created_at' => $branch->created_at?->toIso8601String(),
                ]),
            'filters' => $filters,
            'statusOptions' => array_map(fn (BranchStatus $case): array => ['value' => $case->value, 'label' => $case->label()], BranchStatus::cases()),
            // Not named "locales": that shared prop feeds the interface language switcher.
            'languageOptions' => $clinic->supportedLocales()->wherePivot('is_enabled', true)->where('locales.is_active', true)->orderBy('locales.code')
                ->get(['code', 'english_name', 'native_name'])
                ->map(fn (Locale $locale): array => ['code' => $locale->code, 'name' => $locale->native_name ?: $locale->english_name]),
            'countryOptions' => Country::query()->where('is_active', true)->orderBy('english_name')
                ->get(['iso2', 'english_name'])
                ->map(fn (Country $country): array => ['code' => $country->iso2, 'name' => $country->english_name]),
            'currencyOptions' => Currency::query()->where('is_active', true)->orderBy('code')
                ->get(['code', 'english_name'])
                ->map(fn (Currency $currency): array => ['code' => $currency->code, 'name' => $currency->english_name]),
            'timeZoneOptions' => DateTimeZone::listIdentifiers(),
            'legalEntityOptions' => $request->user()->can(Permission::MANAGE_CLINICS)
                ? $clinic->legalEntities()->where('registration_status', ClinicLegalEntityStatus::Registered->value)
                    ->orderBy('legal_name')->orderBy('id')->get(['id', 'legal_name'])
                : [],
            'canManage' => $request->user()?->can(Permission::MANAGE_CLINICS) ?? false,
            'canViewAddresses' => $request->user()->can(Permission::VIEW_BRANCH_ADDRESSES),
            'canViewContacts' => $request->user()->can(Permission::VIEW_BRANCH_CONTACTS),
            'canViewLicenses' => $request->user()->can(Permission::VIEW_BRANCH_LICENSES),
            'canViewSupportedLocales' => $request->user()->can(Permission::VIEW_BRANCH_SUPPORTED_LOCALES),
            'canManageSupportedLocales' => $request->user()->can(Permission::MANAGE_BRANCH_SUPPORTED_LOCALES),
            'canViewSettings' => $request->user()->can(Permission::VIEW_BRANCH_SETTINGS),
            'canViewTranslations' => $request->user()->can(Permission::VIEW_BRANCH_TRANSLATIONS),
            'hasEligibleMembershipBranches' => $clinic->branches()->where('status', '<>', BranchStatus::Closed->value)->exists(),
            'canViewMemberships' => $request->user()->can(Permission::VIEW_BRANCH_MEMBERSHIPS),
            'canViewClosures' => $request->user()->can(Permission::VIEW_BRANCH_CLOSURES),
            'canViewWorkingHours' => $request->user()->can(Permission::VIEW_BRANCH_WORKING_HOURS),
        ]);
    }

    public function store(Request $request, Clinic $clinic): RedirectResponse
    {
        $branch = $this->branches->create($this->actor($request), $clinic->id, $request->only($this->fields()));

        return $this->done(__('Branch :code created as a draft.', ['code' => $branch->code]));
    }

    public function update(Request $request, Clinic $clinic, int $branch): RedirectResponse
    {
        $updated = $this->branches->update($this->actor($request), $clinic->id, $branch, $request->only($this->fields()));

        return $this->done(__('Branch :code updated.', ['code' => $updated->code]));
    }

    public function updateStatus(Request $request, Clinic $clinic, int $branch): RedirectResponse
    {
        $updated = $this->branches->changeStatus($this->actor($request), $clinic->id, $branch, $request->input('status'));

        return $this->done(__('Branch :code is now :status.', ['code' => $updated->code, 'status' => $updated->status->label()]));
    }

    public function makeMain(Request $request, Clinic $clinic, int $branch): RedirectResponse
    {
        $updated = $this->branches->makeMain($this->actor($request), $clinic->id, $branch);

        return $this->done(__('Branch :code is now the main branch.', ['code' => $updated->code]));
    }

    /** @return list<string> */
    private function fields(): array
    {
        // Status, main-branch flag and clinic are passed on so the service can refuse them.
        return ['code', 'name', 'country_iso2', 'time_zone', 'currency_code',
            'default_locale_code', 'opened_on', 'status', 'is_main_branch', 'clinic_id', 'legal_entity_id'];
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);

        return $actor;
    }

    private function done(string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return back();
    }
}
