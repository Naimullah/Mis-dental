<?php

namespace App\Http\Controllers\Clinic\Finance;

use App\Http\Controllers\Controller;
use App\Http\Requests\PayrollRequest;
use App\Models\Clinics\Clinic;
use App\Models\Finance\Payroll;
use App\Policies\PayrollItemPolicy;
use App\Policies\PayrollPolicy;
use App\Services\Finance\Payrolls;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final class PayrollController extends Controller
{
    public function __construct(private readonly Payrolls $payrolls, private readonly PayrollPolicy $policy) {}

    public function index(Request $request, Clinic $clinic): Response
    {
        $can = $this->policy->abilities($request->user(), $clinic);
        abort_unless($can['view'], 403);
        $q = $request->query('q');
        $status = $request->query('status');
        $sort = $request->query('sort');
        $period = $request->query('period');
        $filters = [
            'q' => is_string($q) ? mb_substr(trim($q), 0, 100) : '',
            'status' => in_array($status, ['draft', 'approved', 'paid', 'reversed'], true) ? $status : 'all',
            'period' => is_string($period) && ctype_digit($period) ? (int) $period : 0,
            'sort' => in_array($sort, ['start_date', 'employee_no', 'status'], true) ? $sort : 'start_date',
            'dir' => $request->query('dir') === 'asc' ? 'asc' : 'desc',
        ];

        $query = Payroll::query()->where('payrolls.clinic_id', $clinic->id)
            ->join('employees as e', fn ($join) => $join->on('e.clinic_id', '=', 'payrolls.clinic_id')->on('e.id', '=', 'payrolls.employee_id'))
            ->join('payroll_periods as p', fn ($join) => $join->on('p.clinic_id', '=', 'payrolls.clinic_id')->on('p.id', '=', 'payrolls.period_id'));
        if ($filters['status'] !== 'all') {
            $query->where('payrolls.status', $filters['status']);
        }
        if ($filters['period'] !== 0) {
            $query->where('payrolls.period_id', $filters['period']);
        }
        if ($filters['q'] !== '') {
            $term = '%'.strtr(mb_strtolower($filters['q']), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->whereRaw("(lower(e.employee_no) LIKE ? ESCAPE '!' OR lower(e.first_name || ' ' || e.last_name) LIKE ? ESCAPE '!')", [$term, $term]);
        }
        $columns = ['payrolls.id', 'payrolls.status', 'payrolls.currency_code', 'e.employee_no', 'e.first_name', 'e.last_name', 'p.start_date', 'p.end_date'];
        if ($can['view_sensitive']) {
            array_push($columns, 'gross_snapshot', 'deduction_snapshot', 'net_snapshot');
        }
        $rows = $query->orderBy(['start_date' => 'p.start_date', 'employee_no' => 'e.employee_no', 'status' => 'payrolls.status'][$filters['sort']], $filters['dir'])
            ->orderByDesc('payrolls.id')->paginate(20, $columns)->withQueryString()
            ->through(function (Payroll $payroll) use ($can): array {
                $data = ['id' => $payroll->id, 'status' => $payroll->status->value]
                    + $payroll->only(['currency_code', 'employee_no', 'first_name', 'last_name', 'start_date', 'end_date']);

                return $can['view_sensitive'] ? $data + $payroll->only(['gross_snapshot', 'deduction_snapshot', 'net_snapshot']) : $data;
            });

        return Inertia::render('clinic/payrolls/index', [
            'clinic' => $clinic->only(['id', 'name']), 'filters' => $filters, 'abilities' => $can + ['lines' => app(PayrollItemPolicy::class)->allows($request->user(), $clinic, 'view')], 'payrolls' => $rows,
            'periods' => DB::table('payroll_periods as p')
                ->join('clinic_legal_entities as l', fn ($join) => $join->on('l.clinic_id', '=', 'p.clinic_id')->on('l.id', '=', 'p.legal_entity_id'))
                ->where('p.clinic_id', $clinic->id)->whereNull('p.deleted_at')->orderByDesc('p.start_date')
                ->get(['p.id', 'p.start_date', 'p.end_date', 'p.status', 'l.legal_name']),
            // The service decides who is eligible and says why when someone is not.
            'employees' => $can['create'] ? DB::table('employees')->where('clinic_id', $clinic->id)->whereIn('status', ['active', 'on_leave'])
                ->orderBy('employee_no')->get(['id', 'employee_no', 'first_name', 'last_name']) : [],
        ]);
    }

    public function store(PayrollRequest $request, Clinic $clinic): RedirectResponse
    {
        $data = $request->validated();
        $this->payrolls->create($request->user(), $clinic, (int) $data['period_id'], (int) $data['employee_id']);

        return back();
    }

    public function update(PayrollRequest $request, Clinic $clinic, int $payroll): RedirectResponse
    {
        $this->payrolls->update($request->user(), $clinic, $payroll);

        return back();
    }

    public function approve(Request $request, Clinic $clinic, int $payroll): RedirectResponse
    {
        $this->payrolls->approve($request->user(), $clinic, $payroll);

        return back();
    }

    public function pay(Request $request, Clinic $clinic, int $payroll): RedirectResponse
    {
        $data = $request->validate(['reference' => ['required', 'string', 'max:100']]);
        $this->payrolls->pay($request->user(), $clinic, $payroll, $data['reference']);

        return back();
    }

    public function voidDraft(Request $request, Clinic $clinic, int $payroll): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);
        $this->payrolls->voidDraft($request->user(), $clinic, $payroll, $data['reason']);

        return back();
    }

    public function reverse(Request $request, Clinic $clinic, int $payroll): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500'], 'reference' => ['nullable', 'string', 'max:100']]);
        $this->payrolls->reverse($request->user(), $clinic, $payroll, $data['reason'], $data['reference'] ?? null);

        return back();
    }
}
