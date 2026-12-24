<?php

namespace App\Http\Controllers\Clinic\Management;

use App\Http\Controllers\Controller;
use App\Http\Requests\ExpenseCategoryRequest;
use App\Models\Clinics\Clinic;
use App\Models\Finance\ExpenseCategory;
use App\Models\Finance\ExpenseCategoryTranslation;
use App\Policies\ExpenseCategoryPolicy;
use App\Services\Finance\ExpenseCategories;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/** Table 115, clinic portal. There is no delete: a category is deactivated. */
class ExpenseCategoryController extends Controller
{
    public function __construct(private readonly ExpenseCategories $categories, private readonly ExpenseCategoryPolicy $policy) {}

    public function index(Request $request, Clinic $clinic): Response
    {
        $this->policy->authorize($request->user(), $clinic, 'view');

        $q = $request->query('q');
        $status = $request->query('status');
        $sort = $request->query('sort');
        $filters = [
            'q' => is_string($q) ? mb_substr(trim($q), 0, 100) : '',
            'status' => in_array($status, ['active', 'inactive'], true) ? $status : 'all',
            'sort' => in_array($sort, ['code', 'name', 'is_active'], true) ? $sort : 'name',
            'dir' => $request->query('dir') === 'desc' ? 'desc' : 'asc',
        ];

        $query = ExpenseCategory::query()->where('expense_categories.clinic_id', $clinic->id);
        // Table 120 fallback: the reader's language, then the clinic's default language, then the category's own name.
        foreach (['reader' => app()->getLocale(), 'standard' => $clinic->default_locale_code] as $alias => $locale) {
            $query->leftJoin("expense_category_translations as $alias", fn (JoinClause $join) => $join
                ->on("$alias.category_id", '=', 'expense_categories.id')->on("$alias.clinic_id", '=', 'expense_categories.clinic_id')
                ->where("$alias.locale_code", $locale)->whereNull("$alias.deleted_at"));
        }
        $display = 'COALESCE(reader.display_name, standard.display_name, expense_categories.name)';
        if ($filters['q'] !== '') {
            $term = '%'.strtr(mb_strtolower($filters['q']), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(fn ($match) => $match->whereRaw("LOWER(code) LIKE ? ESCAPE '!'", [$term])
                ->orWhereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$term])
                ->orWhereExists(fn (Builder $found) => $found->from('expense_category_translations as found')
                    ->whereColumn('found.category_id', 'expense_categories.id')->whereNull('found.deleted_at')
                    ->whereRaw("LOWER(found.display_name) LIKE ? ESCAPE '!'", [$term])));
        }
        if ($filters['status'] !== 'all') {
            $query->where('is_active', $filters['status'] === 'active');
        }

        $query->select('expense_categories.id', 'expense_categories.code', 'expense_categories.name', 'expense_categories.is_active')
            ->selectRaw("$display AS display_name");
        if ($filters['sort'] === 'name') {
            $query->orderByRaw("$display ".($filters['dir'] === 'desc' ? 'DESC' : 'ASC'));
        } else {
            $query->orderBy('expense_categories.'.$filters['sort'], $filters['dir']);
        }
        $categories = $query->orderBy('expense_categories.id')->paginate(25)->withQueryString();

        $names = ExpenseCategoryTranslation::query()->where('clinic_id', $clinic->id)
            ->whereIn('category_id', $categories->getCollection()->modelKeys())->get()->groupBy('category_id');
        $categories->getCollection()->each(fn (ExpenseCategory $category) => $category->setAttribute('translations',
            (object) ($names->get($category->id)?->pluck('display_name', 'locale_code')->all() ?? [])));

        return Inertia::render('clinic/expense-categories/index', [
            'clinic' => $clinic->only(['id', 'name']),
            'filters' => $filters,
            'abilities' => $this->policy->abilities($request->user(), $clinic),
            'locales' => DB::table('clinic_supported_locales as supported')->join('locales', 'locales.code', '=', 'supported.locale_code')
                ->where('supported.clinic_id', $clinic->id)->where('supported.is_enabled', true)->orderBy('locales.code')
                ->get(['locales.code', 'locales.native_name']),
            'categories' => $categories,
        ]);
    }

    public function store(ExpenseCategoryRequest $request, Clinic $clinic): RedirectResponse
    {
        $this->categories->create($request->user(), $clinic, $request->validated('code'), $request->validated('name'), $request->validated('translations') ?? []);

        return back();
    }

    public function update(ExpenseCategoryRequest $request, Clinic $clinic, int $category): RedirectResponse
    {
        $this->categories->rename($request->user(), $clinic, $category, $request->validated('name'), $request->validated('code'), $request->validated('translations') ?? []);

        return back();
    }

    public function status(Request $request, Clinic $clinic, int $category): RedirectResponse
    {
        $active = (bool) $request->validate(['is_active' => ['required', 'boolean']])['is_active'];
        $this->categories->setActive($request->user(), $clinic, $category, $active);

        return back();
    }
}
