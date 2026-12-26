<?php

namespace App\Http\Controllers\Clinic\Finance;

use App\Http\Controllers\Controller;
use App\Http\Requests\PayrollBranchAllocationRequest;
use App\Models\Clinics\Clinic;
use App\Policies\PayrollBranchAllocationPolicy;
use App\Services\Finance\PayrollBranchAllocations;
use App\Services\Finance\PayrollShares;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use stdClass;

final class PayrollBranchAllocationController extends Controller
{
    public function __construct(private readonly PayrollBranchAllocations $allocations, private readonly PayrollBranchAllocationPolicy $policy) {}

    public function index(Request $request, Clinic $clinic): Response
    {
        $actor = $request->user();
        $viewable = $this->policy->branchIds($actor, $clinic, 'view');
        abort_if($viewable === [], 403);
        $creatable = $this->policy->branchIds($actor, $clinic, 'create');
        $editable = $this->policy->branchIds($actor, $clinic, 'update');

        $q = $request->query('q');
        $period = $request->query('period');
        $branch = $request->query('branch');
        $state = $request->query('state');
        $filters = [
            'q' => is_string($q) ? mb_substr(trim($q), 0, 100) : '',
            'period' => is_string($period) && ctype_digit($period) ? (int) $period : 0,
            'branch' => is_string($branch) && in_array((int) $branch, $viewable, true) ? (int) $branch : 0,
            'state' => in_array($state, ['allocated', 'unallocated'], true) ? $state : 'all',
            'sort' => $request->query('sort') === 'employee_no' ? 'employee_no' : 'start_date',
            'dir' => $request->query('dir') === 'asc' ? 'asc' : 'desc',
        ];

        $query = DB::table('payrolls as r')
            ->join('employees as e', fn ($join) => $join->on('e.clinic_id', '=', 'r.clinic_id')->on('e.id', '=', 'r.employee_id'))
            ->join('payroll_periods as p', fn ($join) => $join->on('p.clinic_id', '=', 'r.clinic_id')->on('p.id', '=', 'r.period_id'))
            ->leftJoin('currencies as c', 'c.code', '=', 'r.currency_code')
            ->where('r.clinic_id', $clinic->id);
        $split = fn ($sub) => $sub->from('payroll_branch_allocations as a')->whereColumn('a.clinic_id', 'r.clinic_id')->whereColumn('a.payroll_id', 'r.id');
        if ($filters['period'] !== 0) {
            $query->where('r.period_id', $filters['period']);
        }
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
            $query->whereRaw("(lower(e.employee_no) LIKE ? ESCAPE '!' OR lower(e.first_name || ' ' || e.last_name) LIKE ? ESCAPE '!')", [$term, $term]);
        }

        $rows = $query->orderBy($filters['sort'] === 'employee_no' ? 'e.employee_no' : 'p.start_date', $filters['dir'])->orderByDesc('r.id')
            ->select(['r.id', 'r.status', 'r.currency_code', 'r.period_id', 'r.employee_id', 'c.minor_units', 'e.employee_no', 'e.first_name', 'e.last_name', 'p.start_date', 'p.end_date',
                DB::raw('CAST(r.gross_snapshot AS TEXT) as gross'), DB::raw('CAST(r.net_snapshot AS TEXT) as net')])
            ->paginate(20)->withQueryString();

        $shares = [];
        foreach (DB::table('payroll_branch_allocations')->where('clinic_id', $clinic->id)->whereIn('payroll_id', $rows->pluck('id')->all())
            ->orderBy('branch_id')->get(['payroll_id', 'branch_id', DB::raw('CAST(share_percent AS TEXT) as share')]) as $row) {
            $shares[(int) $row->payroll_id][(int) $row->branch_id] = $row->share;
        }

        $rows->through(function (stdClass $row) use ($clinic, $shares, $viewable, $creatable, $editable): array {
            $split = $shares[(int) $row->id] ?? [];
            $scale = (int) ($row->minor_units ?? 2);
            // Split over every branch first, so a hidden branch never changes a shown amount.
            $gross = PayrollShares::split($row->gross, $scale, $split);
            $net = PayrollShares::split($row->net, $scale, $split);
            $permitted = $split === [] ? $creatable : $editable;
            $canEdit = $row->status === 'draft' && $permitted !== [] && array_diff(array_keys($split), $permitted) === [];
            $visible = array_values(array_intersect(array_keys($split), $viewable));

            return [
                'id' => (int) $row->id, 'status' => $row->status, 'currency_code' => $row->currency_code,
                'employee_no' => $row->employee_no, 'name' => trim($row->first_name.' '.$row->last_name),
                'start_date' => $row->start_date, 'end_date' => $row->end_date,
                'gross' => $this->money($row->gross, $scale), 'net' => $this->money($row->net, $scale),
                'allocated' => $split !== [], 'hidden' => count($split) - count($visible),
                'shares' => array_map(fn (int $branch): array => [
                    'branch_id' => $branch, 'share_percent' => $this->percent($split[$branch]), 'gross' => $gross[$branch], 'net' => $net[$branch],
                ], $visible),
                'eligible' => $canEdit ? array_values(array_intersect($this->allocations->eligibleBranches($clinic, (int) $row->period_id, (int) $row->employee_id), $permitted)) : [],
                'can_edit' => $canEdit,
            ];
        });

        return Inertia::render('clinic/payroll-allocations/index', [
            'clinic' => $clinic->only(['id', 'name']), 'filters' => $filters, 'payrolls' => $rows,
            'branches' => DB::table('clinic_branches')->where('clinic_id', $clinic->id)->whereIn('id', array_unique([...$viewable, ...$creatable, ...$editable]))
                ->orderByDesc('is_main_branch')->orderBy('name')->get(['id', 'name']),
            'periods' => DB::table('payroll_periods')->where('clinic_id', $clinic->id)->whereNull('deleted_at')->orderByDesc('start_date')->get(['id', 'start_date', 'end_date']),
        ]);
    }

    public function update(PayrollBranchAllocationRequest $request, Clinic $clinic, int $payroll): RedirectResponse
    {
        $this->allocations->save($request->user(), $clinic, $payroll, array_values($request->validated('shares')));

        return back();
    }

    public function destroy(Request $request, Clinic $clinic, int $payroll): RedirectResponse
    {
        $this->allocations->clear($request->user(), $clinic, $payroll);

        return back();
    }

    private function money(string $value, int $scale): string
    {
        return PayrollShares::split($value, $scale, [0 => '100'])[0];
    }

    private function percent(string $value): string
    {
        return str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;
    }
}
