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

        $query = Expense::query()->where('expenses.clinic_id', $clinic->id)->whereIn('expenses.branch_id', $viewable);
        $split = fn ($sub) => $sub->from('expense_branch_allocations as a')->whereColumn('a.clinic_id', 'expenses.clinic_id')->whereColumn('a.expense_id', 'expenses.id');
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
            ->through(function (Expense $expense) use ($clinic, $access, $viewable, $scales): array {
                $split = $this->allocations->shares($clinic->id, $expense->id);
                $scale = (int) ($scales[$expense->currency_code] ?? 2);
                // Split over every branch first, so a hidden branch never changes a shown amount.
                $amounts = PayrollShares::split($expense->amount, $scale, $split);
                $permitted = $access[$split === [] ? 'allocation_create' : 'allocation_update'];
                $open = $this->allocations->eligibleBranches($clinic->id, $expense->branch_id);
                $canEdit = $expense->status->value === 'recorded'
                    && array_diff([$expense->branch_id, ...array_intersect(array_keys($split), $open)], $permitted) === [];
                $visible = array_values(array_intersect(array_keys($split), $viewable));

                return [
                    'id' => $expense->id, 'expense_no' => $expense->expense_no, 'title' => $expense->title,
                    'expense_date' => substr($expense->expense_date, 0, 10), 'status' => $expense->status->value,
                    'currency_code' => $expense->currency_code, 'amount' => PayrollShares::split($expense->amount, $scale, [0 => '100'])[0],
                    'allocated' => $split !== [], 'hidden' => count($split) - count($visible),
                    'shares' => array_map(fn (int $branch): array => [
                        'branch_id' => $branch, 'share_percent' => rtrim(rtrim($split[$branch], '0'), '.'), 'amount' => $amounts[$branch],
                    ], $visible),
                    'eligible' => $canEdit ? array_values(array_intersect($open, $permitted)) : [],
                    'can_edit' => $canEdit,
                ];
            });

        return Inertia::render('clinic/expense-allocations/index', [
            'clinic' => $clinic->only(['id', 'name']), 'filters' => $filters, 'expenses' => $rows,
            'branches' => DB::table('clinic_branches')->where('clinic_id', $clinic->id)
                ->whereIn('id', array_unique([...$viewable, ...$access['allocation_create'], ...$access['allocation_update']]))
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
