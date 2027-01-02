<?php

namespace App\Http\Controllers\Platform\Tutorials;

use App\Http\Controllers\Controller;
use App\Models\Localization\Locale;
use App\Models\Roles\Role;
use App\Models\Tutorials\TutorialStep;
use App\Http\Requests\TutorialStepRequest;
use App\Models\Tutorials\TutorialStepTranslation;
use App\Policies\TutorialStepPolicy;
use App\Policies\TutorialStepTranslationPolicy;
use App\Models\Users\User;
use App\Services\Tutorials\TutorialStepService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/** P05.02 tutorial step management: one listed row per step, with its languages. */
class TutorialStepController extends Controller
{
    public const PER_PAGE = [10, 25, 50, 100];

    public function __construct(private readonly TutorialStepService $steps) {}

    public function index(Request $request, TutorialStepPolicy $policy, TutorialStepTranslationPolicy $translations): Response
    {
        $abilities = $policy->abilities($this->actor($request));
        abort_unless($abilities['view'], 403);
        $actor = $this->actor($request);
        $canRead = $translations->allows($actor, 'view');
        $abilities['viewTranslations'] = $canRead;
        $abilities['createTranslation'] = $abilities['update'] && $translations->allows($actor, 'create');
        $abilities['updateTranslation'] = $abilities['update'] && $translations->allows($actor, 'update');
        $abilities['create'] = $abilities['create'] && $translations->allows($actor, 'create');
        $languages = Locale::query()->where('is_active', true)->orderBy('code')->get(['code', 'english_name', 'native_name', 'text_direction']);
        $roles = Role::query()->whereNull('clinic_id')->orderBy('name')->get(['code', 'name', 'scope']);
        $filters = $this->filters($request, array_values($languages->map(fn (Locale $locale): string => $locale->code)->all()), array_values($roles->map(fn (Role $role): string => $role->code)->all()));

        $query = $filters['status'] === 'archived' ? TutorialStep::onlyTrashed() : TutorialStep::query();
        if (! $canRead) {
            $filters['locale'] = '';
            if ($filters['q'] !== '') {
                $query->whereRaw('instr(step_code, ?) > 0', [mb_strtolower($filters['q'])]);
            }
        } elseif ($filters['q'] !== '' || $filters['locale'] !== '') {
            $query->whereHas('translations', function (Builder $language) use ($filters): void {
                if ($filters['locale'] !== '') {
                    $language->where('locale_code', $filters['locale']);
                }
                if ($filters['q'] !== '') {
                    $term = '%'.addcslashes(mb_strtolower($filters['q']), '\\%_').'%';
                    $language->where(fn (Builder $where) => $where
                        ->whereRaw("LOWER(tutorial_steps.step_code) LIKE ? ESCAPE '\\'", [$term])
                        ->orWhereRaw("LOWER(title) LIKE ? ESCAPE '\\'", [$term]));
                }
            });
        }
        if ($canRead) {
            $query->with(['translations' => fn ($languages) => $languages->orderBy('locale_code')]);
        }
        $page = $query
            ->when($filters['audience'] === 'everyone', fn (Builder $query) => $query->where('applies_to_role', '*'))
            ->when(! in_array($filters['audience'], ['all', 'everyone'], true), fn (Builder $query) => $query->where('applies_to_role', $filters['audience']))
            ->when(in_array($filters['status'], ['active', 'inactive'], true), fn (Builder $query) => $query->where('is_active', $filters['status'] === 'active'))
            ->orderBy($filters['sort'], $filters['dir'])
            ->orderBy('step_code')
            ->paginate($filters['per_page'])
            ->withQueryString();

        $chain = array_values(array_unique([app()->getLocale(), Str::before(app()->getLocale(), '-'), (string) config('app.fallback_locale', 'en')]));

        return Inertia::render('platform/tenants/tutorial-steps/index', [
            'steps' => $page->through(function (TutorialStep $step) use ($chain, $canRead): array {
                $languages = $canRead ? $step->translations : collect();
                $display = collect($chain)->map(fn (string $code) => $languages->firstWhere('locale_code', $code))->filter()->first()
                    ?? $languages->first();

                return [
                    'step_code' => $step->step_code,
                    'sort_order' => (int) $step->sort_order,
                    'applies_to_role' => $step->applies_to_role === '*' ? null : $step->applies_to_role,
                    'archived' => $step->trashed(),
                    'protected' => in_array($step->step_code, TutorialStep::PROTECTED_CODES, true),
                    'is_active' => (bool) $step->is_active,
                    'title' => $display->title ?? $step->step_code,
                    'languages' => $languages->map(fn (TutorialStepTranslation $row): array => [
                        'locale_code' => $row->locale_code,
                        'title' => $row->title,
                        'description' => $row->description ?? '',
                    ])->values()->all(),
                ];
            }),
            'filters' => $filters,
            'abilities' => $abilities,
            // Not named "locales": that shared prop feeds the interface language switcher.
            'languageOptions' => $languages->map(fn (Locale $locale): array => [
                'code' => $locale->code,
                'name' => $locale->native_name ?: $locale->english_name,
                'direction' => strtolower((string) $locale->text_direction) === 'rtl' ? 'rtl' : 'ltr',
            ])->values(),
            'roleOptions' => $roles->map(fn (Role $role): array => ['code' => $role->code, 'name' => $role->name])->values(),
        ]);
    }

    public function store(TutorialStepRequest $request): RedirectResponse
    {
        $step = $this->steps->create($this->actor($request), $request->validated());

        return $this->done(__('Tutorial step :code added.', ['code' => $step->step_code]));
    }

    public function updateSettings(TutorialStepRequest $request, string $stepCode): RedirectResponse
    {
        $this->steps->updateSettings($this->actor($request), $stepCode, $request->validated());

        return $this->done(__('Tutorial step :code updated.', ['code' => $stepCode]));
    }

    public function saveLanguage(TutorialStepRequest $request, string $stepCode, string $localeCode): RedirectResponse
    {
        $this->steps->saveLanguage($this->actor($request), $stepCode, $localeCode, $request->validated());

        return $this->done(__('Tutorial step :code saved in :language.', ['code' => $stepCode, 'language' => $localeCode]));
    }

    public function archive(TutorialStepRequest $request, string $stepCode): RedirectResponse
    {
        $this->steps->archive($this->actor($request), $stepCode);

        return $this->done(__('Tutorial step archived.'));
    }

    public function restore(TutorialStepRequest $request, string $stepCode): RedirectResponse
    {
        $this->steps->restore($this->actor($request), $stepCode);

        return $this->done(__('Tutorial step restored as inactive.'));
    }

    /**
     * @param  list<string>  $locales
     * @param  list<string>  $roles
     * @return array{q: string, locale: string, audience: string, status: string, sort: string, dir: 'asc'|'desc', per_page: int}
     */
    private function filters(Request $request, array $locales, array $roles): array
    {
        $q = $request->query('q');
        $locale = $request->query('locale');
        $audience = $request->query('audience');
        $status = $request->query('status');
        $perPage = filter_var($request->query('per_page'), FILTER_VALIDATE_INT);

        return [
            'q' => is_string($q) ? mb_substr(trim($q), 0, 100) : '',
            'locale' => in_array($locale, $locales, true) ? $locale : '',
            'audience' => is_string($audience) && ($audience === 'everyone' || in_array($audience, $roles, true)) ? $audience : 'all',
            'status' => in_array($status, ['active', 'inactive', 'archived'], true) ? $status : 'all',
            'sort' => $request->query('sort') === 'step_code' ? 'step_code' : 'sort_order',
            'dir' => $request->query('dir') === 'desc' ? 'desc' : 'asc',
            'per_page' => in_array($perPage, self::PER_PAGE, true) ? $perPage : 25,
        ];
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
