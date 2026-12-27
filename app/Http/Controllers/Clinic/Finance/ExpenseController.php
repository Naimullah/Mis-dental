<?php

namespace App\Http\Controllers\Clinic\Finance;

use App\Enums\ExpenseStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\ExpenseRequest;
use App\Models\Clinics\Clinic;
use App\Models\Finance\Expense;
use App\Policies\ExpensePolicy;
use App\Services\Finance\Expenses;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final class ExpenseController extends Controller
{
    public function __construct(private readonly Expenses $expenses, private readonly ExpensePolicy $policy) {}

    public function index(Request $request, Clinic $clinic): Response
    {
        $access = $this->policy->access($request->user(), $clinic);
        abort_if($access['view'] === [], 403);
        $state = $request->query('state');
        $sort = $request->query('sort');
        $filters = [
            'q' => is_string($request->query('q')) ? mb_substr(trim($request->query('q')), 0, 100) : '',
            'branch' => $request->integer('branch'),
            'category' => $request->integer('category'),
            'state' => is_string($state) && ($state === 'archived' || ExpenseStatus::tryFrom($state)) ? $state : 'all',
            'sort' => in_array($sort, ['title', 'expense_no', 'amount'], true) ? $sort : 'expense_date',
            'dir' => $request->query('dir') === 'asc' ? 'asc' : 'desc',
        ];
        $query = Expense::query()->where('clinic_id', $clinic->id)->whereIn('branch_id', $access['view']);
        if ($filters['state'] === 'archived') {
            $query->onlyTrashed();
        } elseif ($filters['state'] !== 'all') {
            $query->where('status', $filters['state']);
        }
        foreach (['branch', 'category'] as $key) {
            if ($filters[$key]) {
                $query->where($key.'_id', $filters[$key]);
            }
        }
        if ($filters['q'] !== '') {
            $term = '%'.strtr(mb_strtolower($filters['q']), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->whereRaw("(lower(title) LIKE ? ESCAPE '!' OR lower(expense_no) LIKE ? ESCAPE '!')", [$term, $term]);
        }
        $rows = $query->orderBy($filters['sort'], $filters['dir'])->orderByDesc('id')->paginate(20)->withQueryString()
            ->through(fn (Expense $expense): array => [
                ...$expense->only(['id', 'branch_id', 'category_id', 'supplier_id', 'account_id', 'title', 'expense_date',
                    'expense_no', 'amount', 'currency_code', 'description']),
                'status' => $expense->status->value,
                'archived' => $expense->trashed(),
                'can_view_documents' => ! $expense->trashed() && in_array($expense->branch_id, $access['documents'], true),
                'can_view_payments' => ! $expense->trashed() && in_array($expense->branch_id, $access['payments'], true)
                    && ! in_array($expense->status, [ExpenseStatus::Recorded, ExpenseStatus::Rejected], true),
                'actions' => $this->policy->actions($expense, $access),
            ]);
        $names = DB::table('expense_category_translations')->where('clinic_id', $clinic->id)->whereNull('deleted_at')
            ->where('locale_code', app()->getLocale())->pluck('display_name', 'category_id');
        $write = $access['create'] !== [] || $access['update'] !== [];

        return Inertia::render('clinic/expenses/index', [
            'clinic' => $clinic->only(['id', 'name']), 'expenses' => $rows, 'filters' => $filters,
            'access' => $access,
            'branches' => DB::table('clinic_branches')->where('clinic_id', $clinic->id)->whereIn('id', $access['view'])
                ->orderByDesc('is_main_branch')->orderBy('name')->get(['id', 'name', 'currency_code']),
            'categories' => DB::table('expense_categories')->where('clinic_id', $clinic->id)->orderBy('name')->get(['id', 'name', 'is_active'])
                ->map(fn (object $row): array => ['id' => (int) $row->id, 'name' => $names[$row->id] ?? $row->name, 'is_active' => (bool) $row->is_active]),
            'currencies' => DB::table('currencies')->where('is_active', true)->whereBetween('minor_units', [0, 4])->orderBy('code')->pluck('minor_units', 'code'),
            'suppliers' => DB::table('suppliers')->where('clinic_id', $clinic->id)
                ->where(function ($query) use ($write, $rows): void {
                    $query->whereIn('id', $rows->pluck('supplier_id')->filter());
                    if ($write) {
                        $query->orWhere(fn ($q) => $q->where('status', 'active')->whereNull('deleted_at'));
                    }
                })->orderBy('legal_name')->get(['id', 'legal_name as name', 'status', 'deleted_at'])
                ->map(fn (object $row): array => ['id' => $row->id, 'name' => $row->name, 'is_active' => $row->status === 'active' && ! $row->deleted_at]),
            'accounts' => DB::table('chart_of_accounts')->where('clinic_id', $clinic->id)->where('account_class', 'expense')
                ->where(function ($query) use ($write, $rows): void {
                    $query->whereIn('id', $rows->pluck('account_id')->filter());
                    if ($write) {
                        $query->orWhere(fn ($q) => $q->where('is_active', true)->whereNull('deleted_at'));
                    }
                })->orderBy('code')->get(['id', 'name', 'code', 'is_active', 'deleted_at'])
                ->map(fn (object $row): array => ['id' => $row->id, 'name' => $row->code.' · '.$row->name, 'is_active' => $row->is_active && ! $row->deleted_at]),
        ]);
    }

    public function store(ExpenseRequest $request, Clinic $clinic): RedirectResponse
    {
        $this->expenses->create($request->user(), $clinic, $request->validated());

        return back();
    }

    public function update(ExpenseRequest $request, Clinic $clinic, int $expense): RedirectResponse
    {
        $this->expenses->update($request->user(), $clinic, $expense, $request->validated());

        return back();
    }

    public function approve(ExpenseRequest $request, Clinic $clinic, int $expense): RedirectResponse
    {
        $this->expenses->approve($request->user(), $clinic, $expense);

        return back();
    }

    public function reject(ExpenseRequest $request, Clinic $clinic, int $expense): RedirectResponse
    {
        $this->expenses->reject($request->user(), $clinic, $expense, $request->validated('reason'));

        return back();
    }

    public function void(ExpenseRequest $request, Clinic $clinic, int $expense): RedirectResponse
    {
        $this->expenses->void($request->user(), $clinic, $expense, $request->validated('reason'));

        return back();
    }

    public function archive(ExpenseRequest $request, Clinic $clinic, int $expense): RedirectResponse
    {
        $this->expenses->archive($request->user(), $clinic, $expense);

        return back();
    }

    public function restore(ExpenseRequest $request, Clinic $clinic, int $expense): RedirectResponse
    {
        $this->expenses->restore($request->user(), $clinic, $expense);

        return back();
    }
}
