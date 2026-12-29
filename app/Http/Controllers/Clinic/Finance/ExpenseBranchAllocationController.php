<?php

namespace App\Http\Controllers\Clinic\Finance;

use App\Http\Controllers\Controller;
use App\Http\Requests\ExpenseBranchAllocationRequest;
use App\Models\Clinics\Clinic;
use App\Models\Finance\Expense;
use App\Policies\ExpensePolicy;
use App\Services\Finance\ExpenseBranchAllocations;
use App\Services\Finance\PayrollShares;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final class ExpenseBranchAllocationController extends Controller
{
    public function __construct(private readonly ExpenseBranchAllocations $allocations, private readonly ExpensePolicy $policy) {}

    public function index(Request $request, Clinic $clinic): Response
    {
        $access = $this->policy->access($request->user(), $clinic);
        $viewable = $access['allocations'];
        abort_if($viewable === [], 403);

        $q = $request->query('q');
        $branch = $request->query('branch');
        $state = $request->query('state');
        $filters = [
            'q' => is_string($q) ? mb_substr(trim($q), 0, 100) : '',
            'branch' => is_string($branch) && in_array((int) $branch, $viewable, true) ? (int) $branch : 0,
            'state' => in_array($state, ['allocated', 'unallocated'], true) ? $state : 'all',
            'sort' => $request->query('sort') === 'expense_no' ? 'expense_no' : 'expense_date',
            'dir' => $request->query('dir') === 'asc' ? 'asc' : 'desc',
        ];

        $split = fn ($sub) => $sub->from('expense_branch_allocations as a')->whereColumn('a.clinic_id', 'expenses.clinic_id')->whereColumn('a.expense_id', 'expenses.id');
        $query = Expense::withTrashed()->where('expenses.clinic_id', $clinic->id)->whereIn('expenses.branch_id', $viewable)
            ->where(fn ($query) => $query->whereNull('expenses.deleted_at')->orWhereExists($split));
        if ($filters['branch'] !== 0) {
            $query->whereExists(fn ($sub) => $split($sub)->where('a.branch_id', $filters['branch']));
        }
        if ($filters['state'] === 'allocated') {
            $query->whereExists($split);
        } elseif ($filters['state'] === 'unallocated') {
            $query->whereNotExists($split);
        }
        if ($filters['q'] !== '') {
            $term = '%'.strtr(mb_strtolower($filters['q']), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->whereRaw("(lower(title) LIKE ? ESCAPE '!' OR lower(expense_no) LIKE ? ESCAPE '!')", [$term, $term]);
        }

        $scales = DB::table('currencies')->pluck('minor_units', 'code');
        $rows = $query->orderBy($filters['sort'], $filters['dir'])->orderByDesc('expenses.id')->paginate(20)->withQueryString()
            ->through(function (Expense $expense) use ($access, $viewable, $scales): array {
                $scale = (int) ($scales[$expense->currency_code] ?? 2);
                $split = $this->allocations->visibleSplit($expense, $viewable, $scale);
                $allocated = $split['shares'] !== [] || $split['hidden'] > 0;
                $permitted = $access[$allocated ? 'allocation_update' : 'allocation_create'];
                $canEdit = ! $expense->trashed() && $expense->status->value === 'recorded' && $split['hidden'] === 0
                    && array_diff([$expense->branch_id, ...array_column($split['shares'], 'branch_id')], $permitted) === [];

                return [
                    'id' => $expense->id, 'expense_no' => $expense->expense_no, 'title' => $expense->title,
                    'expense_date' => substr($expense->expense_date, 0, 10), 'status' => $expense->status->value,
                    'currency_code' => $expense->currency_code, 'amount' => PayrollShares::split($expense->amount, $scale, [0 => '100'])[0],
                    'archived' => $expense->trashed(), 'allocated' => $allocated, ...$split,
                    'eligible' => $canEdit ? $this->allocations->eligibleBranches($expense, $permitted) : [],
                    'can_edit' => $canEdit,
                ];
            });

        return Inertia::render('clinic/expense-allocations/index', [
            'clinic' => $clinic->only(['id', 'name']), 'filters' => $filters, 'expenses' => $rows,
            'branches' => DB::table('clinic_branches')->where('clinic_id', $clinic->id)
                ->whereIn('id', $viewable)
                ->orderByDesc('is_main_branch')->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function update(ExpenseBranchAllocationRequest $request, Clinic $clinic, int $expense): RedirectResponse
    {
        $this->allocations->save($request->user(), $clinic, $expense, array_values($request->validated('shares')));

        return back();
    }

    public function destroy(Request $request, Clinic $clinic, int $expense): RedirectResponse
    {
        $this->allocations->clear($request->user(), $clinic, $expense);

        return back();
    }
}
