<?php

namespace App\Http\Controllers\Clinic\Finance;

use App\Enums\RecurringFrequency;
use App\Http\Controllers\Controller;
use App\Http\Requests\RecurringExpenseRequest;
use App\Models\Clinics\Clinic;
use App\Models\Finance\RecurringExpense;
use App\Policies\RecurringExpensePolicy;
use App\Services\Finance\RecurringExpenses;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final class RecurringExpenseController extends Controller
{
    public function __construct(private readonly RecurringExpenses $expenses, private readonly RecurringExpensePolicy $policy) {}

    public function index(Request $request, Clinic $clinic): Response
    {
        $actor = $request->user();
        $viewable = $this->policy->branchIds($actor, $clinic, 'view');
        $wholeClinic = $this->policy->wholeClinic($actor, $clinic, 'view');
        abort_unless($viewable !== [] || $wholeClinic, 403);

        $q = $request->query('q');
        $branch = $request->query('branch');
        $category = $request->query('category');
        $frequency = $request->query('frequency');
        $state = $request->query('state');
        $filters = [
            'q' => is_string($q) ? mb_substr(trim($q), 0, 100) : '',
            'branch' => $branch === 'clinic' || (is_string($branch) && ctype_digit($branch)) ? $branch : 'all',
            'category' => is_string($category) && ctype_digit($category) ? (int) $category : 0,
            'frequency' => is_string($frequency) && RecurringFrequency::tryFrom($frequency) ? $frequency : 'all',
            'state' => in_array($state, ['active', 'paused', 'archived'], true) ? $state : 'all',
            'sort' => $request->query('sort') === 'title' ? 'title' : 'next_due_on',
            'dir' => $request->query('dir') === 'desc' ? 'desc' : 'asc',
        ];

        $query = RecurringExpense::query()->where('clinic_id', $clinic->id)->where(function ($scope) use ($viewable, $wholeClinic): void {
            $scope->whereIn('branch_id', $viewable);
            if ($wholeClinic) {
                $scope->orWhereNull('branch_id');
            }
        });
        if ($filters['state'] === 'archived') {
            $query->onlyTrashed();
        } elseif ($filters['state'] !== 'all') {
            $query->where('is_active', $filters['state'] === 'active');
        }
        if ($filters['branch'] === 'clinic') {
            $query->whereNull('branch_id');
        } elseif ($filters['branch'] !== 'all') {
            $query->where('branch_id', (int) $filters['branch']);
        }
        if ($filters['category'] !== 0) {
            $query->where('category_id', $filters['category']);
        }
        if ($filters['frequency'] !== 'all') {
            $query->where('frequency', $filters['frequency']);
        }
        if ($filters['q'] !== '') {
            $term = '%'.strtr(mb_strtolower($filters['q']), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->whereRaw("lower(title) LIKE ? ESCAPE '!'", [$term]);
        }

        $editable = $this->policy->branchIds($actor, $clinic, 'update');
        $editWhole = $this->policy->wholeClinic($actor, $clinic, 'update');
        $creatable = $this->policy->branchIds($actor, $clinic, 'create');
        $createWhole = $this->policy->wholeClinic($actor, $clinic, 'create');
        $rows = $query->orderBy($filters['sort'], $filters['dir'])->orderBy('id')->paginate(20)->withQueryString()
            ->through(fn (RecurringExpense $expense): array => [
                ...$expense->only(['id', 'branch_id', 'category_id', 'title', 'expected_amount', 'currency_code', 'starts_on', 'next_due_on', 'is_active']),
                'frequency' => $expense->frequency->value,
                'archived' => $expense->trashed(),
                'can_update' => $expense->branch_id === null ? $editWhole : in_array($expense->branch_id, $editable, true),
            ]);

        $names = DB::table('expense_category_translations')->where('clinic_id', $clinic->id)->where('locale_code', app()->getLocale())
            ->whereNull('deleted_at')->pluck('display_name', 'category_id');
        $branches = DB::table('clinic_branches')->where('clinic_id', $clinic->id)
            ->whereIn('id', array_unique([...$viewable, ...$editable, ...$creatable]))->orderByDesc('is_main_branch')->orderBy('name')
            ->get(['id', 'name', 'currency_code']);

        return Inertia::render('clinic/recurring-expenses/index', [
            'clinic' => $clinic->only(['id', 'name']), 'filters' => $filters, 'expenses' => $rows,
            'access' => ['view' => $viewable, 'create' => $creatable, 'update' => $editable,
                'viewClinic' => $wholeClinic, 'createClinic' => $createWhole, 'updateClinic' => $editWhole],
            'branches' => $branches,
            'categories' => DB::table('expense_categories')->where('clinic_id', $clinic->id)->orderBy('name')->get(['id', 'name', 'is_active'])
                ->map(fn (object $row): array => ['id' => (int) $row->id, 'name' => $names[$row->id] ?? $row->name, 'is_active' => (bool) $row->is_active]),
            'currencies' => DB::table('currencies')->where('is_active', true)->orderBy('code')->pluck('code'),
            'defaultCurrency' => DB::table('clinic_branches')->where('clinic_id', $clinic->id)->orderByDesc('is_main_branch')->orderBy('id')->value('currency_code'),
        ]);
    }

    public function store(RecurringExpenseRequest $request, Clinic $clinic): RedirectResponse
    {
        $this->expenses->create($request->user(), $clinic, $request->validated());

        return back();
    }

    public function update(RecurringExpenseRequest $request, Clinic $clinic, int $expense): RedirectResponse
    {
        $this->expenses->update($request->user(), $clinic, $expense, $request->validated());

        return back();
    }

    public function destroy(Request $request, Clinic $clinic, int $expense): RedirectResponse
    {
        $this->expenses->archive($request->user(), $clinic, $expense);

        return back();
    }

    public function restore(Request $request, Clinic $clinic, int $expense): RedirectResponse
    {
        $this->expenses->restore($request->user(), $clinic, $expense);

        return back();
    }
}
